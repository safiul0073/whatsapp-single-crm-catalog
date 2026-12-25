<?php

namespace App\Modules\Inbox\Services;

use App\Models\User;
use App\Modules\Automations\Services\AutomationDispatcher;
use App\Modules\Campaigns\Services\TemplateVariableMapper;
use App\Modules\Chatbots\Models\ChatbotWidget;
use App\Modules\Chatbots\Models\ChatbotWidgetSession;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\ContactProviderIdentity;
use App\Modules\Inbox\Enums\ConversationStatus;
use App\Modules\Inbox\Enums\MessageStatus;
use App\Modules\Inbox\Models\Conversation;
use App\Modules\Inbox\Models\ConversationRead;
use App\Modules\Inbox\Models\Message;
use App\Modules\MarketingChannels\Enums\ChannelAccountStatus;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MarketingChannels\Services\ChannelManager;
use App\Modules\MarketingChannels\Services\MetaErrorTranslator;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use App\Modules\MetaSocial\Services\MessengerMarketingService;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use App\Modules\Telegram\Services\TelegramOptInService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InboxService
{
    protected const MESSAGE_PAGE_SIZE = 50;

    protected const CONVERSATION_PAGE_SIZE = 50;

    /**
     * Provider events that modify an earlier message and never get a bubble of their own.
     */
    protected const EVENT_MESSAGE_TYPES = ['reaction', 'edit', 'revoke'];

    public function __construct(
        protected WorkspaceResolver $workspaces,
        protected ChannelManager $channels,
        protected TemplateVariableMapper $variables,
        protected AutomationDispatcher $automations,
        protected TelegramOptInService $telegramOptIns,
    ) {}

    public function conversationsForUser(?User $user, array $filters = []): array
    {
        $workspace = $this->workspaces->current($user);
        $provider = $this->providerFilter($filters['provider'] ?? null);
        $userId = (int) ($user?->id ?? 0);
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(100, max(10, (int) ($filters['per_page'] ?? self::CONVERSATION_PAGE_SIZE)));

        $query = Conversation::query()
            ->with(['contact.tags', 'channelAccount'])
            ->where('workspace_id', $workspace->id)
            ->whereIn('provider', $this->inboxProviders())
            ->when($provider, fn (Builder $query) => $query->where('provider', $provider))
            ->when($this->shouldLimitToAssignedConversations($user), fn ($q) => $q->where('assigned_to', $user?->id))
            ->when(($filters['status'] ?? 'all') !== 'all', function ($query) use ($filters, $userId): void {
                if ($filters['status'] === 'unread') {
                    $this->constrainUnread($query, $userId);

                    return;
                }

                $query->where('status', $filters['status']);
            })
            ->when(filled($filters['q'] ?? null), function ($query) use ($filters): void {
                $search = trim((string) $filters['q']);
                $query->where(function ($nested) use ($search): void {
                    $nested->whereHas('contact', function ($contactQuery) use ($search): void {
                        $contactQuery->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    })->orWhereHas('messages', fn ($messageQuery) => $messageQuery->where('body', 'like', "%{$search}%"));
                });
            })
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage + 1);

        $conversations = $query->get();
        $hasMore = $conversations->count() > $perPage;
        $conversations = $conversations->take($perPage)->values();
        $latestMessages = $this->latestMessagesFor($conversations);
        $unreadCounts = $this->unreadCountsFor($conversations, $userId);

        return [
            'conversations' => $conversations
                ->map(function (Conversation $conversation) use ($latestMessages, $unreadCounts): array {
                    $unread = (int) ($unreadCounts[$conversation->id] ?? 0);

                    return array_merge(
                        $this->formatConversation($conversation, $latestMessages->get($conversation->id)),
                        ['unread_count' => $unread, 'is_unread' => $unread > 0],
                    );
                })
                ->values()
                ->all(),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'has_more' => $hasMore],
            'counts' => $this->counts($workspace->id, $provider, $userId),
            'channels' => $this->channelOptions($workspace->id),
            'has_channel' => $provider
                ? $this->hasReplyChannel($workspace->id, $provider)
                : $this->hasConnectedInboxChannel($workspace->id),
        ];
    }

    public function conversationForUser(?User $user, string|int $conversationId, array $filters = []): array
    {
        $conversation = $this->conversationModelForUser($user, $conversationId);

        return $this->threadPayload($conversation, $filters);
    }

    /**
     * Marks a conversation as read for the user: everything inbound up to now.
     *
     * @return array{ok: bool, unread_count: int}
     */
    public function markRead(?User $user, string|int $conversationId): array
    {
        $conversation = $this->conversationModelForUser($user, $conversationId);

        if ($user === null) {
            return ['ok' => true, 'unread_count' => 0];
        }

        $latestInboundId = (int) Message::query()
            ->where('workspace_id', $conversation->workspace_id)
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'inbound')
            ->tap(fn (Builder $query) => $this->excludeEventMessages($query))
            ->max('id');

        ConversationRead::query()->updateOrCreate(
            ['user_id' => $user->id, 'conversation_id' => $conversation->id],
            ['workspace_id' => $conversation->workspace_id, 'last_read_message_id' => $latestInboundId],
        );

        return ['ok' => true, 'unread_count' => 0];
    }

    /**
     * Limits a conversation query to those with an inbound message newer than the user's read marker.
     */
    protected function constrainUnread(Builder $query, int $userId): Builder
    {
        return $query->whereExists(function ($exists) use ($userId): void {
            $exists->selectRaw('1')
                ->from('messages as unread_messages')
                ->whereColumn('unread_messages.conversation_id', 'conversations.id')
                ->where('unread_messages.direction', 'inbound')
                ->whereNotIn('unread_messages.type', self::EVENT_MESSAGE_TYPES)
                ->whereRaw(
                    'unread_messages.id > COALESCE((select r.last_read_message_id from inbox_conversation_reads as r where r.conversation_id = conversations.id and r.user_id = ? limit 1), 0)',
                    [$userId],
                );
        });
    }

    /**
     * Number of unread inbound messages per conversation id for the user.
     *
     * @return array<int, int>
     */
    protected function unreadCountsFor(Collection $conversations, int $userId): array
    {
        if ($conversations->isEmpty()) {
            return [];
        }

        return DB::table('messages as m')
            ->leftJoin('inbox_conversation_reads as r', function ($join) use ($userId): void {
                $join->on('r.conversation_id', '=', 'm.conversation_id')
                    ->where('r.user_id', '=', $userId);
            })
            ->whereIn('m.conversation_id', $conversations->pluck('id'))
            ->where('m.direction', 'inbound')
            ->whereNotIn('m.type', self::EVENT_MESSAGE_TYPES)
            ->whereRaw('m.id > COALESCE(r.last_read_message_id, 0)')
            ->groupBy('m.conversation_id')
            ->selectRaw('m.conversation_id, COUNT(*) as unread')
            ->pluck('unread', 'conversation_id')
            ->map(fn ($count): int => (int) $count)
            ->all();
    }

    /**
     * WhatsApp only allows free-form replies for 24 hours after the customer's last message.
     *
     * @return array{window_expired: bool, window_expires_at: ?string}
     */
    protected function replyWindow(Conversation $conversation): array
    {
        $expiresAt = $conversation->provider === 'whatsapp' ? $conversation->session_expires_at : null;

        return [
            'window_expired' => $expiresAt !== null && $expiresAt->isPast(),
            'window_expires_at' => $expiresAt?->toIso8601String(),
        ];
    }

    public function conversationModelForUser(?User $user, string|int $conversationId): Conversation
    {
        $workspace = $this->workspaces->current($user);

        return $this->conversationQuery($workspace->id, $user)->findOrFail($conversationId);
    }

    public function openForContact(?User $user, string|int $contactId, ?string $provider = null): array
    {
        $workspace = $this->workspaces->current($user);
        $provider = $this->providerFilter($provider) ?: 'whatsapp';
        $contact = Contact::query()
            ->where('workspace_id', $workspace->id)
            ->when($this->shouldLimitToAssignedContacts($user), fn ($q) => $q->where('assigned_to', $user?->id))
            ->findOrFail($contactId);

        $account = $this->connectedAccount($workspace->id, $provider);
        $providerContactId = $this->providerContactId($contact, $provider);

        $lookup = [
            'workspace_id' => $workspace->id,
            'provider' => $provider,
            'contact_id' => $contact->id,
        ];

        if ($account) {
            $lookup['channel_account_id'] = $account->id;
        }

        $conversation = Conversation::query()->firstOrCreate($lookup, [
            'channel_account_id' => $account?->id,
            'provider_conversation_id' => $providerContactId,
            'status' => ConversationStatus::Open->value,
            'labels' => [],
        ]);

        if ($conversation->wasRecentlyCreated) {
            rescue(function () use ($workspace, $conversation, $contact, $provider, $account): void {
                $this->automations->dispatch([
                    'type' => 'conversation_opened',
                    'workspace_id' => $workspace->id,
                    'provider' => $provider,
                    'channel_account_id' => $account?->id,
                    'contact_id' => $contact->id,
                    'conversation_id' => $conversation->id,
                    'event_key' => 'conversation-opened:'.$conversation->id,
                ]);
            }, report: false);
        }

        return $this->threadPayload($conversation->fresh(['contact.tags', 'channelAccount']));
    }

    public function sendMessage(?User $user, string|int $conversationId, string $body, ?UploadedFile $attachment = null): array
    {
        $workspace = $this->workspaces->current($user);
        app(SubscriptionAccessService::class)->assertActiveForUse((int) $workspace->id);

        $conversation = $this->conversationQuery($workspace->id, $user)->findOrFail($conversationId);
        $contact = $conversation->contact;
        $provider = (string) $conversation->provider;
        $recipient = $this->recipientFor($contact, $provider);
        $body = trim($body);

        $account = $this->connectedConversationAccount($conversation)
            ?: $this->connectedAccount($workspace->id, $provider)
            ?: ChannelAccount::query()
                ->where('workspace_id', $workspace->id)
                ->where('provider', $provider)
                ->first();

        if ($attachment && ! $this->supportsAttachments($provider)) {
            throw ValidationException::withMessages([
                'attachment' => __('File attachments are not supported for :channel inbox conversations.', [
                    'channel' => $this->providerLabel($provider),
                ]),
            ]);
        }

        if ($provider === 'website_widget') {
            $widget = $this->widgetForConversation($conversation);

            if ($widget?->automatedReplyEnabled()) {
                throw ValidationException::withMessages([
                    'body' => __('Automated chatbot replies are enabled for this widget. Turn them off before replying from Inbox.'),
                ]);
            }

            $attachmentMeta = $attachment ? $this->storeAttachment($workspace->id, $attachment) : null;

            return $this->recordWebsiteWidgetReply($workspace->id, $conversation, $contact, $body, $attachmentMeta);
        }

        if (! $contact || blank($recipient)) {
            return $this->recordFailedSend(
                $workspace->id,
                $conversation,
                $contact,
                $account,
                $provider,
                $body,
                null,
                __('This conversation does not have a :channel recipient.', [
                    'channel' => $this->providerLabel($provider),
                ])
            );
        }

        if (! $account) {
            return $this->recordFailedSend(
                $workspace->id,
                $conversation,
                $contact,
                null,
                $provider,
                $body,
                null,
                __('Connect a :channel channel before sending inbox replies.', [
                    'channel' => $this->providerLabel($provider),
                ])
            );
        }

        $attachmentMeta = $attachment ? $this->storeAttachment($workspace->id, $attachment) : null;
        $payload = $this->outboundPayload($body, $attachmentMeta);

        if ($provider === 'threads') {
            $replyToId = $this->threadsReplyTarget($conversation);

            if (blank($replyToId)) {
                return $this->recordFailedSend(
                    $workspace->id,
                    $conversation,
                    $contact,
                    $account,
                    $provider,
                    $body,
                    null,
                    __('This Threads conversation does not have a reply target yet. Wait for a Threads reply/comment before responding.')
                );
            }

            $payload['reply_to_id'] = $replyToId;
        }

        if ($provider === 'instagram' && ! $attachmentMeta) {
            $commentId = $this->instagramCommentReplyTarget($conversation);

            if (filled($commentId)) {
                $payload['reply_to_comment_id'] = $commentId;
            }
        }

        if (in_array($provider, ['messenger', 'instagram'], true) && blank($payload['reply_to_comment_id'] ?? null) && $this->outsideStandardMessagingWindow($conversation)) {
            $payload['human_agent'] = true;
        }

        try {
            $result = $this->channels->sendMessage($account, ['to' => $recipient, 'provider_contact_id' => $recipient], $payload);
        } catch (\Throwable $exception) {
            $result = [
                'ok' => false,
                'status' => MessageStatus::Failed->value,
                'response' => ['error' => ['message' => $exception->getMessage()]],
            ];
        }

        $message = Message::query()->create([
            'workspace_id' => $workspace->id,
            'channel_account_id' => $account->id,
            'provider' => $provider,
            'conversation_id' => $conversation->id,
            'contact_id' => $contact->id,
            'direction' => 'outbound',
            'type' => $attachmentMeta['type'] ?? 'text',
            'body' => $body !== '' ? $body : ($attachmentMeta['name'] ?? null),
            'payload' => [
                'attachment' => $attachmentMeta,
                'response' => $result['response'] ?? null,
            ],
            'status' => ($result['status'] ?? null) ?: (($result['ok'] ?? false) ? MessageStatus::Sent->value : MessageStatus::Failed->value),
            'provider_message_id' => $result['provider_message_id'] ?? null,
            'whatsapp_message_id' => $provider === 'whatsapp' ? ($result['provider_message_id'] ?? null) : null,
        ]);

        $conversation->forceFill([
            'channel_account_id' => $account->id,
            'status' => ConversationStatus::Open->value,
            'last_message_at' => now(),
        ])->save();

        $contact->updateQuietly(['last_interaction_at' => now()]);

        return [
            'ok' => (bool) ($result['ok'] ?? false),
            'message' => $this->formatMessage($message),
            'conversation' => $this->formatConversation($conversation->fresh(['contact.tags', 'channelAccount']), $message),
            'error' => ($result['ok'] ?? false) ? null : ($result['error'] ?? data_get($result, 'response.error.message', __('Message failed to send.'))),
            'error_detail' => ($result['ok'] ?? false) ? null : ($result['error_detail'] ?? null),
        ];
    }

    /**
     * Human takeover: stop (or resume) AI chatbot replies for this one conversation.
     */
    public function updateAiPause(?User $user, string|int $conversationId, bool $paused): array
    {
        $conversation = $this->conversationModelForUser($user, $conversationId);

        if ($paused) {
            if (! $conversation->isAiPaused()) {
                $conversation->pauseAi(Conversation::AI_PAUSE_MANUAL, $user?->id);
            }
        } else {
            $conversation->resumeAi();
        }

        return $this->threadPayload($conversation->fresh(['contact.tags', 'channelAccount']));
    }

    /**
     * Sends Meta's "Get messages" request so the Messenger customer can subscribe to offer broadcasts.
     */
    public function requestMessengerOffers(?User $user, string|int $conversationId): array
    {
        $conversation = $this->conversationModelForUser($user, $conversationId);
        $result = app(MessengerMarketingService::class)->requestOptin($conversation);

        if (! $result['ok']) {
            throw ValidationException::withMessages(['messenger_offers' => $result['error'] ?? __('Could not send the request.')]);
        }

        return $this->threadPayload($conversation->fresh(['contact.tags', 'channelAccount']));
    }

    public function updateAutomation(?User $user, string|int $conversationId, bool $enabled): array
    {
        $conversation = $this->conversationModelForUser($user, $conversationId);

        if ($conversation->provider !== 'website_widget') {
            throw ValidationException::withMessages([
                'automated_reply_enabled' => __('Automated chatbot replies can only be changed for website widget conversations.'),
            ]);
        }

        $widget = $this->widgetForConversation($conversation);

        if (! $widget) {
            throw ValidationException::withMessages([
                'automated_reply_enabled' => __('This website widget conversation no longer has a widget configuration.'),
            ]);
        }

        $settings = $widget->settings ?? [];
        $settings['automated_reply_enabled'] = $enabled;
        $widget->forceFill(['settings' => $settings])->save();

        return $this->threadPayload($conversation->fresh(['contact.tags', 'channelAccount']));
    }

    protected function conversationQuery(int $workspaceId, ?User $user = null): Builder
    {
        return Conversation::query()
            ->with(['contact.tags', 'channelAccount'])
            ->where('workspace_id', $workspaceId)
            ->whereIn('provider', $this->inboxProviders())
            ->when($this->shouldLimitToAssignedConversations($user), fn ($query) => $query->where('assigned_to', $user?->id));
    }

    protected function shouldLimitToAssignedConversations(?User $user): bool
    {
        return $user !== null
            && ! $user->can('inbox.view')
            && $user->can('inbox.assigned_only');
    }

    protected function shouldLimitToAssignedContacts(?User $user): bool
    {
        return $user !== null
            && ! $user->can('contacts.view')
            && $user->can('contacts.assigned_only');
    }

    protected function threadPayload(Conversation $conversation, array $filters = []): array
    {
        $conversation->loadMissing(['contact.tags', 'channelAccount']);
        $beforeId = filled($filters['before_id'] ?? null) ? (int) $filters['before_id'] : null;
        $latestMessage = Message::query()
            ->where('workspace_id', $conversation->workspace_id)
            ->where('conversation_id', $conversation->id)
            ->tap(fn (Builder $query) => $this->excludeEventMessages($query))
            ->latest('id')
            ->first();

        $messages = Message::query()
            ->where('workspace_id', $conversation->workspace_id)
            ->where('conversation_id', $conversation->id)
            ->tap(fn (Builder $query) => $this->excludeEventMessages($query))
            ->when($beforeId, fn (Builder $query) => $query->where('id', '<', $beforeId))
            ->orderByDesc('id')
            ->limit(self::MESSAGE_PAGE_SIZE + 1)
            ->get();
        $hasOlderMessages = $messages->count() > self::MESSAGE_PAGE_SIZE;
        $messages = $messages
            ->take(self::MESSAGE_PAGE_SIZE)
            ->sortBy('id')
            ->values();

        return [
            'conversation' => $this->formatConversation($conversation, $latestMessage),
            'messages' => $messages->map(fn (Message $message): array => $this->formatMessage($message))->values()->all(),
            'messages_page' => [
                'per_page' => self::MESSAGE_PAGE_SIZE,
                'has_more' => $hasOlderMessages,
                'next_before_id' => $hasOlderMessages ? $messages->first()?->id : null,
            ],
            'has_channel' => $this->hasReplyChannel((int) $conversation->workspace_id, (string) $conversation->provider),
            'recipient_ready' => $this->recipientReady($conversation),
            'telegram_opt_in' => $this->telegramOptInPayload($conversation),
        ];
    }

    protected function excludeEventMessages(Builder $query): void
    {
        $query->whereNotIn('type', self::EVENT_MESSAGE_TYPES);
    }

    protected function latestMessagesFor(Collection $conversations): Collection
    {
        if ($conversations->isEmpty()) {
            return new Collection;
        }

        return Message::query()
            ->whereIn('conversation_id', $conversations->pluck('id'))
            ->tap(fn (Builder $query) => $this->excludeEventMessages($query))
            ->orderByDesc('id')
            ->get()
            ->unique('conversation_id')
            ->keyBy('conversation_id');
    }

    protected function connectedAccount(int $workspaceId, string $provider): ?ChannelAccount
    {
        return ChannelAccount::query()
            ->where('workspace_id', $workspaceId)
            ->where('provider', $provider)
            ->where('status', ChannelAccountStatus::Connected->value)
            ->orderByDesc('connected_at')
            ->orderByDesc('id')
            ->first();
    }

    protected function connectedConversationAccount(Conversation $conversation): ?ChannelAccount
    {
        $account = $conversation->channelAccount;

        if ($account?->status === ChannelAccountStatus::Connected) {
            return $account;
        }

        return null;
    }

    protected function hasConnectedInboxChannel(int $workspaceId): bool
    {
        return Conversation::query()
            ->where('workspace_id', $workspaceId)
            ->where('provider', 'website_widget')
            ->exists()
            || ChannelAccount::query()
                ->where('workspace_id', $workspaceId)
                ->whereIn('provider', $this->inboxProviders())
                ->where('status', ChannelAccountStatus::Connected->value)
                ->exists();
    }

    protected function counts(int $workspaceId, ?string $provider = null, int $userId = 0): array
    {
        $query = fn (): Builder => Conversation::query()
            ->where('workspace_id', $workspaceId)
            ->whereIn('provider', $this->inboxProviders())
            ->when($provider, fn (Builder $query) => $query->where('provider', $provider));

        return [
            'all' => $query()->count(),
            'open' => $query()->where('status', ConversationStatus::Open->value)->count(),
            'resolved' => $query()->where('status', ConversationStatus::Resolved->value)->count(),
            'unread' => $this->constrainUnread($query(), $userId)->count(),
        ];
    }

    protected function channelOptions(int $workspaceId): array
    {
        $connected = ChannelAccount::query()
            ->where('workspace_id', $workspaceId)
            ->whereIn('provider', $this->inboxProviders())
            ->where('status', ChannelAccountStatus::Connected->value)
            ->selectRaw('provider, count(*) as aggregate')
            ->groupBy('provider')
            ->pluck('aggregate', 'provider');
        $conversationCounts = Conversation::query()
            ->where('workspace_id', $workspaceId)
            ->whereIn('provider', $this->inboxProviders())
            ->selectRaw('provider, count(*) as aggregate')
            ->groupBy('provider')
            ->pluck('aggregate', 'provider');

        $providers = collect($this->inboxProviders())
            ->map(fn (string $provider): array => [
                'value' => $provider,
                'label' => $this->providerLabel($provider),
                'icon' => $this->providerIcon($provider),
                'connected' => $provider === 'website_widget'
                    ? ((int) ($conversationCounts[$provider] ?? 0)) > 0
                    : ((int) ($connected[$provider] ?? 0)) > 0,
                'count' => (int) ($conversationCounts[$provider] ?? 0),
            ])
            ->filter(fn (array $provider): bool => $provider['connected'] || $provider['count'] > 0)
            ->values();

        return collect([
            ['value' => 'all', 'label' => __('All channels'), 'icon' => 'ph-chats-circle', 'connected' => $connected->isNotEmpty() || $conversationCounts->isNotEmpty(), 'count' => (int) $conversationCounts->sum()],
            ...$providers->all(),
        ])->values()->all();
    }

    /**
     * When Meta still blocks sending on this channel (display name pending, payment missing, …),
     * say so above the composer with a link to the channel checklist.
     *
     * @return array{message: string, url: string|null}|null
     */
    protected function channelSendWarning(Conversation $conversation): ?array
    {
        $readiness = data_get($conversation->channelAccount?->settings, 'readiness');

        if (! is_array($readiness) || ! in_array('send', (array) ($readiness['blocked_features'] ?? []), true)) {
            return null;
        }

        $route = match ($conversation->provider) {
            'whatsapp' => 'user.whatsapp-cloud.channel-setup',
            'messenger', 'instagram', 'threads' => 'user.meta-social.setup',
            default => null,
        };

        return [
            'message' => (string) ($readiness['headline'] ?? __('This channel still needs setup in Meta before messages can be sent.')),
            'url' => $route && Route::has($route) ? route($route) : null,
        ];
    }

    protected function formatConversation(Conversation $conversation, ?Message $latestMessage = null): array
    {
        $contact = $conversation->contact;
        $name = $contact?->name ?: $contact?->phone ?: __('Unknown contact');
        $labels = collect($conversation->labels ?? [])
            ->filter()
            ->values()
            ->all();

        if ($labels === [] && $contact?->relationLoaded('tags')) {
            $labels = $contact->tags->pluck('name')->take(2)->values()->all();
        }

        return [
            'id' => $conversation->id,
            'contact_id' => $contact?->id,
            'name' => $name,
            'initials' => $this->initials($name),
            'phone' => $contact?->phone,
            'email' => $contact?->email,
            'provider' => $conversation->provider,
            'provider_label' => $this->providerLabel((string) $conversation->provider),
            'provider_icon' => $this->providerIcon((string) $conversation->provider),
            'status' => $conversation->status?->value ?? (string) $conversation->status,
            'labels' => $labels,
            'channel_name' => $conversation->channelAccount?->name,
            'channel_warning' => $this->channelSendWarning($conversation),
            'recipient_ready' => $this->recipientReady($conversation),
            'can_reply' => $this->canReply($conversation),
            'reply_disabled_reason' => $this->replyDisabledReason($conversation),
            'automated_reply_enabled' => $this->automatedReplyEnabled($conversation),
            'ai_supported' => in_array((string) $conversation->provider, ['website_widget', 'whatsapp', 'messenger', 'instagram'], true),
            'ai_paused' => $conversation->isAiPaused(),
            'ai_pause_reason' => $conversation->ai_pause_reason,
            'ai_paused_at' => optional($conversation->ai_paused_at)->toIso8601String(),
            'messenger_offers' => $conversation->provider === 'messenger'
                ? ['subscribed' => app(MessengerMarketingService::class)->isSubscribed($conversation)]
                : null,
            'attachment_supported' => $this->supportsAttachments((string) $conversation->provider),
            'last_message' => $latestMessage ? $this->lastMessageSnippet($latestMessage) : __('No messages yet.'),
            'last_message_direction' => $latestMessage?->direction,
            'last_message_status' => $latestMessage?->status?->value ?? $latestMessage?->status,
            'last_message_at' => optional($conversation->last_message_at ?: $latestMessage?->created_at)->toIso8601String(),
            'last_message_time' => $this->shortTime($conversation->last_message_at ?: $latestMessage?->created_at),
            'unread_count' => 0,
            'is_unread' => false,
            ...$this->replyWindow($conversation),
        ];
    }

    protected function lastMessageSnippet(Message $message): string
    {
        if (filled(data_get($message->payload, 'deleted_at'))) {
            return __('This message was deleted');
        }

        if (filled($message->body)) {
            return (string) $message->body;
        }

        if ($message->type === 'template') {
            $templateName = data_get($message->payload, 'template_name')
                ?: data_get($message->payload, 'meta_payload.template.name');
            $templateBody = $this->templateMessageBody($message, $templateName);

            return filled($templateBody) ? $templateBody : (filled($templateName) ? __('Template: :name', ['name' => $templateName]) : __('WhatsApp template message'));
        }

        $attachmentType = data_get($message->payload, 'attachment.type') ?: $message->type;
        $attachmentName = data_get($message->payload, 'attachment.name');

        return match ($attachmentType) {
            'image' => __('Photo'),
            'video' => __('Video'),
            'audio' => __('Voice message'),
            'document' => filled($attachmentName) ? (string) preg_replace('/^[0-9a-fA-F-]{36}-/', '', (string) $attachmentName) : __('Document'),
            'system' => (string) data_get($message->payload, 'system.body', __('Account notice')),
            'unsupported' => __('Unsupported message type. Ask the customer to resend it as text, an image or a voice note.'),
            default => filled($attachmentName) ? (string) preg_replace('/^[0-9a-fA-F-]{36}-/', '', (string) $attachmentName) : '',
        };
    }

    protected function formatMessage(Message $message): array
    {
        return [
            'id' => $message->id,
            'direction' => $message->direction,
            'type' => $message->type,
            'body' => $this->messageBody($message),
            'attachment' => $this->messageAttachment($message),
            'reactions' => array_values(array_filter((array) data_get($message->payload, 'reactions', []))),
            'is_edited' => filled(data_get($message->payload, 'edited_at')),
            'is_deleted' => filled(data_get($message->payload, 'deleted_at')),
            'is_notice' => in_array($message->type, ['system', 'unsupported'], true),
            'status' => $message->status?->value ?? (string) $message->status,
            'error' => $this->messageError($message),
            'provider_message_id' => $message->provider_message_id,
            'created_at' => optional($message->created_at)->toIso8601String(),
            'time' => $message->created_at?->local()->format('H:i'),
        ];
    }

    /**
     * Why Meta failed an outbound message, in words the owner can act on.
     */
    protected function messageError(Message $message): ?string
    {
        if (($message->status?->value ?? (string) $message->status) !== MessageStatus::Failed->value) {
            return null;
        }

        $error = data_get($message->payload, 'delivery_error');

        if (is_array($error)) {
            return implode(' ', array_filter([$error['message'] ?? null, $error['action'] ?? null, $error['meta_detail'] ?? null])) ?: null;
        }

        $response = data_get($message->payload, 'response');

        if (! is_array($response) || ! is_array($response['error'] ?? null)) {
            return null;
        }

        $translated = app(MetaErrorTranslator::class)->translate($response);

        return implode(' ', array_filter([$translated['message'], $translated['action'], $translated['meta_detail']]));
    }

    protected function messageBody(Message $message): string
    {
        if (filled(data_get($message->payload, 'deleted_at'))) {
            return __('This message was deleted');
        }

        if (filled($message->body)) {
            return (string) $message->body;
        }

        if ($message->type === 'template') {
            $templateName = data_get($message->payload, 'template_name')
                ?: data_get($message->payload, 'meta_payload.template.name');
            $templateBody = $this->templateMessageBody($message, $templateName);

            if (filled($templateBody)) {
                return $templateBody;
            }

            return filled($templateName)
                ? __('Template: :name', ['name' => $templateName])
                : __('WhatsApp template message');
        }

        $attachment = $this->messageAttachment($message);
        if (is_array($attachment)) {
            return '';
        }

        return match ($message->type) {
            'audio' => __('Voice message (media unavailable)'),
            'video' => __('Video (media unavailable)'),
            'image' => __('Image (media unavailable)'),
            'document' => __('Document (media unavailable)'),
            'sticker' => __('Sticker (media unavailable)'),
            'location' => __('Location shared'),
            'contacts', 'contact' => __('Contact shared'),
            'system' => (string) data_get($message->payload, 'system.body', __('Account notice')),
            'unsupported' => __('Unsupported message type. Ask the customer to resend it as text, an image or a voice note.'),
            default => '',
        };
    }

    protected function outboundPayload(string $body, ?array $attachment): array
    {
        if ($attachment === null) {
            return [
                'type' => 'text',
                'body' => $body,
            ];
        }

        return [
            'type' => $attachment['type'],
            'body' => $body,
            'caption' => $body,
            'url' => $attachment['url'],
            'filename' => $attachment['name'],
            'mime_type' => $attachment['mime_type'],
        ];
    }

    protected function threadsReplyTarget(Conversation $conversation): ?string
    {
        return Message::query()
            ->where('workspace_id', $conversation->workspace_id)
            ->where('conversation_id', $conversation->id)
            ->where('provider', 'threads')
            ->where('direction', 'inbound')
            ->whereNotNull('provider_message_id')
            ->latest('id')
            ->value('provider_message_id');
    }

    /**
     * A reply goes to the comment only while the customer's latest inbound item is a comment; a newer DM wins.
     */
    protected function instagramCommentReplyTarget(Conversation $conversation): ?string
    {
        $latest = Message::query()
            ->where('workspace_id', $conversation->workspace_id)
            ->where('conversation_id', $conversation->id)
            ->where('provider', 'instagram')
            ->where('direction', 'inbound')
            ->latest('id')
            ->first(['type', 'provider_message_id']);

        return $latest?->type === 'comment' ? $latest->provider_message_id : null;
    }

    protected function storeAttachment(int $workspaceId, UploadedFile $attachment): array
    {
        $path = $attachment->store("inbox/{$workspaceId}/".now()->format('Y/m'), 'public');
        $mimeType = (string) $attachment->getMimeType();
        $name = $attachment->getClientOriginalName();

        return [
            'disk' => 'public',
            'path' => $path,
            'url' => url(Storage::disk('public')->url($path)),
            'name' => $name,
            'mime_type' => $mimeType,
            'size' => (int) $attachment->getSize(),
            'type' => $this->attachmentMessageType($mimeType),
        ];
    }

    protected function attachmentMessageType(string $mimeType): string
    {
        return match (true) {
            str_starts_with($mimeType, 'image/') => 'image',
            str_starts_with($mimeType, 'video/') => 'video',
            str_starts_with($mimeType, 'audio/') => 'audio',
            default => 'document',
        };
    }

    protected function messageAttachment(Message $message): ?array
    {
        $attachment = data_get($message->payload, 'attachment');

        if (is_array($attachment)) {
            return $attachment;
        }

        if (in_array($message->type, ['audio', 'video', 'image', 'document', 'sticker'], true)) {
            $rawMediaId = data_get($message->payload, (string) data_get($message->payload, 'type', $message->type).'.id')
                ?: data_get($message->payload, $message->type.'.id')
                ?: data_get($message->payload, 'media_id');

            if (filled($rawMediaId) && $message->provider === 'whatsapp') {
                $account = $message->channelAccount ?: $this->connectedAccount((int) $message->workspace_id, 'whatsapp');
                if ($account) {
                    try {
                        $recovered = app(InboundMessageAttachmentService::class)->forWhatsApp($account, (array) $message->payload);
                        if ($recovered) {
                            $payload = (array) $message->payload;
                            $payload['attachment'] = $recovered;
                            $message->updateQuietly(['payload' => $payload]);

                            return $recovered;
                        }
                    } catch (\Throwable) {
                        // Media may have expired on Meta servers
                    }
                }
            }
        }

        return null;
    }

    protected function recordFailedSend(
        int $workspaceId,
        Conversation $conversation,
        ?Contact $contact,
        ?ChannelAccount $account,
        string $provider,
        string $body,
        ?array $attachmentMeta,
        string $error,
    ): array {
        $message = Message::query()->create([
            'workspace_id' => $workspaceId,
            'channel_account_id' => $account?->id,
            'provider' => $provider,
            'conversation_id' => $conversation->id,
            'contact_id' => $contact?->id,
            'direction' => 'outbound',
            'type' => $attachmentMeta['type'] ?? 'text',
            'body' => $body !== '' ? $body : ($attachmentMeta['name'] ?? null),
            'payload' => [
                'attachment' => $attachmentMeta,
                'response' => ['error' => ['message' => $error]],
            ],
            'status' => MessageStatus::Failed->value,
        ]);

        $conversation->forceFill([
            'channel_account_id' => $account?->id ?: $conversation->channel_account_id,
            'status' => ConversationStatus::Open->value,
            'last_message_at' => now(),
        ])->save();

        $contact?->updateQuietly(['last_interaction_at' => now()]);

        return [
            'ok' => false,
            'message' => $this->formatMessage($message),
            'conversation' => $this->formatConversation($conversation->fresh(['contact.tags', 'channelAccount']), $message),
            'error' => $error,
        ];
    }

    protected function recordWebsiteWidgetReply(int $workspaceId, Conversation $conversation, ?Contact $contact, string $body, ?array $attachmentMeta = null): array
    {
        if (! $contact) {
            return $this->recordFailedSend(
                $workspaceId,
                $conversation,
                null,
                null,
                'website_widget',
                $body,
                $attachmentMeta,
                __('This website chat no longer has a visitor contact.')
            );
        }

        $message = Message::query()->create([
            'workspace_id' => $workspaceId,
            'provider' => 'website_widget',
            'conversation_id' => $conversation->id,
            'contact_id' => $contact->id,
            'direction' => 'outbound',
            'type' => $attachmentMeta['type'] ?? 'text',
            'body' => $body !== '' ? $body : ($attachmentMeta['name'] ?? null),
            'payload' => [
                'source' => 'agent_reply',
                'attachment' => $attachmentMeta,
            ],
            'status' => MessageStatus::Sent->value,
        ]);

        $conversation->forceFill([
            'status' => ConversationStatus::Open->value,
            'last_message_at' => now(),
        ])->save();

        $contact->updateQuietly(['last_interaction_at' => now()]);

        return [
            'ok' => true,
            'message' => $this->formatMessage($message),
            'conversation' => $this->formatConversation($conversation->fresh(['contact.tags', 'channelAccount']), $message),
            'error' => null,
        ];
    }

    protected function templateMessageBody(Message $message, ?string $templateName): ?string
    {
        if ($message->provider !== 'whatsapp' || blank($templateName)) {
            return null;
        }

        $language = data_get($message->payload, 'language')
            ?: data_get($message->payload, 'meta_payload.template.language.code')
            ?: 'en_US';

        $template = MessageTemplate::query()
            ->where('workspace_id', $message->workspace_id)
            ->where('provider', 'whatsapp')
            ->where('name', $templateName)
            ->where('language', $language)
            ->first();

        if (! $template) {
            return null;
        }

        $contact = $message->contact;
        $variables = data_get($message->payload, 'variables', []);

        $body = collect($template->components ?? [])
            ->filter(fn (array $component): bool => in_array(strtoupper((string) ($component['type'] ?? '')), ['HEADER', 'BODY', 'FOOTER'], true))
            ->map(fn (array $component): string => (string) ($component['text'] ?? ''))
            ->filter()
            ->map(fn (string $text): string => $contact ? $this->variables->map($text, $contact, $variables) : $text)
            ->implode("\n\n");

        return filled($body) ? $body : null;
    }

    protected function providerContactId(Contact $contact, string $provider): ?string
    {
        $identity = $this->providerIdentity($contact, $provider);

        if ($identity?->provider_contact_id) {
            return (string) $identity->provider_contact_id;
        }

        if ($provider === 'whatsapp' && filled($contact->phone)) {
            return ltrim((string) $contact->phone, '+');
        }

        return null;
    }

    protected function recipientFor(?Contact $contact, string $provider): ?string
    {
        if (! $contact) {
            return null;
        }

        if ($provider === 'whatsapp') {
            return filled($contact->phone) ? (string) $contact->phone : $this->providerContactId($contact, $provider);
        }

        return $this->providerContactId($contact, $provider);
    }

    protected function providerIdentity(Contact $contact, string $provider): ?ContactProviderIdentity
    {
        if (! $contact->relationLoaded('identities')) {
            return $contact->identities()
                ->where('provider', $provider)
                ->orderByDesc('last_interaction_at')
                ->orderByDesc('id')
                ->first();
        }

        return $contact->identities
            ->where('provider', $provider)
            ->sortByDesc(fn (ContactProviderIdentity $identity): string => (string) ($identity->last_interaction_at?->timestamp ?? $identity->id))
            ->first();
    }

    protected function hasReplyChannel(int $workspaceId, string $provider): bool
    {
        if ($provider === 'website_widget') {
            return true;
        }

        return $this->connectedAccount($workspaceId, $provider) !== null
            || ChannelAccount::query()
                ->where('workspace_id', $workspaceId)
                ->where('provider', $provider)
                ->exists();
    }

    protected function supportsAttachments(string $provider): bool
    {
        return in_array($provider, ['whatsapp', 'telegram', 'messenger', 'instagram', 'website_widget'], true);
    }

    protected function recipientReady(Conversation $conversation): bool
    {
        $contact = $conversation->contact;

        if (! $contact) {
            return filled($conversation->provider_conversation_id);
        }

        if ($conversation->provider === 'website_widget') {
            return true;
        }

        if ($conversation->provider === 'telegram') {
            return $this->providerIdentity($contact, 'telegram') !== null;
        }

        return filled($this->recipientFor($contact, (string) $conversation->provider));
    }

    protected function canReply(Conversation $conversation): bool
    {
        if ($conversation->provider === 'website_widget') {
            return ! $this->automatedReplyEnabled($conversation);
        }

        $hasChannel = $this->connectedConversationAccount($conversation) !== null
            || $this->hasReplyChannel((int) $conversation->workspace_id, (string) $conversation->provider);

        return $hasChannel && $this->recipientReady($conversation);
    }

    protected function replyDisabledReason(Conversation $conversation): ?string
    {
        if ($conversation->provider === 'website_widget' && $this->automatedReplyEnabled($conversation)) {
            return __('Automated chatbot replies are enabled for this widget. Turn them off before replying from Inbox.');
        }

        return null;
    }

    protected function automatedReplyEnabled(Conversation $conversation): bool
    {
        return (bool) $this->widgetForConversation($conversation)?->automatedReplyEnabled();
    }

    protected function widgetForConversation(Conversation $conversation): ?ChatbotWidget
    {
        if ($conversation->provider !== 'website_widget') {
            return null;
        }

        return ChatbotWidgetSession::query()
            ->where('workspace_id', $conversation->workspace_id)
            ->where('conversation_id', $conversation->id)
            ->with('widget')
            ->latest('id')
            ->first()
            ?->widget;
    }

    protected function telegramOptInPayload(Conversation $conversation): ?array
    {
        if ($conversation->provider !== 'telegram' || ! $conversation->contact) {
            return null;
        }

        if ($this->providerIdentity($conversation->contact, 'telegram')) {
            return null;
        }

        return $this->telegramOptIns->linkFor($conversation->contact);
    }

    protected function providerFilter(mixed $provider): ?string
    {
        $provider = is_string($provider) ? strtolower($provider) : null;

        return in_array($provider, $this->inboxProviders(), true) ? $provider : null;
    }

    protected function providerLabel(string $provider): string
    {
        return __(config("marketing-channels.providers.{$provider}.label", ucfirst($provider)));
    }

    protected function providerIcon(string $provider): string
    {
        return config("marketing-channels.providers.{$provider}.icon", 'ph-chats-circle');
    }

    /**
     * @return array<int, string>
     */
    protected function inboxProviders(): array
    {
        return collect(config('marketing-channels.providers', []))
            ->filter(fn (array $provider): bool => (bool) ($provider['inbox'] ?? false))
            ->keys()
            ->values()
            ->all();
    }

    /**
     * Messenger and Instagram accept free replies for 24 hours after the customer's last message.
     * A team member can answer for up to 7 days with Meta's HUMAN_AGENT tag.
     */
    protected function outsideStandardMessagingWindow(Conversation $conversation): bool
    {
        $lastInboundAt = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'inbound')
            ->max('created_at');

        return $lastInboundAt !== null && Carbon::parse($lastInboundAt)->lt(now()->subDay());
    }

    protected function initials(string $name): string
    {
        $parts = Str::of($name)->squish()->explode(' ')->filter()->values();

        return $parts->take(2)->map(fn (string $part): string => Str::upper(Str::substr($part, 0, 1)))->implode('') ?: 'WA';
    }

    protected function shortTime(mixed $date): ?string
    {
        if (! $date) {
            return null;
        }

        return $date->local()->isToday() ? $date->local()->format('H:i') : $date->diffForHumans(null, true, true);
    }
}
