<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Models\User;
use App\Modules\Chatbots\Models\ChatbotWidgetSession;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\CartItem;
use App\Modules\Commerce\Storefront\Models\LiveSalesChat;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\LiveSalesVisitorState;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Inbox\Models\Conversation;
use App\Modules\Inbox\Models\Message;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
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

    public function __construct(protected CartService $carts) {}

    /** Records where the visitor is and what their cart looks like, from a page view or heartbeat. */
    public function touch(StorefrontVisitor $visitor, Request $request, ?string $path): LiveSalesVisitorState
    {
        $state = LiveSalesVisitorState::query()->firstOrNew(['visitor_id' => $visitor->id]);
        $now = now();
        if (! $state->exists || $state->updated_at === null || $state->updated_at->lt($now->copy()->subMinutes(self::SESSION_GAP_MINUTES))) {
            $state->session_started_at = $now;
            $state->checkout_status = 'browsing';
            $state->abandoned_alerted_at = null;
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
        $state->updated_at = $now;
        $state->save();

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

    public function chatFor(StorefrontVisitor $visitor): ?LiveSalesChat
    {
        return LiveSalesChat::query()->where('visitor_id', $visitor->id)->first();
    }

    public function agentSend(StorefrontVisitor $visitor, User $agent, string $body): LiveSalesMessage
    {
        $chat = LiveSalesChat::query()->firstOrCreate(['visitor_id' => $visitor->id], ['workspace_id' => $visitor->workspace_id]);
        $chat->forceFill(['agent_user_id' => $agent->id, 'status' => 'open', 'agent_typing_at' => null, 'last_message_at' => now()])->save();
        $this->takeOverBot($visitor, $agent);

        return $this->post($chat, $visitor, LiveSalesMessage::AGENT, $body, $agent->id);
    }

    public function customerSend(StorefrontVisitor $visitor, string $body): LiveSalesMessage
    {
        $chat = LiveSalesChat::query()->firstOrCreate(['visitor_id' => $visitor->id], ['workspace_id' => $visitor->workspace_id]);
        $chat->forceFill(['status' => 'open', 'customer_typing_at' => null, 'last_message_at' => now()])->save();

        return $this->post($chat, $visitor, LiveSalesMessage::CUSTOMER, $body, null);
    }

    /**
     * Messages for one side. Reading marks the other side's messages delivered and, when
     * $seen is true, seen.
     *
     * @return array<string, mixed>
     */
    public function thread(StorefrontVisitor $visitor, string $viewer, bool $seen): array
    {
        $chat = $this->chatFor($visitor);
        if (! $chat) {
            return ['messages' => [], 'typing' => false, 'unread' => 0];
        }
        $other = $viewer === LiveSalesMessage::AGENT ? LiveSalesMessage::CUSTOMER : LiveSalesMessage::AGENT;
        $now = now();
        $marked = $chat->messages()->where('sender', $other)->whereNull('delivered_at')->update(['delivered_at' => $now]);
        $seenCount = $seen ? $chat->messages()->where('sender', $other)->whereNull('seen_at')->update(['seen_at' => $now]) : 0;
        if ($marked || $seenCount) {
            LiveSalesChatEvent::send($visitor->visitor_key, 'receipts', ['by' => $viewer]);
        }

        $typingAt = $other === LiveSalesMessage::AGENT ? $chat->agent_typing_at : $chat->customer_typing_at;
        $messages = $chat->messages()->with('proposal.order')->latest('id')->limit(100)->get()->reverse()->values();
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
     * Card numbers, OTPs, PINs and CVVs never belong in chat: long digit runs keep only their last
     * four digits, and a short code written after one of those words is hidden completely.
     */
    public static function maskSensitive(string $body): string
    {
        $body = (string) preg_replace_callback('/\b(?:\d[ -]?){12,18}\d\b/u', function (array $m): string {
            $digits = (string) preg_replace('/\D/u', '', $m[0]);

            return str_repeat('•', max(0, mb_strlen($digits) - 4)).mb_substr($digits, -4);
        }, $body);

        return (string) preg_replace_callback(
            '/(otp|one[ -]?time|pin|cvv|cvc|cvv2|security code|verification code|passcode|ওটিপি|পিন|কোড)([^\d\n]{0,15})(\d(?:[ -]?\d){2,7})(?!\d)/iu',
            fn (array $m): string => $m[1].$m[2].str_repeat('•', mb_strlen((string) preg_replace('/\D/u', '', $m[3]))),
            $body,
        );
    }

    /**
     * Sends a help card: a how-to-order guide or a payment method's tutorial.
     *
     * @param  array{title: string, url: string|null, video_url?: string|null}  $meta
     */
    public function agentSendHelp(StorefrontVisitor $visitor, User $agent, string $body, array $meta): LiveSalesMessage
    {
        $chat = LiveSalesChat::query()->firstOrCreate(['visitor_id' => $visitor->id], ['workspace_id' => $visitor->workspace_id]);
        $chat->forceFill(['agent_user_id' => $agent->id, 'status' => 'open', 'last_message_at' => now()])->save();
        $message = $chat->messages()->create([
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
            'meta' => $m->meta,
            'proposal' => $m->proposal_id && $m->proposal ? app(LiveSalesProposalService::class)->present($m->proposal, $forAgent) : null,
            'at' => $m->created_at?->toIso8601String(),
            'status' => $m->seen_at ? 'seen' : ($m->delivered_at ? 'delivered' : 'sent'),
        ];
    }

    private function post(LiveSalesChat $chat, StorefrontVisitor $visitor, string $sender, string $body, ?int $userId): LiveSalesMessage
    {
        $message = $chat->messages()->create([
            'sender' => $sender,
            'user_id' => $userId,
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
                    'at' => $m->created_at?->format('H:i'),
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
