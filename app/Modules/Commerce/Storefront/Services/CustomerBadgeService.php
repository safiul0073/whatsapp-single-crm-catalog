<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\CustomerBadge;
use App\Modules\Commerce\Storefront\Models\CustomerBadgeAward;
use App\Modules\Commerce\Storefront\Models\Referral;
use App\Modules\Contacts\Models\Contact;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Customer badges: owner-defined levels earned from delivered orders, paid amount and credited referrals.
 * A badge, once earned, is never taken away by falling totals.
 */
class CustomerBadgeService
{
    /**
     * @return Collection<int, CustomerBadge>
     */
    public function activeBadges(int $workspace): Collection
    {
        return CustomerBadge::query()->where('workspace_id', $workspace)->where('active', true)->orderBy('rank')->get();
    }

    /**
     * Every badge of the store, on or off, with `holders_count`.
     *
     * @return Collection<int, CustomerBadge>
     */
    public function withHolders(int $workspace): Collection
    {
        return CustomerBadge::query()->where('workspace_id', $workspace)
            ->withCount(['awards as holders_count' => fn (Builder $q) => $q->where('current', true)])
            ->orderBy('rank')->get();
    }

    /** Only one active badge may have no targets: it is the badge every customer starts with. */
    public function startingTaken(CustomerBadge $badge): bool
    {
        return $badge->isStarting() && CustomerBadge::query()->where('workspace_id', $badge->workspace_id)->whereKeyNot($badge->id)->where('active', true)
            ->whereNull('min_orders')->whereNull('min_spend')->whereNull('min_referrals')->exists();
    }

    /**
     * @param  Collection<int, CustomerBadge>  $badges
     */
    public function unusedIcon(Collection $badges): string
    {
        return collect(CustomerBadge::ICONS)->diff($badges->pluck('icon'))->first() ?? CustomerBadge::ICONS[0];
    }

    /**
     * @return array{orders: int, spend_minor: int, referrals: int}
     */
    public function metrics(Customer $customer): array
    {
        $settings = StoreOrderSetting::forWorkspace($customer->workspace_id);
        $precision = $settings->precision();
        $orders = Order::query()
            ->where('workspace_id', $customer->workspace_id)
            ->where('contact_id', $customer->contact_id)
            ->where('status', 'completed')
            ->where('currency', $settings->currency)
            ->get(['total', 'refunded_amount']);
        $spend = 0;
        foreach ($orders as $order) {
            $spend += max(0, OrderMoney::minor((string) ($order->total ?? 0), $precision) - OrderMoney::minor((string) ($order->refunded_amount ?? 0), $precision));
        }
        $referrals = Referral::query()
            ->where('workspace_id', $customer->workspace_id)
            ->where('referrer_customer_id', $customer->id)
            ->whereHas('transactions', fn (Builder $q) => $q->where('status', 'credited'))
            ->count();

        return ['orders' => $orders->count(), 'spend_minor' => $spend, 'referrals' => $referrals];
    }

    /**
     * The targets a badge sets, each with the customer's progress toward it.
     *
     * @param  array{orders: int, spend_minor: int, referrals: int}  $metrics
     * @return list<array{type: string, current: int, required: int, met: bool}>
     */
    public function targets(CustomerBadge $badge, array $metrics, int $precision): array
    {
        $targets = [];
        if ($badge->min_orders !== null) {
            $targets[] = ['type' => 'orders', 'current' => $metrics['orders'], 'required' => $badge->min_orders];
        }
        if ($badge->min_spend !== null) {
            $targets[] = ['type' => 'spend', 'current' => $metrics['spend_minor'], 'required' => OrderMoney::minor((string) $badge->min_spend, $precision)];
        }
        if ($badge->min_referrals !== null) {
            $targets[] = ['type' => 'referrals', 'current' => $metrics['referrals'], 'required' => $badge->min_referrals];
        }

        return array_map(fn (array $t): array => [...$t, 'met' => $t['current'] >= $t['required']], $targets);
    }

    /**
     * @param  array{orders: int, spend_minor: int, referrals: int}  $metrics
     */
    public function qualifies(CustomerBadge $badge, array $metrics, int $precision): bool
    {
        $met = array_column($this->targets($badge, $metrics, $precision), 'met');
        if ($met === []) {
            return true;
        }

        return $badge->match === 'all' ? ! in_array(false, $met, true) : in_array(true, $met, true);
    }

