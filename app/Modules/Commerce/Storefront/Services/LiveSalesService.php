<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Models\User;
use App\Modules\Chatbots\Models\ChatbotWidgetSession;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Jobs\SendLiveSalesAlert;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\CartItem;
use App\Modules\Commerce\Storefront\Models\LiveSalesChat;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\LiveSalesVisitorState;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Inbox\Models\Conversation;
use App\Modules\Inbox\Models\Message;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Live sales: what each online visitor is doing right now, and the agent ↔ visitor chat.
 */
class LiveSalesService
{
    /** A visitor who is quiet this long starts a new session when they come back. */
    public const SESSION_GAP_MINUTES = 30;

    /** Typing indicators expire after this many seconds without a new keystroke ping. */
    public const TYPING_SECONDS = 6;

    /** Files one shopper can send in an hour. */
    public const FILES_PER_HOUR = 30;

    /** Messages a guest can send before the store has replied. */
    public const GUEST_FIRST_MESSAGES = 5;

    public function __construct(protected CartService $carts, protected LiveSalesAttachmentService $attachments) {}

    /** Records where the visitor is and what their cart looks like, from a page view or heartbeat. */
    public function touch(StorefrontVisitor $visitor, Request $request, ?string $path): LiveSalesVisitorState
    {
        $state = LiveSalesVisitorState::query()->firstOrNew(['visitor_id' => $visitor->id]);
        $now = now();
        $previousStatus = $state->checkout_status;
        $newSession = false;
        if (! $state->exists || $state->updated_at === null || $state->updated_at->lt($now->copy()->subMinutes(self::SESSION_GAP_MINUTES))) {
            $state->session_started_at = $now;
            $state->checkout_status = 'browsing';
            $state->abandoned_alerted_at = null;
            $state->stuck_alerted_at = null;
            $state->checkout_started_at = null;
            $newSession = true;
        }
        $state->workspace_id = $visitor->workspace_id;
        if ($path !== null && $path !== '') {
            $state->current_path = Str::limit($path, 495, '');
        }

        $cart = $this->cartFromToken($visitor->workspace_id, (string) $request->header('X-Cart-Token'));
        if ($cart && $cart->id !== $state->cart_id) {
            $state->cart_id = $cart->id;
            $state->order_id = null;
        }
        $state->checkout_status = $this->checkoutStatus($state, $state->cart_id ? Cart::query()->find($state->cart_id) : null);
        $state->checkout_started_at = $state->checkout_status === 'checkout' ? ($state->checkout_started_at ?? $now) : null;
        $state->updated_at = $now;
        $state->save();
        app(LiveSalesAlertService::class)->track($visitor, $state, $newSession, $previousStatus);
        if ($state->cart_id && $state->checkout_status !== 'browsing') {
            $products = CartItem::query()->where('cart_id', $state->cart_id)->distinct()->pluck('product_id');
            app(ProductFunnelService::class)->record($visitor, ProductFunnelService::CART, $products);
            if ($state->checkout_status !== 'cart') {
                app(ProductFunnelService::class)->record($visitor, ProductFunnelService::CHECKOUT, $products);
            }
        }
        app(LiveSalesAssistService::class)->sync($visitor, $state);

        return $state;
    }

    /**
     * Item counts per cart, for the live list.
     *
     * @param  Collection<int, int>  $cartIds
     * @return Collection<int, int>
     */
    public function cartPieces(Collection $cartIds): Collection
    {
        if ($cartIds->isEmpty()) {
            return collect();
        }

        return CartItem::query()->whereIn('cart_id', $cartIds)->selectRaw('cart_id, SUM(quantity) as pieces')->groupBy('cart_id')->pluck('pieces', 'cart_id')->map(fn ($n): int => (int) $n);
    }

