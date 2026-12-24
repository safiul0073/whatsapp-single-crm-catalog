<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Services\StorefrontUrl;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\CartGroup;
use App\Modules\Commerce\Storefront\Models\CartItem;
use App\Modules\Commerce\Storefront\Models\LiveSalesChat;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\LiveSalesProposal;
use App\Modules\Commerce\Storefront\Models\LiveSalesVisitorState;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cart offers and assisted orders sent in live sales chat. Prices always come from the
 * cart engine (CartService + CouponService + OrderMoney), never from the agent's input.
 */
class LiveSalesProposalService
{
    public const EXPIRES_HOURS = 48;

    public function __construct(
        protected CartService $carts,
        protected LiveSalesService $sales,
        protected StorefrontUrl $urls,
    ) {}

    /**
     * Prices a list of lines exactly as the cart would, without keeping anything.
     *
     * @param  list<array{variant_id: int, quantity: int}>  $items
     * @return array<string, mixed>
     */
    public function price(int $workspaceId, array $items, ?string $coupon, ?int $customerId): array
    {
        DB::beginTransaction();
        try {
            $cart = Cart::query()->create([
                'workspace_id' => $workspaceId,
                'customer_id' => $customerId,
                'token_hash' => hash('sha256', Str::random(64)),
                'currency' => StoreOrderSetting::catalogCurrency($workspaceId),
                'coupon_code' => $coupon ? strtoupper($coupon) : null,
                'expires_at' => now()->addMinute(),
            ]);
            foreach ($items as $item) {
                $this->carts->addRetail($cart, (int) $item['variant_id'], (int) $item['quantity']);
            }
            $summary = $this->carts->summary($cart);
        } finally {
            DB::rollBack();
        }

        return $summary;
    }

    /**
     * Prices lines for a visitor's delivery country, or the country they browse from.
     *
     * @param  list<array{variant_id: int, quantity: int}>  $items
     * @return array<string, mixed>
     */
    public function priceForVisitor(StorefrontVisitor $visitor, array $items, ?string $coupon, ?string $country = null): array
    {
        return app(CountryPricingService::class)->during($country ?: $visitor->country_code, fn (): array => $this->price($visitor->workspace_id, $items, $coupon, $visitor->customer_id));
    }

    /**
     * @param  array{kind: string, items: list<array{variant_id: int, quantity: int}>, coupon_code?: string|null, note?: string|null, shipping_address?: array<string, string|null>|null}  $data
     */
    public function send(StorefrontVisitor $visitor, User $agent, array $data): LiveSalesProposal
    {
        $coupon = isset($data['coupon_code']) && $data['coupon_code'] !== '' ? strtoupper((string) $data['coupon_code']) : null;
        $summary = $this->priceForVisitor($visitor, $data['items'], $coupon, $data['shipping_address']['country'] ?? null);
        abort_if($summary['items'] === [], 422, 'Add at least one product.');

        $chat = LiveSalesChat::query()->firstOrCreate(['visitor_id' => $visitor->id], ['workspace_id' => $visitor->workspace_id]);
        $chat->forceFill(['agent_user_id' => $agent->id, 'status' => 'open', 'last_message_at' => now()])->save();
        $address = array_filter((array) ($data['shipping_address'] ?? []), fn ($v): bool => $v !== null && $v !== '');

        $proposal = LiveSalesProposal::query()->create([
            'workspace_id' => $visitor->workspace_id,
            'chat_id' => $chat->id,
            'visitor_id' => $visitor->id,
            'agent_user_id' => $agent->id,
            'kind' => $data['kind'],
            'token' => Str::random(48),
            'items' => collect($data['items'])->map(fn (array $i): array => ['variant_id' => (int) $i['variant_id'], 'quantity' => (int) $i['quantity']])->values()->all(),
            'coupon_code' => $coupon,
            'note' => isset($data['note']) ? LiveSalesService::maskSensitive(trim((string) $data['note'])) : null,
            'shipping_address' => $address ?: null,
            'currency' => $summary['currency'],
            'subtotal' => $summary['subtotal'],
            'discount' => $summary['discount'],
            'total' => $summary['total'],
            'status' => LiveSalesProposal::PENDING,
            'expires_at' => now()->addHours(self::EXPIRES_HOURS),
        ]);

        $message = $chat->messages()->create([
            'sender' => LiveSalesMessage::AGENT,
            'user_id' => $agent->id,
            'kind' => 'proposal',
            'proposal_id' => $proposal->id,
            'body' => $proposal->kind === LiveSalesProposal::KIND_ORDER ? 'Order summary' : 'Cart offer',
        ]);
        LiveSalesChatEvent::send($visitor->visitor_key, 'message', ['message' => $this->sales->present($message)]);

        return $proposal;
    }