    public function current(Customer $customer): ?CustomerBadge
    {
        $award = $customer->relationLoaded('currentBadgeAward')
            ? $customer->currentBadgeAward
            : CustomerBadgeAward::query()->where('customer_id', $customer->id)->where('current', true)->with('badge')->first();
        $badge = $award?->badge;

        return $badge?->active ? $badge : null;
    }

    /**
     * Move the customer up to the best badge they qualify for. Never moves them down, except off a
     * badge the owner deactivated or deleted, onto the best active badge they earned or qualify for.
     */
    public function refresh(Customer $customer, string $reason = 'recalculated'): ?CustomerBadge
    {
        $badges = $this->activeBadges($customer->workspace_id);
        if ($badges->isEmpty()) {
            return null;
        }
        $precision = StoreOrderSetting::forWorkspace($customer->workspace_id)->precision();
        $metrics = $this->metrics($customer);
        $best = $badges->sortByDesc('rank')->first(fn (CustomerBadge $b): bool => $this->qualifies($b, $metrics, $precision));

        return DB::transaction(function () use ($customer, $badges, $best, $reason): ?CustomerBadge {
            $awards = CustomerBadgeAward::query()->where('customer_id', $customer->id)->lockForUpdate()->get();
            $current = $awards->firstWhere('current', true);
            $currentBadge = $current ? $badges->firstWhere('id', $current->badge_id) : null;
            $earned = $badges->whereIn('id', $awards->pluck('badge_id'))->sortByDesc('rank')->first();
            $target = collect([$currentBadge ?? $earned, $best])->filter()->sortByDesc('rank')->first();
            if (! $target || $target->id === $currentBadge?->id) {
                return $currentBadge;
            }
            CustomerBadgeAward::query()->where('customer_id', $customer->id)->where('current', true)->update(['current' => false]);
            $existing = $awards->firstWhere('badge_id', $target->id);
            if ($existing) {
                $existing->update(['current' => true]);
            } else {
                CustomerBadgeAward::query()->create([
                    'workspace_id' => $customer->workspace_id,
                    'customer_id' => $customer->id,
                    'badge_id' => $target->id,
                    'reason' => $target->isStarting() ? 'starting' : $reason,
                    'current' => true,
                    'awarded_at' => now(),
                ]);
            }
            $customer->unsetRelation('currentBadgeAward');

            return $target;
        });
    }

    public function refreshForOrder(Order $order, string $reason = 'order'): void
    {
        if (! $order->contact_id) {
            return;
        }
        $customer = Customer::query()->where('workspace_id', $order->workspace_id)->where('contact_id', $order->contact_id)->first();
        if ($customer) {
            $this->refresh($customer, $reason);
        }
    }

    public function refreshWorkspace(int $workspace): void
    {
        Customer::query()->where('workspace_id', $workspace)->chunkById(200, function (Collection $customers): void {
            foreach ($customers as $customer) {
                $this->refresh($customer);
            }
        });
    }

    /**
     * Contacts whose customer currently holds one of the given badges.
     *
     * @param  array<int, int>  $badgeIds
     */
    public function contactQuery(int $workspace, array $badgeIds): Builder
    {
        $contactIds = Customer::query()
            ->where('workspace_id', $workspace)
            ->whereHas('currentBadgeAward', fn (Builder $q) => $q->whereIn('badge_id', $badgeIds)->whereHas('badge', fn (Builder $b) => $b->where('active', true)))
            ->select('contact_id');

        return Contact::query()->where('workspace_id', $workspace)->whereIn('contacts.id', $contactIds);
    }