    /**
     * The visitor's open cart with prices, or null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public function cartSnapshot(StorefrontVisitor $visitor): ?array
    {
        $state = LiveSalesVisitorState::query()->where('visitor_id', $visitor->id)->first();
        $cart = $state?->cart_id ? Cart::query()->where('workspace_id', $visitor->workspace_id)->find($state->cart_id) : null;
        if (! $cart) {
            return null;
        }
        try {
            $summary = app(CountryPricingService::class)->during($visitor->country_code, fn (): array => $this->carts->summary($cart));
        } catch (Throwable) {
            return null;
        }

        return [
            'completed' => $cart->completed_at !== null,
            'currency' => $summary['currency'],
            'subtotal' => $summary['subtotal'],
            'discount' => $summary['discount'],
            'total' => $summary['total'],
            'coupon_code' => $summary['coupon_code'],
            // Whole pack selections, so "Use current cart" can put them in an offer.
            'packs' => collect($summary['groups'])->where('type', 'standard_wholesale')->map(fn (array $group): array => [
                'product_id' => (int) $group['selection']['product_id'],
                'name' => $group['name'],
                'image' => $group['items'][0]['product_image'] ?? null,
                'colors' => collect($group['selection']['colors'])->map(function (array $color) use ($group): array {
                    $items = collect($group['items'])->where('color_id', (int) $color['color_id']);

                    return [
                        'color_id' => (int) $color['color_id'],
                        'name' => $items->first()['color_name'] ?? '',
                        'box_count' => (int) $color['box_count'],
                        'pieces' => intdiv((int) $items->sum('quantity'), max(1, (int) $color['box_count'])),
                    ];
                })->values()->all(),
            ])->values()->all(),
            'items' => collect($summary['items'])->map(fn (array $item): array => [
                'name' => $item['name'],
                'image' => $item['image'] ?? $item['product_image'] ?? null,
                'color' => $item['color_name'] ?? null,
                'size' => $item['size'] ?? null,
                'variant_id' => $item['variant_id'],
                'mode' => $item['mode'] ?? null,
                'quantity' => $item['quantity'],
                'price' => $item['price'],
                'line_total' => $item['line_total'],
            ])->values()->all(),
        ];
    }

    /**
     * Every browser and device this customer has used; a guest is only their own browser.
     *
     * @return Collection<int, int>
     */
    public function visitorIds(StorefrontVisitor $visitor): Collection
    {
        if (! $visitor->customer_id) {
            return collect([$visitor->id]);
        }

        return StorefrontVisitor::query()->where('workspace_id', $visitor->workspace_id)->where('customer_id', $visitor->customer_id)->pluck('id');
    }

    public function chatFor(StorefrontVisitor $visitor): ?LiveSalesChat
    {
        return LiveSalesChat::query()->where('visitor_id', $visitor->id)->first();
    }

    public function agentSend(StorefrontVisitor $visitor, User $agent, string $body, ?UploadedFile $file = null, bool $voice = false, ?int $seconds = null): LiveSalesMessage
    {
        $chat = $this->agentChat($visitor, $agent);
        [$kind, $meta] = $file ? $this->attachments->store($visitor->workspace_id, $file, $voice, $seconds) : ['text', null];
        $this->takeOverBot($visitor, $agent);

        return $this->post($chat, $visitor, LiveSalesMessage::AGENT, $body, $agent->id, $kind, $meta);
    }

    /**
     * Sends one card for each product.
     *
     * @param  Collection<int, array<string, mixed>>  $cards
     */
    public function agentSendProducts(StorefrontVisitor $visitor, User $agent, Collection $cards): void
    {
        $chat = $this->agentChat($visitor, $agent);
        $this->takeOverBot($visitor, $agent);
        foreach ($cards as $card) {
            $this->post($chat, $visitor, LiveSalesMessage::AGENT, (string) $card['title'], $agent->id, 'product', $card);
        }
    }

    /**
     * Keeps an email in the team's chat history. The customer's browser is not told about it.
     *
     * @param  array<string, mixed>  $meta
     */
    public function logEmail(StorefrontVisitor $visitor, User $agent, string $body, array $meta): LiveSalesMessage
    {
        return $this->agentChat($visitor, $agent)->messages()->create([
            'sender' => LiveSalesMessage::AGENT,
            'user_id' => $agent->id,
            'kind' => LiveSalesMessage::EMAIL,
            'meta' => $meta,
            'body' => $body,
        ]);
    }