    /**
     * Loads an accepted proposal into the shopper's cart, replacing its retail lines (wholesale
     * packs are kept). Returns the cart summary and, when a new cart was made, its token.
     *
     * @return array<string, mixed>
     */
    public function accept(LiveSalesProposal $proposal, Request $request): array
    {
        return DB::transaction(function () use ($proposal, $request): array {
            $locked = LiveSalesProposal::query()->lockForUpdate()->findOrFail($proposal->id);
            abort_unless($locked->isOpen(), 410, 'This offer is no longer available.');
            $token = null;
            try {
                $cart = $this->carts->resolve($request, true);
            } catch (ModelNotFoundException) {
                [$cart, $token] = $this->carts->create($locked->workspace_id, $request->attributes->get('store_customer')?->id);
            }

            CartGroup::query()->where('cart_id', $cart->id)->whereNull('removed_at')->get()
                ->filter(fn (CartGroup $g): bool => ($g->selection['type'] ?? null) === 'retail')
                ->each(fn (CartGroup $g) => $this->carts->removeGroup($cart, $g->id));
            CartItem::query()->where('cart_id', $cart->id)->whereNull('group_id')->delete();
            foreach ($locked->items as $item) {
                $this->carts->addRetail($cart, (int) $item['variant_id'], (int) $item['quantity']);
            }
            $cart->update(['coupon_code' => $locked->coupon_code]);
            $summary = $this->carts->summary($cart);

            $locked->update(['status' => LiveSalesProposal::ACCEPTED, 'cart_id' => $cart->id, 'responded_at' => now()]);
            $this->notifyAgent($locked, 'accepted');

            return ['cart' => $summary, 'cart_token' => $token, 'proposal' => $this->present($locked)];
        }, 3);
    }

    public function decline(LiveSalesProposal $proposal): LiveSalesProposal
    {
        abort_unless($proposal->isOpen(), 410, 'This offer is no longer available.');
        $proposal->update(['status' => LiveSalesProposal::DECLINED, 'responded_at' => now()]);
        $this->notifyAgent($proposal, 'declined');

        return $proposal;
    }

    /** Credits the order to the live sales proposal that filled this cart, and to the visitor whose cart it was. */
    public function orderPlaced(Cart $cart, Order $order): void
    {
        rescue(fn () => LiveSalesVisitorState::query()
            ->where('workspace_id', $order->workspace_id)
            ->where('cart_id', $cart->id)
            ->update(['order_id' => $order->id, 'checkout_status' => $order->payment_state === 'paid' ? 'completed' : 'payment_pending', 'payment_alerted_at' => null]), report: true);
        rescue(fn () => LiveSalesProposal::query()
            ->where('workspace_id', $order->workspace_id)
            ->where('cart_id', $cart->id)
            ->where('status', LiveSalesProposal::ACCEPTED)
            ->latest('id')
            ->first()
            ?->update(['status' => LiveSalesProposal::ORDERED, 'order_id' => $order->id]), report: true);
    }

    public function findByToken(int $workspaceId, string $token): LiveSalesProposal
    {
        return LiveSalesProposal::query()->where('workspace_id', $workspaceId)->where('token', $token)->firstOrFail();
    }

    /** The link a customer can open anywhere (WhatsApp, SMS) to load this offer and pay. */
    public function link(LiveSalesProposal $proposal): string
    {
        return $this->urls->path($proposal->workspace_id, 'checkout?assist='.$proposal->token);
    }

    /**
     * Re-prices the stored lines for display, so names, images and stock are current.
     *
     * @return array<string, mixed>
     */
    public function present(LiveSalesProposal $p, bool $forAgent = false): array
    {
        $lines = [];
        try {
            $country = $p->shipping_address['country'] ?? $p->visitor?->country_code;
            $summary = app(CountryPricingService::class)->during($country, fn (): array => $this->price($p->workspace_id, $p->items, null, null));
            $lines = collect($summary['items'])->map(fn (array $i): array => [
                'variant_id' => $i['variant_id'],
                'name' => $i['name'],
                'image' => $i['image'] ?? $i['product_image'] ?? null,
                'color' => $i['color_name'] ?? null,
                'size' => $i['size'] ?? null,
                'quantity' => $i['quantity'],
                'price' => $i['price'],
                'line_total' => $i['line_total'],
            ])->values()->all();
        } catch (Throwable) {
            // A product that went offline still shows the stored totals.
        }
        $status = $p->status === LiveSalesProposal::PENDING && $p->expires_at->isPast() ? 'expired' : $p->status;
        $precision = StoreOrderSetting::forWorkspace($p->workspace_id)->precision();
        $money = fn ($amount): string => OrderMoney::decimal(OrderMoney::minor($amount, $precision), $precision);

        return [
            'id' => $p->id,
            'token' => $p->token,
            'kind' => $p->kind,
            'status' => $status,
            'items' => $lines,
            'coupon_code' => $p->coupon_code,
            'note' => $p->note,
            'shipping_address' => $p->shipping_address,
            'currency' => $p->currency,
            'subtotal' => $money($p->subtotal),
            'discount' => $money($p->discount),
            'total' => $money($p->total),
            'expires_at' => $p->expires_at->toIso8601String(),
        ] + ($forAgent ? [
            'link' => $this->link($p),
            'order' => $p->order ? [
                'id' => $p->order->id,
                'number' => $p->order->number,
                'status' => $p->order->status,
                'payment_state' => $p->order->payment_state,
                'total' => $money($p->order->total),
            ] : null,
        ] : []);
    }

    private function notifyAgent(LiveSalesProposal $proposal, string $outcome): void
    {
        $visitor = $proposal->visitor;
        if ($visitor) {
            LiveSalesChatEvent::send($visitor->visitor_key, 'proposal', ['id' => $proposal->id, 'status' => $outcome]);
        }
    }
}
