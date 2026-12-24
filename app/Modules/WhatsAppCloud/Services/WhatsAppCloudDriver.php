<?php

namespace App\Modules\WhatsAppCloud\Services;

use App\Modules\Campaigns\Models\Campaign;
use App\Modules\Commerce\Services\OrderIntakeService;
use App\Modules\Commerce\Services\OrderWhatsAppTemplateFallbackService;
use App\Modules\Commerce\Services\WhatsAppCustomerAuthService;
use App\Modules\Contacts\Enums\ContactOptInStatus;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\ContactProviderIdentity;
use App\Modules\Contacts\Services\ContactConsentService;
use App\Modules\Inbox\Enums\ConversationStatus;
use App\Modules\Inbox\Enums\MessageStatus;
use App\Modules\Inbox\Models\Conversation;
use App\Modules\Inbox\Models\Message;
use App\Modules\MarketingChannels\Contracts\MarketingChannelDriver;
use App\Modules\MarketingChannels\Enums\ChannelAccountStatus;
use App\Modules\MarketingChannels\Enums\ChannelWebhookEventStatus;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MarketingChannels\Models\ChannelWebhookEvent;
use App\Modules\MarketingChannels\Services\ChannelReadiness\ChannelReadinessService;
use App\Modules\MarketingChannels\Services\InboundMessageAttachmentService;
use App\Modules\MarketingChannels\Services\MetaErrorTranslator;
use App\Modules\MessageTemplates\Enums\MessageTemplateStatus;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use App\Modules\MessageTemplates\Models\MessageTemplateSubmission;
use App\Modules\MessageTemplates\Services\MessageTemplateService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WhatsAppCloudDriver implements MarketingChannelDriver
{
    public function __construct(protected WhatsAppCloudClient $client, protected WhatsAppMessagePayloadBuilder $payloads) {}

    public function provider(): string
    {
        return 'whatsapp';
    }

    public function sendMessage(ChannelAccount $account, array $recipient, array $payload): array
    {
        $phone = preg_replace('/\D+/', '', (string) ($recipient['phone'] ?? $recipient['to'] ?? ''));
        $token = (string) $account->credential('access_token');

        $metaPayload = $payload['meta_payload'] ?? $this->payloads->build($phone, $payload);

        if (trim((string) ($metaPayload['to'] ?? $phone)) === '') {
            $error = __('This customer has no WhatsApp number, so the message was not sent.');

            return [
                'ok' => false,
                'provider' => $this->provider(),
                'provider_message_id' => null,
                'status' => MessageStatus::Failed->value,
                'error_code' => 'missing_recipient',
                'error' => $error,
                'response' => ['error' => ['message' => $error]],
            ];
        }

        try {
            $response = $this->client->sendMessage((string) $account->provider_phone_id, $token, $metaPayload);
        } catch (\Throwable $exception) {
            Log::warning('WhatsApp send failed.', [
                'channel_account_id' => $account->id,
                'workspace_id' => $account->workspace_id,
                'error_code' => 'connection_error',
                'error' => $exception->getMessage(),
            ]);

            return [
                'ok' => false,
                'provider' => $this->provider(),
                'provider_message_id' => null,
                'status' => MessageStatus::Failed->value,
                'error_code' => 'connection_error',
                'error' => $exception->getMessage(),
                'response' => ['error' => ['message' => $exception->getMessage()]],
            ];
        }

        $json = $response->json() ?? [];

        if (! $response->successful()) {
            Log::warning('WhatsApp send failed.', [
                'channel_account_id' => $account->id,
                'workspace_id' => $account->workspace_id,
                'http_status' => $response->status(),
                'error_code' => data_get($json, 'error.code'),
                'error_subcode' => data_get($json, 'error.error_subcode'),
                'error' => data_get($json, 'error.message'),
                'details' => data_get($json, 'error.error_data.details'),
            ]);
        }

        return [
            'ok' => $response->successful(),
            'provider' => $this->provider(),
            'provider_message_id' => data_get($json, 'messages.0.id'),
            'http_status' => $response->status(),
            'status' => $response->successful() ? MessageStatus::Sent->value : MessageStatus::Failed->value,
            'error_code' => data_get($json, 'error.code'),
            'error' => data_get($json, 'error.error_user_msg') ?: data_get($json, 'error.error_data.details') ?: data_get($json, 'error.message'),
            'response' => $json,
            'rate_limit' => [
                'business_use_case' => $response->header('x-business-use-case-usage'),
                'app_usage' => $response->header('x-app-usage'),
                'page_usage' => $response->header('x-page-usage'),
            ],
        ];
    }

    public function verifyWebhook(Request $request, ChannelAccount $account): bool
    {
        $mode = $request->query('hub_mode') ?? $request->query('hub.mode');
        $token = $request->query('hub_verify_token') ?? $request->query('hub.verify_token');
        $challenge = $request->query('hub_challenge') ?? $request->query('hub.challenge');

        return $mode === 'subscribe'
            && filled($challenge)
            && filled($token)
            && hash_equals((string) $account->webhook_verify_token, (string) $token);
    }

    public function handleWebhook(Request $request, ChannelAccount $account): array
    {
        $payload = $request->all();
        $eventType = $this->eventType($payload);
        $eventId = $this->eventId($payload);

        $event = ChannelWebhookEvent::query()->firstOrCreate(
            ['provider' => $this->provider(), 'provider_event_id' => $eventId],
            [
                'channel_account_id' => $account->id,
                'workspace_id' => $account->workspace_id,
                'event_type' => $eventType,
                'payload' => $payload,
                'headers' => $request->headers->all(),
                'status' => ChannelWebhookEventStatus::Pending->value,
            ]
        );

        if ($event->processed_at) {
            return ['ok' => true, 'duplicate' => true, 'event_id' => $event->id];
        }

        try {
            foreach ($this->messages($payload) as $message) {
                $this->persistInboundMessage($account, $message);
            }

            foreach ($this->statuses($payload) as $status) {
                $this->persistStatus($account, $status);
            }

            foreach ($this->historyThreads($payload) as $thread) {
                $this->persistHistoryThread($account, $thread);
            }

            foreach ($this->messageEchoes($payload) as $echo) {
                $this->persistMessageEcho($account, $echo);
            }

            foreach ($this->syncedContacts($payload) as $contact) {
                $this->persistSyncedContact($account, $contact);
            }

            foreach ($this->templateUpdates($payload, $account) as $update) {
                $this->persistTemplateUpdate($account, $update['field'], $update['value']);
            }

            $this->recheckOnAccountChange($account, $payload);

            $event->update(['status' => ChannelWebhookEventStatus::Processed->value, 'processed_at' => now()]);

            return ['ok' => true, 'event_id' => $event->id, 'type' => $eventType];
        } catch (\Throwable $exception) {
            $event->update(['status' => ChannelWebhookEventStatus::Failed->value, 'error' => $exception->getMessage()]);

            throw $exception;
        }
    }

    public function syncTemplates(ChannelAccount $account): array
    {
        $templates = [];
        $after = null;
        $response = null;

        for ($page = 0; $page < 50; $page++) {
            $response = $this->client->syncTemplates((string) $account->provider_account_id, (string) $account->credential('access_token'), $after);

            if (! $response->successful()) {
                break;
            }

            $templates = array_merge($templates, $response->json('data') ?? []);
            $after = $response->json('paging.cursors.after');

            if (blank($response->json('paging.next')) || blank($after)) {
                break;
            }
        }

        $isComplete = $response?->successful() ?? false;
        $keptTemplateIds = [];
        $synced = 0;

        foreach ($templates as $template) {
            $reason = strtoupper((string) ($template['rejected_reason'] ?? 'NONE'));
            $localTemplate = MessageTemplate::query()->updateOrCreate(
                [
                    'workspace_id' => $account->workspace_id,
                    'name' => $template['name'] ?? 'template_'.$synced,
                    'language' => $template['language'] ?? 'en_US',
                ],
                [
                    'provider' => $this->provider(),
                    'template_kind' => $this->templateKind($template['components'] ?? []),
                    'category' => strtolower($template['category'] ?? 'marketing'),
                    'components' => $template['components'] ?? [],
                    'body' => $this->syncedBody($template),
                    'rejection_reason' => $reason !== 'NONE' && $reason !== '' ? $reason : null,
                    'submission_payload' => $template,
                ]
            );
            $keptTemplateIds[] = $localTemplate->id;

            MessageTemplateSubmission::query()->updateOrCreate(
                [
                    'workspace_id' => $account->workspace_id,
                    'message_template_id' => $localTemplate->id,
                    'provider_account_id' => (string) $account->provider_account_id,
                ],
                [
                    'channel_account_id' => $account->id,
                    'provider' => $this->provider(),
                    'whatsapp_template_id' => $template['id'] ?? null,
                    'status' => $this->templateStatus($template['status'] ?? null),
                    'submission_payload' => $template,
                    'meta_response' => $template,
                    'synced_at' => now(),
                ]
            );

            $this->refreshTemplateSummaryStatus($localTemplate);
            $synced++;
        }

        if ($isComplete) {
            $this->forgetTemplatesRemovedOnMeta($account, $keptTemplateIds);
        }

        $settings = $account->settings ?? [];
        $status = $account->status;
        if ($isComplete) {
            unset($settings['last_error']);
            $status = ChannelAccountStatus::Connected;
        } else {
            $payload = (array) ($response?->json() ?? []);
            $settings['last_error'] = Str::limit(app(MetaErrorTranslator::class)->summary($payload, __('Template sync failed.')), 1000);
            Log::warning('WhatsApp template sync failed.', [
                'channel_account_id' => $account->id,
                'http_status' => $response?->status(),
                'error' => data_get($payload, 'error'),
            ]);
            if ($this->isAccessLost($response?->status(), $payload)) {
                $status = ChannelAccountStatus::Error;
            }
        }

        $account->update(['last_synced_at' => now(), 'status' => $status instanceof ChannelAccountStatus ? $status->value : $status, 'settings' => $settings]);

        return ['ok' => $isComplete, 'synced' => $synced, 'response' => $response?->json()];
    }

    /**
     * Templates deleted in WhatsApp Manager disappear from Meta's list; drop their submission here and
     * let the summary status fall back (to draft when no other account still has them).
     *
     * @param  array<int, int>  $keptTemplateIds
     */
    protected function forgetTemplatesRemovedOnMeta(ChannelAccount $account, array $keptTemplateIds): void
    {
        MessageTemplateSubmission::query()
            ->where('workspace_id', $account->workspace_id)
            ->where('provider_account_id', (string) $account->provider_account_id)
            ->whereNotNull('whatsapp_template_id')
            ->whereNotIn('message_template_id', $keptTemplateIds)
            ->with('template')
            ->get()
            ->each(function (MessageTemplateSubmission $submission): void {
                $template = $submission->template;
                $submission->delete();

                if ($template) {
                    $this->refreshTemplateSummaryStatus($template);
                }
            });
    }

    /**
     * @param  array<string, mixed>  $template
     */
    /**
     * Auth or permission failures mean the channel really lost access; temporary Meta errors do not.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function isAccessLost(?int $httpStatus, array $payload): bool
    {
        $code = (int) data_get($payload, 'error.code');
        $subcode = (int) data_get($payload, 'error.error_subcode');

        return in_array($httpStatus, [401, 403], true)
            || in_array($code, [10, 190, 200], true)
            || ($code === 100 && $subcode === 33);
    }

    protected function syncedBody(array $template): string
    {
        $body = collect($template['components'] ?? [])->firstWhere('type', 'BODY');

        if (filled($body['text'] ?? null)) {
            return (string) $body['text'];
        }

        return app(MessageTemplateService::class)->bodyFromComponents($template['components'] ?? []);
    }

    public function getHealthStatus(ChannelAccount $account): array
    {
        return [
            'provider' => $this->provider(),
            'status' => $account->status,
            'connected' => $account->status === ChannelAccountStatus::Connected,
            'last_synced_at' => $account->last_synced_at,
            'has_credentials' => filled($account->credential('access_token')),
        ];
    }

    /**
     * Collects one webhook value key across every entry and change, discarding the
     * null placeholders data_get() yields for changes that omit the key.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function flattenValues(array $payload, string $key): array
    {
        return array_values(array_filter(
            Arr::flatten(data_get($payload, 'entry.*.changes.*.value.'.$key, []), 1),
            static fn ($item): bool => is_array($item),
        ));
    }

    /**
     * Meta sends the sender's WhatsApp name in the sibling `contacts` block (matched to the message by
     * `wa_id`), not inside the message, so it is copied onto each message as `profile.name`.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function messages(array $payload): array
    {
        $messages = [];

        foreach ((array) data_get($payload, 'entry.*.changes.*.value', []) as $value) {
            if (! is_array($value)) {
                continue;
            }

            $names = collect((array) ($value['contacts'] ?? []))
                ->filter(fn ($contact): bool => is_array($contact) && filled(data_get($contact, 'profile.name')))
                ->mapWithKeys(fn (array $contact): array => [(string) ($contact['wa_id'] ?? '') => Contact::cleanProfileName((string) data_get($contact, 'profile.name'))]);

            foreach ((array) ($value['messages'] ?? []) as $message) {
                if (! is_array($message)) {
                    continue;
                }

                $name = $names->get((string) ($message['from'] ?? ''));

                if ($name && blank(data_get($message, 'profile.name'))) {
                    $message['profile']['name'] = $name;
                }

                $messages[] = $message;
            }
        }

        return $messages;
    }

    protected function statuses(array $payload): array
    {
        return $this->flattenValues($payload, 'statuses');
    }

    /**
     * Chat history threads Meta backfills after a coexistence onboarding.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function historyThreads(array $payload): array
    {
        return $this->flattenValues($payload, 'history');
    }

    /**
     * Echoes of messages the business sent from the WhatsApp Business app while in coexistence.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function messageEchoes(array $payload): array
    {
        return $this->flattenValues($payload, 'message_echoes');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function syncedContacts(array $payload): array
    {
        return $this->flattenValues($payload, 'contacts');
    }

    /**
     * Meta announces display name decisions, account reviews, quality and limit changes by
     * webhook, so refresh the channel checklist after the response when one arrives.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function recheckOnAccountChange(ChannelAccount $account, array $payload): void
    {
        $fields = ['account_update', 'account_review_update', 'phone_number_name_update', 'phone_number_quality_update', 'business_capability_update'];
        $changed = collect((array) data_get($payload, 'entry', []))
            ->flatMap(fn ($entry): array => (array) data_get($entry, 'changes', []))
            ->contains(fn ($change): bool => in_array(data_get($change, 'field'), $fields, true));

        if (! $changed) {
            return;
        }

        $accountId = $account->id;

        dispatch(function () use ($accountId): void {
            $channel = ChannelAccount::query()->find($accountId);

            if ($channel) {
                app(ChannelReadinessService::class)->check($channel);
            }
        })->afterResponse();
    }

    /**
     * Meta pushes review results, category changes and quality changes for templates as separate webhook fields.
     *
     * @return array<int, array{field: string, value: array<string, mixed>}>
     */
    protected function templateUpdates(array $payload, ?ChannelAccount $account = null): array
    {
        $fields = ['message_template_status_update', 'template_category_update', 'message_template_quality_update'];
        $updates = [];

        foreach ((array) data_get($payload, 'entry', []) as $entry) {
            if ($account && (string) ($entry['id'] ?? '') !== (string) $account->provider_account_id) {
                continue;
            }

            foreach ((array) data_get($entry, 'changes', []) as $change) {
                if (in_array($change['field'] ?? null, $fields, true) && is_array($change['value'] ?? null)) {
                    $updates[] = ['field' => $change['field'], 'value' => $change['value']];
                }
            }
        }

        return $updates;
    }

    /**
     * @param  array<string, mixed>  $value
     */
    protected function persistTemplateUpdate(ChannelAccount $account, string $field, array $value): void
    {
        $submission = MessageTemplateSubmission::query()
            ->where('workspace_id', $account->workspace_id)
            ->where('provider_account_id', (string) $account->provider_account_id)
            ->where(function ($query) use ($value): void {
                $query->where('whatsapp_template_id', (string) ($value['message_template_id'] ?? ''))
                    ->orWhereHas('template', fn ($template) => $template
                        ->where('name', (string) ($value['message_template_name'] ?? ''))
                        ->where('language', (string) ($value['message_template_language'] ?? '')));
            })
            ->with('template')
            ->first();

        if (! $submission || ! $submission->template) {
            return;
        }

        $template = $submission->template;
        $meta = array_merge((array) $submission->meta_response, ['last_webhook' => $value]);

        if ($field === 'message_template_status_update') {
            $reason = strtoupper((string) ($value['reason'] ?? 'NONE'));
            $submission->update([
                'status' => $this->templateStatus($value['event'] ?? null),
                'whatsapp_template_id' => $submission->whatsapp_template_id ?: (string) ($value['message_template_id'] ?? ''),
                'meta_response' => $meta,
                'synced_at' => now(),
            ]);
            $template->forceFill(['rejection_reason' => $reason !== 'NONE' && $reason !== '' ? $reason : null])->save();
            $this->refreshTemplateSummaryStatus($template);

            return;
        }

        if ($field === 'template_category_update' && filled($value['new_category'] ?? null)) {
            $template->forceFill(['category' => strtolower((string) $value['new_category'])])->save();
        }

        $submission->update(['meta_response' => $meta]);
    }

    protected function eventType(array $payload): string
    {
        if ($this->messages($payload) !== []) {
            return 'message.received';
        }

        if ($this->statuses($payload) !== []) {
            return 'message.status';
        }

        if ($this->historyThreads($payload) !== []) {
            return 'history.synced';
        }

        if ($this->messageEchoes($payload) !== []) {
            return 'message.echo';
        }

        if ($this->templateUpdates($payload) !== []) {
            return 'template.update';
        }

        return data_get($payload, 'entry.0.changes.0.field', 'unknown');
    }

    protected function eventId(array $payload): string
    {
        return data_get($payload, 'entry.0.id', 'event').'-'.data_get($payload, 'entry.0.changes.0.value.metadata.phone_number_id', 'unknown').'-'.sha1(json_encode($payload));
    }

    protected function persistInboundMessage(ChannelAccount $account, array $message): void
    {
        $providerContactId = (string) ($message['from'] ?? '');

        if ($providerContactId === '') {
            return;
        }

        $phone = $this->normalizeInboundPhone($providerContactId);
        $profileName = Contact::cleanProfileName((string) data_get($message, 'profile.name')) ?: $phone;

        $contact = Contact::query()->firstOrCreate(
            ['workspace_id' => $account->workspace_id, 'phone' => $phone],
            [
                'name' => $profileName,
                'opt_in_status' => ContactOptInStatus::Subscribed->value,
                'opt_in_at' => now(),
                'last_interaction_at' => now(),
            ]
        );

        $contact->improveName($profileName);
        $contact->forceFill([
            'opt_in_status' => ContactOptInStatus::Subscribed->value,
            'opt_in_at' => $contact->opt_in_at ?: now(),
            'last_interaction_at' => now(),
        ])->save();

        ContactProviderIdentity::query()->updateOrCreate(
            [
                'workspace_id' => $account->workspace_id,
                'provider' => $this->provider(),
                'provider_contact_id' => $providerContactId,
            ],
            [
                'contact_id' => $contact->id,
                'channel_account_id' => $account->id,
                'address' => $phone,
                'identity_type' => 'phone',
                'metadata' => ['profile_name' => $profileName],
                'last_interaction_at' => now(),
            ]
        );

        $conversation = Conversation::query()->firstOrCreate(
            ['workspace_id' => $account->workspace_id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id],
            [
                'provider' => $this->provider(),
                'provider_conversation_id' => $providerContactId,
                'status' => ConversationStatus::Open->value,
                'labels' => [],
            ]
        );

        $normalizedPayload = $this->inboundMessagePayload($account, $message);

        if (app(InboundMessageEventApplier::class)->apply($account, $normalizedPayload)) {
            return;
        }

        if (($normalizedPayload['type'] ?? null) === 'edit') {
            $normalizedPayload['type'] = 'text';
        }

        $body = $this->inboundMessageBody($message);

        $stored = Message::query()->updateOrCreate(
            ['provider_message_id' => $message['id'] ?? Str::uuid()->toString()],
            [
                'workspace_id' => $account->workspace_id,
                'conversation_id' => $conversation->id,
                'contact_id' => $contact->id,
                'channel_account_id' => $account->id,
                'provider' => $this->provider(),
                'direction' => 'inbound',
                'type' => data_get($normalizedPayload, 'type', $message['type'] ?? 'text'),
                'body' => $body,
                'payload' => $normalizedPayload,
                'status' => MessageStatus::Received->value,
                'whatsapp_message_id' => $message['id'] ?? null,
            ]
        );

        $conversation->update([
            'status' => ConversationStatus::Open->value,
            'last_message_at' => now(),
            'session_expires_at' => now()->addHours(24),
        ]);

        // A "STOP" or "START" reply changes which offers and follow-ups the customer gets.
        if ($stored->wasRecentlyCreated) {
            app(ContactConsentService::class)->applyReply($contact, 'whatsapp', $body);
        }

        if (($message['type'] ?? null) === 'order') {
            app(OrderIntakeService::class)->intake($account, $contact, $conversation, $message);
        }
    }

    /**
     * Replays one backfilled history thread. Meta delivers threads in batches after a
     * coexistence onboarding, so every message is upserted by its provider id to stay idempotent.
     */
    protected function persistHistoryThread(ChannelAccount $account, array $thread): void
    {
        foreach (data_get($thread, 'messages', []) as $message) {
            if (! is_array($message)) {
                continue;
            }

            $this->persistHistoryMessage($account, $message, (string) data_get($thread, 'metadata.phone_number', ''));
        }
    }

    protected function persistHistoryMessage(ChannelAccount $account, array $message, string $threadPhone): void
    {
        $isOutbound = ($message['from'] ?? null) === $account->provider_display_id
            || data_get($message, 'history_context.from_me') === true;

        $counterpartId = $isOutbound
            ? (string) ($message['to'] ?? $threadPhone)
            : (string) ($message['from'] ?? $threadPhone);

        if ($counterpartId === '') {
            return;
        }

        $context = $this->resolveContactContext($account, $counterpartId, (string) data_get($message, 'profile.name', ''));
        $timestamp = $this->messageTimestamp($message);
        $normalized = $this->inboundMessagePayload($account, $message);

        Message::query()->updateOrCreate(
            ['provider_message_id' => $message['id'] ?? Str::uuid()->toString()],
            [
                'workspace_id' => $account->workspace_id,
                'conversation_id' => $context['conversation']->id,
                'contact_id' => $context['contact']->id,
                'channel_account_id' => $account->id,
                'provider' => $this->provider(),
                'direction' => $isOutbound ? 'outbound' : 'inbound',
                'type' => $normalized['type'] ?? 'text',
                'body' => $this->inboundMessageBody($message),
                'payload' => $normalized,
                'status' => $isOutbound ? MessageStatus::Sent->value : MessageStatus::Received->value,
                'whatsapp_message_id' => $message['id'] ?? null,
            ]
        );

        $this->backdateMessage($message['id'] ?? null, $timestamp);

        $context['conversation']->forceFill([
            'last_message_at' => max($timestamp, $context['conversation']->last_message_at ?? $timestamp),
        ])->save();
    }

    /**
     * Mirrors a message the business sent from the WhatsApp Business app so the platform
     * inbox stays in sync with the phone during coexistence.
     */
    protected function persistMessageEcho(ChannelAccount $account, array $echo): void
    {
        $recipient = (string) ($echo['to'] ?? '');

        if ($recipient === '') {
            return;
        }

        $context = $this->resolveContactContext($account, $recipient, '');
        $timestamp = $this->messageTimestamp($echo);
        $normalizedEcho = $this->inboundMessagePayload($account, $echo);

        Message::query()->updateOrCreate(
            ['provider_message_id' => $echo['id'] ?? Str::uuid()->toString()],
            [
                'workspace_id' => $account->workspace_id,
                'conversation_id' => $context['conversation']->id,
                'contact_id' => $context['contact']->id,
                'channel_account_id' => $account->id,
                'provider' => $this->provider(),
                'direction' => 'outbound',
                'type' => $normalizedEcho['type'] ?? 'text',
                'body' => $this->inboundMessageBody($echo),
                'payload' => $normalizedEcho,
                'status' => MessageStatus::Sent->value,
                'whatsapp_message_id' => $echo['id'] ?? null,
            ]
        );

        $this->backdateMessage($echo['id'] ?? null, $timestamp);

        $context['conversation']->forceFill(['last_message_at' => $timestamp])->save();
    }

    protected function persistSyncedContact(ChannelAccount $account, array $contact): void
    {
        $providerContactId = (string) ($contact['wa_id'] ?? '');

        if ($providerContactId === '') {
            return;
        }

        $this->resolveContactContext($account, $providerContactId, (string) data_get($contact, 'profile.name', ''));
    }

    /**
     * Resolves (creating when absent) the contact, provider identity and conversation a
     * coexistence message belongs to.
     *
     * @return array{contact: Contact, conversation: Conversation}
     */
    protected function resolveContactContext(ChannelAccount $account, string $providerContactId, string $profileName): array
    {
        $phone = $this->normalizeInboundPhone($providerContactId);
        $name = $profileName !== '' ? $profileName : $phone;

        $contact = Contact::query()->firstOrCreate(
            ['workspace_id' => $account->workspace_id, 'phone' => $phone],
            [
                'name' => $name,
                'opt_in_status' => ContactOptInStatus::Subscribed->value,
                'opt_in_at' => now(),
                'last_interaction_at' => now(),
            ]
        );

        ContactProviderIdentity::query()->updateOrCreate(
            [
                'workspace_id' => $account->workspace_id,
                'provider' => $this->provider(),
                'provider_contact_id' => $providerContactId,
            ],
            [
                'contact_id' => $contact->id,
                'channel_account_id' => $account->id,
                'address' => $phone,
                'identity_type' => 'phone',
                'metadata' => ['profile_name' => $name],
            ]
        );

        $conversation = Conversation::query()->firstOrCreate(
            ['workspace_id' => $account->workspace_id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id],
            [
                'provider' => $this->provider(),
                'provider_conversation_id' => $providerContactId,
                'status' => ConversationStatus::Open->value,
                'labels' => [],
            ]
        );

        return ['contact' => $contact, 'conversation' => $conversation];
    }

    /**
     * Restores a replayed message's original send time, which Eloquent's automatic
     * timestamps would otherwise overwrite with the moment of ingestion.
     */
    protected function backdateMessage(?string $providerMessageId, CarbonImmutable $timestamp): void
    {
        if ($providerMessageId === null) {
            return;
        }

        Message::query()
            ->where('provider_message_id', $providerMessageId)
            ->update(['created_at' => $timestamp, 'updated_at' => $timestamp]);
    }

    protected function messageTimestamp(array $message): CarbonImmutable
    {
        $timestamp = $message['timestamp'] ?? null;

        return is_numeric($timestamp) ? CarbonImmutable::createFromTimestamp((int) $timestamp) : CarbonImmutable::now();
    }

    protected function normalizeInboundPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?: $phone;

        return str_starts_with($digits, '+') ? $digits : '+'.$digits;
    }

    protected function persistStatus(ChannelAccount $account, array $status): void
    {
        app(WhatsAppCustomerAuthService::class)->recordWelcomeDelivery($account, $status);
        app(WhatsAppCustomerAuthService::class)->recordChallengeDelivery($account, $status);
        app(OrderWhatsAppTemplateFallbackService::class)->handleStatus($account, $status);
        $messages = Message::query()
            ->where('workspace_id', $account->workspace_id)
            ->where(function ($query) use ($status): void {
                $query->where('provider_message_id', $status['id'] ?? null)
                    ->orWhere('whatsapp_message_id', $status['id'] ?? null);
            });
        $error = $this->statusError($status);

        if ($error === null) {
            $messages->update(['status' => $this->messageStatus($status['status'] ?? null)]);
        } else {
            $messages->get()->each(function (Message $message) use ($status, $error): void {
                $message->forceFill([
                    'status' => $this->messageStatus($status['status'] ?? null),
                    'payload' => array_merge((array) $message->payload, ['delivery_error' => $error]),
                ])->save();
            });
        }

        $this->trackPaymentIssue($account, $status, $error);
    }

    /**
     * The first error Meta attached to a failed status, translated for the inbox.
     *
     * @param  array<string, mixed>  $status
     * @return array{code: string|null, title: string, message: string, action: string|null, link: string|null}|null
     */
    protected function statusError(array $status): ?array
    {
        $error = data_get($status, 'errors.0');

        if (($status['status'] ?? null) !== 'failed' || ! is_array($error)) {
            return null;
        }

        $translated = app(MetaErrorTranslator::class)->translate($error);

        return [
            'code' => $translated['meta_code'],
            'title' => $translated['title'],
            'message' => $translated['message'],
            'action' => $translated['action'],
            'meta_detail' => $translated['meta_detail'],
            'link' => data_get($error, 'href') ?: $translated['link'],
        ];
    }

    /**
     * Meta only reports an unpaid WhatsApp bill (131042) on failed message statuses, so the channel
     * remembers it for the readiness check until a charged message goes through again.
     *
     * @param  array<string, mixed>  $status
     * @param  array{code: string|null, link: string|null}|null  $error
     */
    protected function trackPaymentIssue(ChannelAccount $account, array $status, ?array $error): void
    {
        $settings = (array) $account->settings;
        $flagged = is_array($settings['payment_issue'] ?? null);
        $category = (string) data_get($status, 'pricing.category', '');
        $charged = in_array($status['status'] ?? null, ['sent', 'delivered', 'read'], true)
            && $category !== '' && ! in_array($category, ['service', 'referral_conversion'], true);

        if (($error['code'] ?? null) === '131042') {
            $settings['payment_issue'] = [
                'at' => now()->toIso8601String(),
                'details' => Str::limit((string) data_get($status, 'errors.0.error_data.details', ''), 500),
                'link' => $error['link'] ?? null,
            ];
        } elseif ($flagged && $charged) {
            unset($settings['payment_issue']);
        } else {
            return;
        }

        $account->forceFill(['settings' => $settings])->saveQuietly();

        if ($flagged && isset($settings['payment_issue'])) {
            return;
        }

        $accountId = $account->id;

        dispatch(function () use ($accountId): void {
            $channel = ChannelAccount::query()->find($accountId);

            if ($channel) {
                app(ChannelReadinessService::class)->check($channel);
            }
        })->afterResponse();
    }

    protected function templateStatus(?string $status): string
    {
        $value = Str::lower((string) $status);
        $value = match ($value) {
            'pending_review' => 'pending',
            'approved' => 'approved',
            'rejected' => 'rejected',
            'paused' => 'paused',
            'disabled' => 'disabled',
            'in_appeal' => 'in_appeal',
            'pending_deletion' => 'pending_deletion',
            default => $value,
        };

        return MessageTemplateStatus::tryFrom($value)?->value ?? MessageTemplateStatus::Submitted->value;
    }

    protected function templateKind(array $components): string
    {
        $buttons = collect(data_get(collect($components)->firstWhere('type', 'BUTTONS'), 'buttons', []));

        if ($buttons->contains(fn (array $button): bool => ($button['type'] ?? null) === 'MPM')) {
            return 'multi_product';
        }

        if ($buttons->contains(fn (array $button): bool => ($button['type'] ?? null) === 'CATALOG')) {
            return 'catalog';
        }

        return 'standard';
    }

    protected function refreshTemplateSummaryStatus(MessageTemplate $template): void
    {
        $statuses = $template->submissions()
            ->pluck('status')
            ->map(fn ($status) => $status instanceof MessageTemplateStatus ? $status->value : (string) $status)
            ->all();

        $summary = match (true) {
            in_array(MessageTemplateStatus::Approved->value, $statuses, true) => MessageTemplateStatus::Approved,
            count(array_intersect($statuses, [
                MessageTemplateStatus::Submitted->value,
                MessageTemplateStatus::Pending->value,
                MessageTemplateStatus::InAppeal->value,
            ])) > 0 => MessageTemplateStatus::Pending,
            count(array_intersect($statuses, [
                MessageTemplateStatus::Rejected->value,
                MessageTemplateStatus::Disabled->value,
                MessageTemplateStatus::Paused->value,
                MessageTemplateStatus::PendingDeletion->value,
            ])) > 0 => MessageTemplateStatus::Rejected,
            in_array(MessageTemplateStatus::Failed->value, $statuses, true) => MessageTemplateStatus::Failed,
            default => MessageTemplateStatus::Draft,
        };

        $template->forceFill(['status' => $summary->value])->save();
    }

    protected function messageStatus(?string $status): string
    {
        $value = Str::lower((string) $status);

        return MessageStatus::tryFrom($value)?->value ?? MessageStatus::Sent->value;
    }

    public function testConnection(ChannelAccount $account): array
    {
        $businessAccountId = (string) $account->provider_account_id;
        $token = (string) $account->credential('access_token');

        if (blank($businessAccountId)) {
            return [
                'ok' => false,
                'provider' => $this->provider(),
                'error' => 'WhatsApp Business Account ID is missing. Edit the channel and add the WABA ID.',
            ];
        }

        if (blank($token)) {
            return [
                'ok' => false,
                'provider' => $this->provider(),
                'error' => 'WhatsApp access token is missing. Edit the channel and add a valid permanent access token.',
            ];
        }

        $response = $this->client->phoneNumbers(
            $businessAccountId,
            $token
        );

        return [
            'ok' => $response->successful(),
            'provider' => $this->provider(),
            'error' => $response->successful() ? null : ($response->json('error.message') ?: 'WhatsApp connection test failed. Check the WABA ID and access token.'),
            'error_code' => $response->json('error.code'),
            'response' => $response->json(),
        ];
    }

    public function processWebhook(ChannelAccount $account, array $payload): array
    {
        $events = [];

        foreach ($this->templateUpdates($payload, $account) as $update) {
            $this->persistTemplateUpdate($account, $update['field'], $update['value']);
        }

        $this->recheckOnAccountChange($account, $payload);

        foreach ($this->messages($payload) as $message) {
            $normalizedPayload = $this->inboundMessagePayload($account, $message);

            $events[] = [
                'type' => 'message',
                'provider_message_id' => $message['id'] ?? null,
                'provider_contact_id' => $message['from'] ?? null,
                'name' => data_get($message, 'profile.name'),
                'body' => $this->inboundMessageBody($message),
                'payload' => $normalizedPayload,
            ];
        }

        foreach ($this->statuses($payload) as $status) {
            $this->persistStatus($account, $status);
            $events[] = [
                'type' => 'status',
                'provider_message_id' => $status['id'] ?? null,
                'status' => $this->messageStatus($status['status'] ?? null),
                'payload' => $status,
            ];
        }

        return ['ok' => true, 'events' => $events];
    }

    public function getCapabilities(): array
    {
        return ['Campaigns', 'Inbox', 'Templates', 'Automation', 'Webhooks', 'Catalog', 'Product Messages', 'Commerce Orders'];
    }

    public function validateCampaign(ChannelAccount $account, Campaign $campaign): void
    {
        if (blank($account->provider_account_id)) {
            throw ValidationException::withMessages([
                'channel_account_id' => 'The selected WhatsApp number is missing its WABA connection.',
            ]);
        }

        if ($campaign->message_type === 'automation') {
            return;
        }

        if ($campaign->message_type === 'custom') {
            if (blank($campaign->message_body)) {
                throw ValidationException::withMessages([
                    'message_body' => 'WhatsApp custom campaigns require a message body.',
                ]);
            }

            return;
        }

        if (blank($campaign->message_template_id)) {
            throw ValidationException::withMessages([
                'message_template_id' => 'WhatsApp campaigns require an approved template.',
            ]);
        }

        $template = MessageTemplate::query()
            ->where('workspace_id', $campaign->workspace_id)
            ->where('provider', $this->provider())
            ->whereKey($campaign->message_template_id)
            ->whereHas('submissions', function ($query) use ($account): void {
                $query->where('provider_account_id', $account->provider_account_id)
                    ->where('status', MessageTemplateStatus::Approved->value);
            })
            ->first();

        if (! $template) {
            throw ValidationException::withMessages([
                'message_template_id' => 'This template is not approved for the selected WhatsApp Business Account.',
            ]);
        }
    }

    protected function inboundMessagePayload(ChannelAccount $account, array $message): array
    {
        $payload = $message;
        $attachment = app(InboundMessageAttachmentService::class)->forWhatsApp($account, $message);

        if ($attachment) {
            $payload['attachment'] = $attachment;
            $payload['type'] = $attachment['type'];
        } elseif (blank($payload['type'] ?? null)) {
            $payload['type'] = 'text';
        }

        return $payload;
    }

    protected function inboundMessageBody(array $message): ?string
    {
        $body = data_get($message, 'text.body')
            ?: data_get($message, 'image.caption')
            ?: data_get($message, 'document.caption')
            ?: data_get($message, 'video.caption')
            ?: data_get($message, 'button.text')
            ?: data_get($message, 'interactive.button_reply.title')
            ?: data_get($message, 'interactive.list_reply.title')
            ?: data_get($message, 'edit.message.text.body')
            ?: data_get($message, 'system.body')
            ?: $this->nonTextMessageLabel($message)
            ?: $this->unsupportedMessageLabel($message);

        return filled($body) ? (string) $body : null;
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function nonTextMessageLabel(array $message): ?string
    {
        return match ($message['type'] ?? null) {
            'location' => trim('Location: '.(string) (data_get($message, 'location.name') ?: data_get($message, 'location.address') ?: data_get($message, 'location.latitude').','.data_get($message, 'location.longitude'))),
            'contacts' => 'Contact: '.(string) (data_get($message, 'contacts.0.name.formatted_name') ?: 'shared'),
            'reaction' => filled(data_get($message, 'reaction.emoji')) ? 'Reacted '.data_get($message, 'reaction.emoji') : null,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function unsupportedMessageLabel(array $message): ?string
    {
        return ($message['type'] ?? null) === 'unsupported'
            ? 'Unsupported message type. Ask the customer to resend it as text, an image or a voice note.'
            : null;
    }
}