    /**
     * Badge discount in minor units for cart lines (`minor_total`, `mode`).
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function discountMinor(?CustomerBadge $badge, array $items, int $precision): int
    {
        if (! $badge || $badge->discount_type === 'none') {
            return 0;
        }
        $eligible = $this->eligibleMinor($badge, $items);
        if ($eligible <= 0 || $eligible < OrderMoney::minor((string) ($badge->discount_min_order ?? 0), $precision)) {
            return 0;
        }
        $discount = $badge->discount_type === 'percentage'
            ? intdiv($eligible * OrderMoney::minor((string) $badge->discount_value, 2), 10000)
            : OrderMoney::minor((string) $badge->discount_value, $precision);
        $cap = $badge->max_discount !== null ? OrderMoney::minor((string) $badge->max_discount, $precision) : PHP_INT_MAX;

        return max(0, min($eligible, $discount, $cap));
    }

    /**
     * Cart lines the badge discount applies to, by line id, with their totals.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<int|string, int>
     */
    public function eligibleLines(CustomerBadge $badge, array $items): array
    {
        $lines = [];
        foreach ($items as $item) {
            $wholesale = ($item['mode'] ?? null) === 'wholesale';
            if ($badge->applies_to === 'all' || ($badge->applies_to === 'wholesale') === $wholesale) {
                $lines[$item['id']] = (int) $item['minor_total'];
            }
        }

        return $lines;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function eligibleMinor(CustomerBadge $badge, array $items): int
    {
        return array_sum($this->eligibleLines($badge, $items));
    }

    public function freeShipping(?CustomerBadge $badge, int $subtotalMinor, int $precision): bool
    {
        return (bool) $badge?->free_shipping && $subtotalMinor >= OrderMoney::minor((string) ($badge->free_shipping_min_order ?? 0), $precision);
    }

    /**
     * @return array{id: int, name: string, color: string, icon: string}|null
     */
    public function summary(?CustomerBadge $badge): ?array
    {
        return $badge ? ['id' => $badge->id, 'name' => $badge->name, 'color' => $badge->color, 'icon' => $badge->icon] : null;
    }

    /**
     * A badge with its targets and benefits as money strings, for the API.
     *
     * @return array<string, mixed>
     */
    public function describe(CustomerBadge $badge, int $precision): array
    {
        $money = fn ($v): ?string => $v === null ? null : OrderMoney::decimal(OrderMoney::minor((string) $v, $precision), $precision);

        return [
            ...$this->summary($badge),
            'description' => $badge->description,
            'rank' => $badge->rank,
            'match' => $badge->match,
            'min_orders' => $badge->min_orders,
            'min_spend' => $money($badge->min_spend),
            'min_referrals' => $badge->min_referrals,
            'discount_type' => $badge->discount_type,
            'discount_value' => $badge->discount_type === 'percentage' ? rtrim(rtrim(number_format((float) $badge->discount_value, 2, '.', ''), '0'), '.') : $money($badge->discount_value),
            'max_discount' => $money($badge->max_discount),
            'discount_min_order' => $money($badge->discount_min_order),
            'free_shipping' => $badge->free_shipping,
            'free_shipping_min_order' => $money($badge->free_shipping_min_order),
            'applies_to' => $badge->applies_to,
        ];
    }

    /**
     * Current badge, next badge with per-target progress, and every active level.
     *
     * @return array<string, mixed>
     */
    public function progress(Customer $customer): array
    {
        $settings = StoreOrderSetting::forWorkspace($customer->workspace_id);
        $precision = $settings->precision();
        $badges = $this->activeBadges($customer->workspace_id);
        $current = $this->current($customer);
        $metrics = $this->metrics($customer);
        $next = $badges->first(fn (CustomerBadge $b): bool => $b->rank > ($current?->rank ?? -1) && ! $b->isStarting());
        $money = fn (int $minor): string => OrderMoney::decimal($minor, $precision);

        return [
            'currency' => $settings->currency,
            'badge' => $current ? $this->describe($current, $precision) : null,
            'metrics' => ['orders' => $metrics['orders'], 'spend' => $money($metrics['spend_minor']), 'referrals' => $metrics['referrals']],
            'next' => $next ? [
                ...$this->describe($next, $precision),
                'targets' => array_map(fn (array $t): array => $t['type'] === 'spend'
                    ? [...$t, 'current' => $money($t['current']), 'required' => $money($t['required'])]
                    : $t, $this->targets($next, $metrics, $precision)),
            ] : null,
            'levels' => $badges->map(fn (CustomerBadge $b): array => $this->describe($b, $precision))->values()->all(),
        ];
    }
}