    public function customerSend(StorefrontVisitor $visitor, string $body, ?UploadedFile $file = null, bool $voice = false, ?int $seconds = null): LiveSalesMessage
    {
        $sentBy = fn (string $sender) => LiveSalesMessage::query()->whereIn('chat_id', $this->chats($visitor)->select('id'))->where('sender', $sender);
        $answered = $sentBy(LiveSalesMessage::AGENT)->exists();
        abort_if(! $answered && ! $visitor->customer_id && $sentBy(LiveSalesMessage::CUSTOMER)->count() >= self::GUEST_FIRST_MESSAGES, 422, __('We have your messages. You can write more once our team has replied.'));
        if ($file) {
            // Shoppers are not signed in to upload, so files are only taken in a chat the store has
            // answered, and only so many an hour.
            abort_unless($answered, 422, __('Files can be sent once our team has replied.'));
            $allowed = RateLimiter::attempt('live-chat-files:'.$visitor->id, self::FILES_PER_HOUR, fn (): bool => true, 3600);
            abort_unless($allowed, 429, __('You have sent a lot of files. Try again in an hour.'));
        }
        $chat = LiveSalesChat::query()->firstOrCreate(['visitor_id' => $visitor->id], ['workspace_id' => $visitor->workspace_id]);
        $chat->forceFill(['status' => 'open', 'customer_typing_at' => null, 'last_message_at' => now()])->save();
        [$kind, $meta] = $file ? $this->attachments->store($visitor->workspace_id, $file, $voice, $seconds) : ['text', null];

        $message = $this->post($chat, $visitor, LiveSalesMessage::CUSTOMER, $body, null, $kind, $meta);
        // An agent who has this chat open reads the message within these seconds and needs no alert.
        SendLiveSalesAlert::dispatch('message', $visitor->id, $message->id)->delay(now()->addSeconds(5));

        return $message;
    }

    /** A file in this shopper's chat, or 404. The same devices count as in their thread. */
    public function customerFile(StorefrontVisitor $visitor, int $messageId, ?int $customerId): LiveSalesMessage
    {
        return LiveSalesMessage::query()->whereIn('chat_id', $this->chats($visitor, $customerId !== null && $customerId === $visitor->customer_id)->select('id'))
            ->where('kind', '!=', LiveSalesMessage::EMAIL)->findOrFail($messageId);
    }

    private function agentChat(StorefrontVisitor $visitor, User $agent): LiveSalesChat
    {
        $chat = LiveSalesChat::query()->firstOrCreate(['visitor_id' => $visitor->id], ['workspace_id' => $visitor->workspace_id]);
        $chat->forceFill(['agent_user_id' => $agent->id, 'status' => 'open', 'agent_typing_at' => null, 'last_message_at' => now()])->save();

        return $chat;
    }

    /**
     * @return Builder<LiveSalesChat>
     */
    private function chats(StorefrontVisitor $visitor, bool $wholeCustomer = false): Builder
    {
        return LiveSalesChat::query()->whereIn('visitor_id', $wholeCustomer ? $this->visitorIds($visitor) : [$visitor->id]);
    }

