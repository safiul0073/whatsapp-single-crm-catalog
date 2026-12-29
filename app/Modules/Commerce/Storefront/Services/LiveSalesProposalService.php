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
use App\Modules\Commerce\Storefront\Models\Coupon;
use App\Modules\Commerce\Storefront\Models\LiveSalesChat;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\LiveSalesProposal;
use App\Modules\Commerce\Storefront\Models\LiveSalesVisitorState;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
        protected LiveSalesOfferTemplateService $templates,
    ) {}

    /**
     * Prices a list of lines exactly as the cart would, without keeping anything. A line is a
     * retail size, or a wholesale pack selection of one product.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array{type: string, value: string}|null  $discount
     * @return array<string, mixed>
     */
    public function price(int $workspaceId, array $items, ?string $coupon, ?int $customerId, ?array $discount = null): array
    {
        DB::beginTransaction();
        try {
            if ($discount) {
                $coupon = $this->discountCoupon($workspaceId, $discount)->code;
            }
            $cart = Cart::query()->create([
                'workspace_id' => $workspaceId,
                'customer_id' => $customerId,
                'token_hash' => hash('sha256', Str::random(64)),
                'currency' => StoreOrderSetting::catalogCurrency($workspaceId),
                'coupon_code' => $coupon ? strtoupper($coupon) : null,
                'expires_at' => now()->addMinute(),
            ]);
            $this->addLines($cart, $items);
            $summary = $this->carts->summary($cart);
        } finally {
            DB::rollBack();
        }

        return $summary;
    }

    /**
     * Prices lines for a visitor's delivery country, or the country they browse from.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array{type: string, value: string}|null  $discount
     * @return array<string, mixed>
     */
    public function priceForVisitor(StorefrontVisitor $visitor, array $items, ?string $coupon, ?string $country = null, ?array $discount = null): array
    {
        $summary = app(CountryPricingService::class)->during($country ?: $visitor->country_code, fn (): array => $this->price($visitor->workspace_id, $items, $coupon, $visitor->customer_id, $discount));
        if ($discount && OrderMoney::minor($summary['total'], $summary['precision']) <= 0) {
            throw ValidationException::withMessages(['discount_value' => __('The discount must be less than the offer total.')]);
        }

        return $summary;
    }

    /**
     * What an offer would cost, and its message with the prices filled in.
     *
     * @param  array<string, mixed>  $data
     * @return array{currency: string, subtotal: string, discount: string, total: string, original_total: string, offer_minutes: int|null, warnings: list<string>, note: string|null}
     */
    public function preview(StorefrontVisitor $visitor, array $data): array
    {
        $discount = self::discountFrom($data);
        $summary = $this->priceForVisitor($visitor, $data['items'], $data['coupon_code'] ?? null, $data['shipping_address']['country'] ?? null, $discount);

        return [
            ...Arr::only($summary, ['currency', 'subtotal', 'discount', 'total']),
            'original_total' => $this->originalTotal($summary['total'], $summary['discount'], $summary['precision']),
            'offer_minutes' => $discount ? self::minutes($data, $discount) : null,
            'warnings' => collect($summary['warnings'])->pluck('message')->filter()->unique()->values()->all(),
            'note' => filled($data['note'] ?? null) ? $this->templates->fill($data['note'], $visitor, $summary, self::minutes($data, $discount)) : null,
        ];
    }

    /**
     * The price just before the discount, the same one the offer message names.
     */
    private function originalTotal(string $total, string $discount, int $precision): string
    {
        return OrderMoney::decimal(OrderMoney::minor($total, $precision) + OrderMoney::minor($discount, $precision), $precision);
    }

    /**
     * How long an offer stays open. Only a discount can have its own time.
     *
     * @param  array<string, mixed>  $data
     * @param  array{type: string, value: string}|null  $discount
     */
    private static function minutes(array $data, ?array $discount): int
    {
        return $discount && filled($data['discount_minutes'] ?? null) ? (int) $data['discount_minutes'] : self::EXPIRES_HOURS * 60;
    }

    /**
     * The discount an agent typed in, or null when the offer has none.
     *
     * @param  array<string, mixed>  $data
     * @return array{type: string, value: string}|null
     */
    public static function discountFrom(array $data): ?array
    {
        return filled($data['discount_type'] ?? null) ? ['type' => (string) $data['discount_type'], 'value' => (string) $data['discount_value']] : null;
    }

    /**
     * @param  array{kind: string, items: list<array<string, mixed>>, coupon_code?: string|null, discount_type?: string|null, discount_value?: string|float|null, discount_minutes?: int|null, note?: string|null, shipping_address?: array<string, string|null>|null}  $data
     */
    public function send(StorefrontVisitor $visitor, User $agent, array $data): LiveSalesProposal
    {
        $coupon = isset($data['coupon_code']) && $data['coupon_code'] !== '' ? strtoupper((string) $data['coupon_code']) : null;
        $discount = self::discountFrom($data);
        $summary = $this->priceForVisitor($visitor, $data['items'], $coupon, $data['shipping_address']['country'] ?? null, $discount);
        abort_if($summary['items'] === [], 422, 'Add at least one product.');
        abort_if($summary['warnings'] !== [], 422, (string) ($summary['warnings'][0]['message'] ?? 'Review the products in this offer.'));
        $note = trim((string) ($data['note'] ?? ''));
        if ($this->templates->lacksDiscount($note, $summary)) {
            throw ValidationException::withMessages(['discount_value' => __('This message is about a discount. Enter the discount amount.')]);
        }
        $minutes = self::minutes($data, $discount);
        $note = $note === '' ? null : $this->templates->fill($note, $visitor, $summary, $minutes);
        $endsAt = now()->addMinutes($minutes);
        $address = array_filter((array) ($data['shipping_address'] ?? []), fn ($v): bool => $v !== null && $v !== '');

        [$proposal, $message] = DB::transaction(function () use ($visitor, $agent, $data, $coupon, $discount, $summary, $note, $endsAt, $address): array {
            $chat = LiveSalesChat::query()->firstOrCreate(['visitor_id' => $visitor->id], ['workspace_id' => $visitor->workspace_id]);
            $chat->forceFill(['agent_user_id' => $agent->id, 'status' => 'open', 'last_message_at' => now()])->save();
            $given = $discount ? $this->discountCoupon($visitor->workspace_id, $discount, $summary, $endsAt) : null;
            $proposal = LiveSalesProposal::query()->create([
                'workspace_id' => $visitor->workspace_id,
                'chat_id' => $chat->id,
                'visitor_id' => $visitor->id,
                'agent_user_id' => $agent->id,
                'kind' => $data['kind'],
                'token' => Str::random(48),
                'items' => collect($data['items'])->map(fn (array $line): array => $this->line($line))->values()->all(),
                'coupon_code' => $given?->code ?? $coupon,
                'coupon_id' => $given?->id,
                'discount_type' => $discount['type'] ?? null,
                'discount_value' => $discount['value'] ?? null,
                'note' => $note,
                'shipping_address' => $address ?: null,
                'currency' => $summary['currency'],
                'subtotal' => $summary['subtotal'],
                'discount' => $summary['discount'],
                'total' => $summary['total'],
                'status' => LiveSalesProposal::PENDING,
                'expires_at' => $endsAt,
            ]);
            $message = $chat->messages()->create([
                'sender' => LiveSalesMessage::AGENT,
                'user_id' => $agent->id,
                'kind' => 'proposal',
                'proposal_id' => $proposal->id,
                'body' => $proposal->kind === LiveSalesProposal::KIND_ORDER ? 'Order summary' : 'Cart offer',
            ]);

            return [$proposal, $message];
        });
        LiveSalesChatEvent::send($visitor->visitor_key, 'message', ['message' => $this->sales->present($message)]);

        return $proposal;
    }

    /**
     * A one-time coupon behind a discount given in chat, so the cart and checkout apply it like any
     * other. It covers only the products offered: a percentage never gives more money than the offer
     * showed, and a fixed amount needs most of the offer still in the cart. The quarter left over
     * allows for badge discounts and delivery country prices, which are only known at checkout.
     *
     * @param  array{type: string, value: string}  $discount
     * @param  array<string, mixed>|null  $summary
     */
    private function discountCoupon(int $workspaceId, array $discount, ?array $summary = null, ?CarbonInterface $endsAt = null): Coupon
    {
        $limits = [];
        if ($summary) {
            $precision = $summary['precision'];
            $before = OrderMoney::minor($summary['subtotal'], $precision) - OrderMoney::minor($summary['badge_discount'], $precision);
            $limits = [
                'product_ids' => collect($summary['items'])->pluck('product_id')->unique()->values()->all(),
                'min_order' => $discount['type'] === LiveSalesProposal::FIXED ? OrderMoney::decimal(intdiv($before * 3, 4), $precision) : 0,
                'max_discount' => $summary['discount'],
                'expires_at' => $endsAt,
            ];
        }

        return Coupon::query()->create([
            'workspace_id' => $workspaceId,
            'code' => 'LIVE-'.Str::upper(Str::random(10)),
            'type' => $discount['type'],
            'value' => $discount['value'],
            'usage_limit' => 1,
            'active' => true,
            ...$limits,
        ]);
    }

    /**
     * One stored offer line, keeping only what the cart needs to rebuild it.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function line(array $line): array
    {
        if (empty($line['product_id'])) {
            return ['variant_id' => (int) $line['variant_id'], 'quantity' => (int) $line['quantity']];
        }

        return [
            'product_id' => (int) $line['product_id'],
            'colors' => collect($line['colors'])->map(fn (array $c): array => ['color_id' => (int) $c['color_id'], 'box_count' => (int) $c['box_count']])->values()->all(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function addLines(Cart $cart, array $items): void
    {
        foreach ($items as $item) {
            $line = $this->line($item);
            if (isset($line['product_id'])) {
                $this->carts->addPacks($cart, ['type' => 'standard_wholesale', ...$line]);
            } else {
                $this->carts->addRetail($cart, $line['variant_id'], $line['quantity']);
            }
        }
    }

    /**
     * Loads an accepted proposal into the shopper's cart. Offered retail lines replace the cart's
     * retail lines, and offered packs replace that product's packs; other packs are kept. Returns the cart summary and, when a new cart was made, its token.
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

            $packProducts = collect($locked->items)->pluck('product_id')->filter()->all();
            $hasRetail = collect($locked->items)->contains(fn (array $line): bool => empty($line['product_id']));
            CartGroup::query()->where('cart_id', $cart->id)->whereNull('removed_at')->get()
                ->filter(fn (CartGroup $g): bool => match ($g->selection['type'] ?? null) {
                    'retail' => $hasRetail,
                    'standard_wholesale' => in_array((int) ($g->selection['product_id'] ?? 0), $packProducts, true),
                    default => false,
                })
                ->each(fn (CartGroup $g) => $this->carts->removeGroup($cart, $g->id));
            if ($hasRetail) {
                CartItem::query()->where('cart_id', $cart->id)->whereNull('group_id')->delete();
            }
            $this->addLines($cart, $locked->items);
            $cart->update(['coupon_code' => $locked->coupon_code]);
            $summary = $this->carts->summary($cart);
            $offered = collect($summary['groups'])->whereIn('selection.product_id', $packProducts)->pluck('id')->all();
            $lines = collect($summary['items'])->whereIn('group_id', $offered)->pluck('id')->all();
            $problem = collect($summary['warnings'])->first(fn (array $w): bool => in_array($w['group_id'] ?? null, $offered, true) || in_array($w['item_id'] ?? null, $lines, true));
            abort_if($problem !== null, 422, (string) ($problem['message'] ?? ''));

            $locked->update(['status' => LiveSalesProposal::ACCEPTED, 'cart_id' => $cart->id, 'responded_at' => now()]);
            $this->notifyAgent($locked, 'accepted');

            return ['cart' => $summary, 'cart_token' => $token, 'proposal' => $this->present($locked)];
        }, 3);
    }

    public function decline(LiveSalesProposal $proposal): LiveSalesProposal
    {
        abort_unless($proposal->isOpen(), 410, 'This offer is no longer available.');
        $proposal->update(['status' => LiveSalesProposal::DECLINED, 'responded_at' => now()]);
        Coupon::query()->whereKey($proposal->coupon_id)->update(['active' => false]);
        $this->notifyAgent($proposal, 'declined');

        return $proposal;
    }

    /**
     * A guest's cart was merged into their saved cart when they signed in: the discount they were
     * given, and the credit for the sale, move with it.
     */
    public function cartMerged(Cart $guest, Cart $target): void
    {
        $offers = LiveSalesProposal::query()->where('workspace_id', $target->workspace_id)->where('cart_id', $guest->id);
        if ($guest->coupon_code && (clone $offers)->whereNotNull('coupon_id')->where('coupon_code', $guest->coupon_code)->exists()) {
            $target->update(['coupon_code' => $guest->coupon_code]);
        }
        $offers->update(['cart_id' => $target->id]);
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
            $lines = $this->displayLines($summary);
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
            // The code behind a discount given in chat means nothing to people, so it is not shown.
            'coupon_code' => $p->coupon_id ? null : $p->coupon_code,
            'discount_type' => $p->discount_type,
            'discount_value' => $p->discount_type === LiveSalesProposal::FIXED ? $money($p->discount_value) : ($p->discount_type ? (string) (float) $p->discount_value : null),
            'note' => $p->note,
            'shipping_address' => $p->shipping_address,
            'currency' => $p->currency,
            'subtotal' => $money($p->subtotal),
            'discount' => $money($p->discount),
            'total' => $money($p->total),
            'original_total' => $this->originalTotal((string) $p->total, (string) $p->discount, $precision),
            'offer_minutes' => $p->discount_type ? (int) round($p->created_at->diffInMinutes($p->expires_at)) : null,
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

    /**
     * Retail lines as they are; a wholesale pack selection as one line per color, not one per size.
     *
     * @param  array<string, mixed>  $summary
     * @return list<array<string, mixed>>
     */
    private function displayLines(array $summary): array
    {
        $packs = collect($summary['groups'])->where('type', 'standard_wholesale')->keyBy('id');

        return collect($summary['items'])
            ->groupBy(fn (array $i): string => $packs->has($i['group_id']) ? 'p'.$i['group_id'].'-'.$i['color_id'] : 'v'.$i['id'])
            ->map(function (Collection $rows, string $key) use ($packs, $summary): array {
                $first = $rows->first();
                $pack = $packs->get($first['group_id']);
                $boxes = $pack ? collect($pack['selection']['colors'])->firstWhere('color_id', $first['color_id']) : null;

                return [
                    'key' => $key,
                    'variant_id' => $first['variant_id'],
                    'name' => $first['name'],
                    'image' => $first['image'] ?? $first['product_image'] ?? null,
                    'color' => $first['color_name'] ?? null,
                    'size' => $pack ? null : ($first['size'] ?? null),
                    'quantity' => $rows->sum('quantity'),
                    'packs' => $boxes ? (int) $boxes['box_count'] : null,
                    'price' => $first['price'],
                    'line_total' => OrderMoney::decimal($rows->sum('minor_total'), $summary['precision']),
                ];
            })->values()->all();
    }

    private function notifyAgent(LiveSalesProposal $proposal, string $outcome): void
    {
        $visitor = $proposal->visitor;
        if ($visitor) {
            LiveSalesChatEvent::send($visitor->visitor_key, 'proposal', ['id' => $proposal->id, 'status' => $outcome]);
        }
    }
}
