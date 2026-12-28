<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\CartGroup;
use App\Modules\Commerce\Storefront\Models\CartItem;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\LiveSalesVisitorState;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Shows staff the carts shoppers have filled but not ordered, whether or not the shopper is online.
 * Reads only: looking at a cart never refreshes, removes or touches anything in it.
 */
class OpenCartService
{
    /** Carts shown in full on a customer's page. */
    public const CUSTOMER_LIMIT = 5;

    public function __construct(protected CartService $carts, protected CountryPricingService $pricing) {}

    /**
     * Carts with items that are not ordered or expired, with `last_changed` (items or packs added, changed or removed).
     *
     * @return Builder<Cart>
     */
    public function query(int $workspaceId): Builder
    {
        $changes = CartItem::query()->toBase()->select('updated_at')->whereColumn('cart_id', 'commerce_carts.id')
            ->unionAll(CartGroup::query()->toBase()->select('updated_at')->whereColumn('cart_id', 'commerce_carts.id'));

        return Cart::query()
            ->select('commerce_carts.*')
            ->selectSub($changes->orderByDesc('updated_at')->limit(1), 'last_changed')
            ->withCasts(['last_changed' => 'datetime'])
            ->where('workspace_id', $workspaceId)
            ->whereNull('completed_at')
            ->where('expires_at', '>', now())
            ->whereHas('items');
    }

    /**
     * Open carts, newest change first, with `items_count` and `pieces`.
     *
     * @param  'all'|'customers'|'guests'  $who
     */
    public function list(int $workspaceId, string $who = 'all', string $search = ''): LengthAwarePaginator
    {
        return $this->query($workspaceId)
            ->with('customer.contact')
            ->withCount('items')
            ->withSum('items as pieces', 'quantity')
            ->when($who === 'customers', fn (Builder $q) => $q->whereNotNull('customer_id'))
            ->when($who === 'guests', fn (Builder $q) => $q->whereNull('customer_id'))
            ->when($search !== '', function (Builder $q) use ($search): void {
                $like = '%'.addcslashes($search, '\\%_').'%';
                $q->whereHas('customer', fn (Builder $c) => $c->where('verified_phone', 'like', $like)
                    ->orWhereHas('contact', fn (Builder $contact) => $contact->where('name', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('email', 'like', $like)));
            })
            ->orderByDesc('last_changed')
            ->orderByDesc('id')
            ->paginate(25);
    }

    /**
     * @return array{open: int, customers: int, pieces: int}
     */
    public function stats(int $workspaceId): array
    {
        $open = $this->query($workspaceId);

        return [
            'open' => (clone $open)->count(),
            'customers' => (clone $open)->whereNotNull('customer_id')->count(),
            'pieces' => (int) CartItem::query()->whereIn('cart_id', (clone $open)->select('id'))->sum('quantity'),
        ];
    }

    /**
     * Pieces waiting in each customer's open carts; customers without one are left out.
     *
     * @param  Collection<int, int>  $customerIds
     * @return Collection<int, int>
     */
    public function pieces(int $workspaceId, Collection $customerIds): Collection
    {
        return CartItem::query()
            ->join('commerce_carts', 'commerce_carts.id', '=', 'commerce_cart_items.cart_id')
            ->where('commerce_carts.workspace_id', $workspaceId)
            ->whereIn('commerce_carts.customer_id', $customerIds)
            ->whereNull('commerce_carts.completed_at')
            ->where('commerce_carts.expires_at', '>', now())
            ->groupBy('commerce_carts.customer_id')
            ->selectRaw('commerce_carts.customer_id, SUM(commerce_cart_items.quantity) as pieces')
            ->pluck('pieces', 'customer_id')
            ->map(fn ($pieces): int => (int) $pieces);
    }

    /**
     * Whether each cart's shopper is on the website now, when they were last there and their country. A customer
     * is online from any of their browsers; a guest only from the browser that holds the cart.
     *
     * @param  Collection<int, Cart>  $carts
     * @return array<int, array{online: bool, last_seen: Carbon|null, country: string|null}>
     */
    public function presence(Collection $carts): array
    {
        if ($carts->isEmpty()) {
            return [];
        }
        $columns = ['id', 'customer_id', 'country_code', 'last_seen_at'];
        $byCustomer = StorefrontVisitor::query()->whereIn('workspace_id', $carts->pluck('workspace_id')->unique())->whereIn('customer_id', $carts->pluck('customer_id')->filter()->unique())
            ->orderBy('last_seen_at')->get($columns)->keyBy('customer_id');
        $byCart = LiveSalesVisitorState::query()->whereIn('cart_id', $carts->pluck('id'))->with('visitor:'.implode(',', $columns))->get()
            ->filter(fn (LiveSalesVisitorState $state): bool => $state->visitor !== null)
            ->sortBy(fn (LiveSalesVisitorState $state) => $state->visitor->last_seen_at)
            ->keyBy('cart_id');
        $liveSince = now()->subMinutes(VisitorAnalyticsService::LIVE_MINUTES);

        return $carts->mapWithKeys(function (Cart $cart) use ($byCustomer, $byCart, $liveSince): array {
            $visitor = $cart->customer_id ? $byCustomer->get($cart->customer_id) : $byCart->get($cart->id)?->visitor;

            return [$cart->id => [
                'online' => (bool) $visitor?->last_seen_at?->gte($liveSince),
                'last_seen' => $visitor?->last_seen_at,
                'country' => $visitor?->country_code,
            ]];
        })->all();
    }

    /**
     * One cart with its items and totals, priced for the shopper's country. A coupon that no longer works is
     * left out of the totals instead of hiding the cart.
     *
     * @return array{summary: array<string, mixed>, presence: array<string, mixed>, lastChanged: Carbon|null, couponProblem: string|null}
     */
    public function details(Cart $cart): array
    {
        $presence = $this->presence(collect([$cart]))[$cart->id];
        $couponProblem = null;
        $summary = $this->pricing->during($presence['country'], function () use ($cart, &$couponProblem): array {
            try {
                return $this->carts->summary($cart);
            } catch (HttpException $e) {
                if (! $cart->coupon_code || $e->getStatusCode() !== 422) {
                    throw $e;
                }
                $couponProblem = $e->getMessage();
                $withoutCoupon = clone $cart;
                $withoutCoupon->coupon_code = null;

                return $this->carts->summary($withoutCoupon);
            }
        });
        $changed = max($cart->items()->max('updated_at'), $cart->groups()->max('updated_at'));

        return ['summary' => $summary, 'presence' => $presence, 'lastChanged' => $changed ? Carbon::parse($changed) : null, 'couponProblem' => $couponProblem];
    }

    /**
     * The customer's open carts, newest change first. They can have one per browser or phone.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function forCustomer(Customer $customer): Collection
    {
        return $this->query($customer->workspace_id)->where('customer_id', $customer->id)
            ->orderByDesc('last_changed')->orderByDesc('id')->limit(self::CUSTOMER_LIMIT)->get()
            ->map(fn (Cart $cart): array => ['cart' => $cart, ...$this->details($cart)]);
    }
}