    /**
     * Messages for one side. Reading marks the other side's messages delivered and, when
     * $seen is true, seen. An agent sees one conversation per customer, across all their devices;
     * a shopper sees their other devices only while signed in as that customer ($customerId).
     *
     * @return array<string, mixed>
     */
    public function thread(StorefrontVisitor $visitor, string $viewer, bool $seen, ?int $customerId = null): array
    {
        $wholeCustomer = $viewer === LiveSalesMessage::AGENT || ($customerId !== null && $customerId === $visitor->customer_id);
        $chats = $this->chats($visitor, $wholeCustomer)->get();
        if ($chats->isEmpty()) {
            return ['messages' => [], 'typing' => false, 'unread' => 0];
        }
        $other = $viewer === LiveSalesMessage::AGENT ? LiveSalesMessage::CUSTOMER : LiveSalesMessage::AGENT;
        $now = now();
        $thread = fn () => LiveSalesMessage::query()->whereIn('chat_id', $chats->modelKeys())
            ->when($viewer === LiveSalesMessage::CUSTOMER, fn ($q) => $q->where('kind', '!=', LiveSalesMessage::EMAIL));
        $marked = $thread()->where('sender', $other)->whereNull('delivered_at')->update(['delivered_at' => $now]);
        $seenCount = $seen ? $thread()->where('sender', $other)->whereNull('seen_at')->update(['seen_at' => $now]) : 0;
        if ($marked || $seenCount) {
            LiveSalesChatEvent::send($visitor->visitor_key, 'receipts', ['by' => $viewer]);
        }

        $typingAt = $chats->max($other === LiveSalesMessage::AGENT ? 'agent_typing_at' : 'customer_typing_at');
        $messages = $thread()->with('proposal.order')->latest('id')->limit(100)->get()->reverse()->values();
        $forAgent = $viewer === LiveSalesMessage::AGENT;

        return [
            'messages' => $messages->map(fn (LiveSalesMessage $m): array => $this->present($m, $forAgent))->all(),
            'typing' => $typingAt !== null && $typingAt->gt($now->copy()->subSeconds(self::TYPING_SECONDS)),
            'unread' => $messages->where('sender', $other)->whereNull('seen_at')->count(),
        ];
    }

    public function typing(StorefrontVisitor $visitor, string $who): void
    {
        $chat = $this->chatFor($visitor);
        if (! $chat) {
            return;
        }
        $chat->forceFill([$who === LiveSalesMessage::AGENT ? 'agent_typing_at' : 'customer_typing_at' => now()])->save();
        LiveSalesChatEvent::send($visitor->visitor_key, 'typing', ['by' => $who]);
    }

    /**
     * Unread customer messages per visitor, for the agent's live list.
     *
     * @param  Collection<int, int>  $visitorIds
     * @return Collection<int, int>
     */
    public function unreadForAgents(Collection $visitorIds): Collection
    {
        if ($visitorIds->isEmpty()) {
            return collect();
        }

        return LiveSalesMessage::query()
            ->join('commerce_live_sales_chats as c', 'c.id', '=', 'commerce_live_sales_messages.chat_id')
            ->whereIn('c.visitor_id', $visitorIds)
            ->where('sender', LiveSalesMessage::CUSTOMER)
            ->whereNull('seen_at')
            ->selectRaw('c.visitor_id, COUNT(*) as unread')
            ->groupBy('c.visitor_id')
            ->pluck('unread', 'c.visitor_id')
            ->map(fn ($n): int => (int) $n);
    }

    /**
     * Card numbers, OTPs, PINs and CVVs never belong in chat: a card keeps only its last four
     * digits, and a short code written after one of those words is hidden completely. Phone
     * numbers, prices and quantities stay readable, because the hidden text is not kept anywhere.
     */
    public static function maskSensitive(string $body): string
    {
        $body = (string) preg_replace_callback(
            '/(?<!\d)(\+?)(\d{14,19}|\d{4}[ -]\d{4}[ -]\d{4}[ -]\d{4}|\d{4}[ -]\d{6}[ -]\d{4,5})(?!\d)/u',
            function (array $m): string {
                $digits = (string) preg_replace('/\D/u', '', $m[2]);
                $isPhone = $m[1] === '+' && mb_strlen($digits) <= 15;

                return $isPhone || ! self::looksLikeCard($digits) ? $m[0] : $m[1].str_repeat('•', mb_strlen($digits) - 4).mb_substr($digits, -4);
            },
            $body,
        );
        $code = '(\d(?:[ -]?\d){2,7}+)(?!\d)(?!\s*(?:pcs?|pieces?|sets?|packs?|box(?:es)?|taka|tk|bdt|usd|dollars?|টাকা|পিস|টি|টা)(?![\p{L}\p{M}])|\s*[৳$€£%])';

        return (string) preg_replace_callback(
            [
                '/(?<![\p{L}\p{M}\d])(otp|one[ -]?time (?:password|passcode|code|pin)|cvv2?|cvc2?|security code|verification code|passcode|ওটিপি|(?:ভেরিফিকেশন|সিকিউরিটি) কোড)(?:টা|টি)?(?![\p{L}\p{M}])([^\d\n৳$€£]{0,15})'.$code.'/iu',
                // "pin" is also a thing to sell, and "pin code 560001" a postal code.
                '/(?<![\p{L}\p{M}\d])(pin(?! ?code[^\d\n]{0,10}\d{6}(?!\d))|পিন)(?:টা|টি)?(?![\p{L}\p{M}])((?:[\s:=#.,-]|is|code|number|no|কোড|নম্বর|নাম্বার|হলো|হল|হচ্ছে){0,8})'.$code.'/iu',
            ],
            fn (array $m): string => mb_substr($m[0], 0, -mb_strlen($m[3])).str_repeat('•', mb_strlen((string) preg_replace('/\D/u', '', $m[3]))),
            $body,
        );
    }

    /** Card brands start with 2 to 6. Sixteen digits are too long for a phone; other lengths must pass the card checksum. */
    private static function looksLikeCard(string $digits): bool
    {
        $digits = strtr($digits, array_combine(mb_str_split('০১২৩৪৫৬৭৮৯٠١٢٣٤٥٦٧٨٩'), [...range(0, 9), ...range(0, 9)]));
        if (! preg_match('/^[2-6][0-9]+$/D', $digits)) {
            return false;
        }
        $sum = 0;
        foreach (array_reverse(str_split($digits)) as $i => $digit) {
            $value = (int) $digit * ($i % 2 + 1);
            $sum += $value > 9 ? $value - 9 : $value;
        }

        return strlen($digits) === 16 || $sum % 10 === 0;
    }

    /**
     * Sends a help card: a how-to-order guide or a payment method's tutorial.
     *
     * @param  array{title: string, url: string|null, video_url?: string|null}  $meta
     */
    public function agentSendHelp(StorefrontVisitor $visitor, User $agent, string $body, array $meta): LiveSalesMessage
    {
        $message = $this->agentChat($visitor, $agent)->messages()->create([
            'sender' => LiveSalesMessage::AGENT,
            'user_id' => $agent->id,
            'kind' => 'help',
            'meta' => $meta,
            'body' => self::maskSensitive(trim($body)),
        ]);
        LiveSalesChatEvent::send($visitor->visitor_key, 'message', ['message' => $this->present($message)]);

        return $message;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(LiveSalesMessage $m, bool $forAgent = false): array
    {
        return [
            'id' => $m->id,
            'sender' => $m->sender,
            'kind' => $m->kind ?? 'text',
            'body' => $m->body,
            'meta' => $m->meta ? Arr::except($m->meta, 'path') : null,
            'file_url' => $forAgent && isset($m->meta['path']) ? route('user.commerce.live-chat.file', $m->id) : null,
            'proposal' => $m->proposal_id && $m->proposal ? app(LiveSalesProposalService::class)->present($m->proposal, $forAgent) : null,
            'at' => $m->created_at?->toIso8601String(),
            'status' => $m->seen_at ? 'seen' : ($m->delivered_at ? 'delivered' : 'sent'),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    private function post(LiveSalesChat $chat, StorefrontVisitor $visitor, string $sender, string $body, ?int $userId, string $kind = 'text', ?array $meta = null): LiveSalesMessage
    {
        $message = $chat->messages()->create([
            'sender' => $sender,
            'user_id' => $userId,
            'kind' => $kind,
            'meta' => $meta,
            'body' => self::maskSensitive(trim($body)),
        ]);
        LiveSalesChatEvent::send($visitor->visitor_key, 'message', ['message' => $this->present($message)]);

        return $message;
    }

    /**
     * An agent writing to a visitor takes the chatbot conversation that visitor has on the store
     * (the widget shares the visitor id): AI replies stop and the chat is assigned to the agent,
     * so the bot never answers over a person.
     */
    public function takeOverBot(StorefrontVisitor $visitor, User $agent): void
    {
        rescue(fn () => $this->botSessions($visitor->workspace_id, collect([$visitor->visitor_key]))
            ->each(function (ChatbotWidgetSession $session) use ($agent): void {
                $conversation = $session->conversation;
                if (! $conversation) {
                    return;
                }
                if (! $conversation->isAiPaused()) {
                    $conversation->pauseAi(Conversation::AI_PAUSE_MANUAL, $agent->id);
                }
                if ($conversation->assigned_to === null) {
                    $conversation->forceFill(['assigned_to' => $agent->id])->save();
                }
            }), report: true);
    }

    /**
     * What each visitor's chatbot conversation needs: 'human' when the bot handed it off and no
     * one has it yet, 'agent' when a person has it, 'bot' while the AI is answering.
     *
     * @param  Collection<int, string>  $visitorKeys
     * @return Collection<string, string>
     */
    public function botStates(int $workspaceId, Collection $visitorKeys): Collection
    {
        if ($visitorKeys->isEmpty()) {
            return collect();
        }

        return rescue(fn () => $this->botSessions($workspaceId, $visitorKeys)
            ->filter(fn (ChatbotWidgetSession $s): bool => $s->conversation !== null)
            ->mapWithKeys(fn (ChatbotWidgetSession $s): array => [(string) $s->visitor_uid => match (true) {
                ! $s->conversation->isAiPaused() => 'bot',
                $s->conversation->assigned_to === null && $s->conversation->ai_pause_reason !== Conversation::AI_PAUSE_MANUAL => 'human',
                default => 'agent',
            }]), collect(), report: false);
    }

    /**
     * The visitor's recent chatbot conversation, for the agent to read before answering.
     *
     * @return array{state: string, messages: list<array{from: string, body: string, at: string|null}>}|null
     */
    public function botTranscript(StorefrontVisitor $visitor, int $limit = 30): ?array
    {
        return rescue(function () use ($visitor, $limit): ?array {
            $session = $this->botSessions($visitor->workspace_id, collect([$visitor->visitor_key]))->sortByDesc('last_seen_at')->first();
            if (! $session?->conversation_id) {
                return null;
            }
            $messages = Message::query()->where('workspace_id', $visitor->workspace_id)->where('conversation_id', $session->conversation_id)
                ->whereNotNull('body')->where('body', '!=', '')
                ->latest('id')->limit($limit)->get(['id', 'direction', 'body', 'created_at'])->reverse()->values();
            if ($messages->isEmpty()) {
                return null;
            }

            return [
                'state' => $this->botStates($visitor->workspace_id, collect([$visitor->visitor_key]))->first() ?? 'bot',
                'messages' => $messages->map(fn (Message $m): array => [
                    'from' => $m->direction === 'inbound' ? 'customer' : 'bot',
                    'body' => Str::limit(self::maskSensitive((string) $m->body), 1000),
                    'at' => $m->created_at?->local()->format('H:i'),
                ])->all(),
            ];
        }, null, report: false);
    }

    /**
     * @param  Collection<int, string>  $visitorKeys
     * @return Collection<int, ChatbotWidgetSession>
     */
    private function botSessions(int $workspaceId, Collection $visitorKeys): Collection
    {
        return ChatbotWidgetSession::query()->with('conversation')
            ->where('workspace_id', $workspaceId)
            ->whereIn('visitor_uid', $visitorKeys->filter()->values())
            ->whereNotNull('conversation_id')
            ->get();
    }

    private function cartFromToken(int $workspaceId, string $token): ?Cart
    {
        if ($token === '') {
            return null;
        }

        return Cart::query()->where('workspace_id', $workspaceId)->where('token_hash', hash('sha256', $token))->first();
    }

    private function checkoutStatus(LiveSalesVisitorState $state, ?Cart $cart): string
    {
        if ($cart?->completed_at) {
            $paymentState = $state->order_id ? Order::query()->whereKey($state->order_id)->value('payment_state') : null;

            return $paymentState !== null && ! in_array($paymentState, ['paid', 'submitted'], true) ? 'payment_pending' : 'completed';
        }
        $hasItems = $cart && CartItem::query()->where('cart_id', $cart->id)->exists();
        if (! $hasItems) {
            return 'browsing';
        }
        if (str_contains((string) $state->current_path, '/checkout') || $state->checkout_status === 'checkout') {
            return 'checkout';
        }

        return 'cart';
    }
}
