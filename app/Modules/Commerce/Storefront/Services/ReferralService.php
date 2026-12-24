<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Storefront\Jobs\RefreshCustomerBadges;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\Referral;
use App\Modules\Commerce\Storefront\Models\ReferralCode;
use App\Modules\Commerce\Storefront\Models\ReferralCustomerRule;
use App\Modules\Commerce\Storefront\Models\ReferralSetting;
use App\Modules\Commerce\Storefront\Models\ReferralTargetSlab;
use App\Modules\Commerce\Storefront\Models\ReferralTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReferralService
{
    public function __construct(private RewardWalletService $wallet) {}

    public function settings(int $workspace): ReferralSetting
    {
        return ReferralSetting::query()->firstOrNew(['workspace_id' => $workspace], [
            'enabled' => false,
            'reward_trigger' => 'delivered_order',
            'reward_scope' => 'first_order',
            'reward_type' => 'fixed',
            'reward_value' => 0,
            'min_order_amount' => 0,
            'referee_discount_type' => 'none',
            'referee_discount_value' => 0,
            'referee_min_order' => 0,
            'max_redeem_percent' => 100,
            'min_spend_balance' => 0,
            'cashin_enabled' => false,
            'min_cashin_balance' => 0,
            'cashin_methods' => [],
            'signup_milestone_count' => null,
            'signup_milestone_reward' => 0,
        ]);
    }

    public function codeFor(Customer $customer): ReferralCode
    {
        $existing = ReferralCode::query()->where('workspace_id', $customer->workspace_id)->where('customer_id', $customer->id)->first();
        if ($existing) {
            return $existing;
        }
        $base = Str::upper(Str::substr(preg_replace('/[^A-Za-z]/', '', Str::ascii((string) $customer->contact?->name)) ?: 'FRIEND', 0, 6));
        do {
            $code = $base.random_int(1000, 9999);
        } while (ReferralCode::query()->where('workspace_id', $customer->workspace_id)->where('code', $code)->exists());

        return ReferralCode::query()->firstOrCreate(['workspace_id' => $customer->workspace_id, 'customer_id' => $customer->id], ['code' => $code]);
    }

    /**
     * Link a newly registered customer to the owner of the referral code.
     */
    public function attach(Customer $referee, ?string $code): ?Referral
    {
        $settings = $this->settings($referee->workspace_id);
        $code = Str::upper(trim((string) $code));
        if (! $settings->enabled || $code === '') {
            return null;
        }

        return DB::transaction(function () use ($referee, $code, $settings): ?Referral {
            $owner = ReferralCode::query()->where('workspace_id', $referee->workspace_id)->where('code', $code)->first();
            if (! $owner || $owner->customer_id === $referee->id || Referral::query()->where('workspace_id', $referee->workspace_id)->where('referee_customer_id', $referee->id)->exists()) {
                return null;
            }
            if ($settings->max_referrals_per_customer !== null && Referral::query()->where('workspace_id', $referee->workspace_id)->where('referrer_customer_id', $owner->customer_id)->count() >= $settings->max_referrals_per_customer) {
                return null;
            }
            $referral = Referral::query()->create(['workspace_id' => $referee->workspace_id, 'referrer_customer_id' => $owner->customer_id, 'referee_customer_id' => $referee->id, 'code' => $code, 'status' => 'active']);
            if ($settings->reward_trigger === 'signup') {
                $store = StoreOrderSetting::forWorkspace($referee->workspace_id);
                $reward = $this->reward($settings, $this->rule($owner->customer_id, $referee->workspace_id), 0, $store->precision());
                $transaction = ReferralTransaction::query()->create(['workspace_id' => $referee->workspace_id, 'referral_id' => $referral->id, 'reward_minor' => $reward, 'currency' => $store->currency, 'status' => 'pending']);
                $this->credit($transaction);
            }
            $this->awardSignupMilestone($settings, $referral);

            return $referral;
        });
    }

    /**
     * The referrer's login bonus ladder, how many invited friends have logged in, and the next target, or null when the store has none.
     *
     * @return array{tiers: list<array{count: int, reward: string, reached: bool}>, referred: int, next: array{count: int, reward: string, remaining: int}, repeat_every: int, repeat_reward: string, every: int, reward: string, remaining: int}|null
     */
    public function milestoneProgress(ReferralSetting $settings, Customer $referrer): ?array
    {
        $tiers = $settings->milestoneTiers();
        if (! $settings->enabled || $tiers === []) {
            return null;
        }
        $referred = $this->activeReferralCount($referrer->workspace_id, $referrer->id);
        $last = end($tiers);
        $next = null;
        foreach ($tiers as $tier) {
            if ($tier['count'] > $referred) {
                $next = $tier;
                break;
            }
        }
        $next ??= ['count' => (intdiv($referred, $last['count']) + 1) * $last['count'], 'reward' => $last['reward']];
        $previous = 0;
        foreach ($tiers as $tier) {
            if ($tier['count'] < $next['count']) {
                $previous = $tier['count'];
            }
        }
        if ($referred >= $last['count']) {
            $previous = $next['count'] - $last['count'];
        }
        $remaining = $next['count'] - $referred;

        return [
            'tiers' => array_map(fn (array $tier): array => $tier + ['reached' => $referred >= $tier['count']], $tiers),
            'referred' => $referred,
            'next' => $next + ['remaining' => $remaining],
            'repeat_every' => $last['count'],
            'repeat_reward' => $last['reward'],
            // Older apps read these: the size and reward of the step towards the next target.
            'every' => $next['count'] - $previous,
            'reward' => $next['reward'],
            'remaining' => $remaining,
        ];
    }

    /**
     * Rewards due when a referrer reaches exactly $count invited friends who logged in:
     * each tier pays once at its count, then the last tier pays again at every multiple of its count.
     *
     * @param  list<array{count: int, reward: string}>  $tiers
     */
    public function milestoneRewardAt(array $tiers, int $count): ?string
    {
        if ($tiers === [] || $count < 1) {
            return null;
        }
        foreach ($tiers as $tier) {
            if ($tier['count'] === $count) {
                return $tier['reward'];
            }
        }
        $last = end($tiers);

        return $count > $last['count'] && $count % $last['count'] === 0 ? $last['reward'] : null;
    }

    /**
     * Pay the referrer the login bonus due at their new count of invited friends who logged in.
     * The key holds the count reached, so changing tiers never pays a count twice.
     */
    private function awardSignupMilestone(ReferralSetting $settings, Referral $referral): void
    {
        $tiers = $settings->milestoneTiers();
        if ($tiers === []) {
            return;
        }
        $workspace = $referral->workspace_id;
        $referrer = $referral->referrer_customer_id;
        Customer::query()->where('workspace_id', $workspace)->lockForUpdate()->findOrFail($referrer);
        $count = $this->activeReferralCount($workspace, $referrer);
        $due = $this->milestoneRewardAt($tiers, $count);
        if ($due === null) {
            return;
        }
        $reward = OrderMoney::minor($due, StoreOrderSetting::forWorkspace($workspace)->precision());
        $this->wallet->post($workspace, $referrer, $reward, 'signup_milestone', "milestone:at:{$referrer}:{$count}", $referral, "Bonus: {$count} invited friends logged in");
    }

    private function activeReferralCount(int $workspace, int $referrer): int
    {
        return Referral::query()->where('workspace_id', $workspace)->where('referrer_customer_id', $referrer)->where('status', 'active')->count();
    }

    /**
     * Welcome discount for a referred customer's first order, in minor units.
     */
    public function welcomeDiscount(Customer $customer, int $subtotalMinor, int $precision): int
    {
        $settings = $this->settings($customer->workspace_id);
        if (! $settings->enabled || $settings->referee_discount_type === 'none' || $subtotalMinor < OrderMoney::minor($settings->referee_min_order, $precision)) {
            return 0;
        }
        if (! Referral::query()->where('workspace_id', $customer->workspace_id)->where('referee_customer_id', $customer->id)->exists()) {
            return 0;
        }
        if (Order::query()->where('workspace_id', $customer->workspace_id)->where('contact_id', $customer->contact_id)->where('status', '!=', 'cancelled')->exists()) {
            return 0;
        }
        $discount = $settings->referee_discount_type === 'percent'
            ? intdiv($subtotalMinor * (int) round((float) $settings->referee_discount_value * 100), 10000)
            : OrderMoney::minor($settings->referee_discount_value, $precision);

        return max(0, min($subtotalMinor, $discount));
    }

    /**
     * What a referrer earns for one item of this product at the given price, for the storefront's "Earn" badge.
     * Null when the store doesn't run referral commerce, the program is off or rewards only signups, or the
     * product has no commission of its own and the store's default is a fixed per-order amount.
     *
     * @return array{source: string, type: string, value: string, amount: string}|null
     */
    public function productCommission(Product $product, string $price): ?array
    {
        $workspace = (int) $product->workspace_id;
        if (! StoreFeatures::typeHas($workspace, 'referral')) {
            return null;
        }
        $settings = once(fn (): ReferralSetting => $this->settings($workspace));
        if (! $settings->enabled || $settings->reward_trigger === 'signup') {
            return null;
        }
        $precision = once(fn (): int => StoreOrderSetting::forWorkspace($workspace)->precision());
        $priceMinor = OrderMoney::minor($price, $precision);

        if (in_array($product->referral_commission_type, ['fixed', 'percent'], true) && $product->referral_commission_value !== null) {
            $type = $product->referral_commission_type;
            $value = (string) $product->referral_commission_value;
            $amountMinor = $type === 'fixed' ? OrderMoney::minor($value, $precision) : intdiv($priceMinor * (int) round((float) $value * 100), 10000);

            return ['source' => 'product', 'type' => $type, 'value' => $value, 'amount' => OrderMoney::decimal($amountMinor, $precision)];
        }
        if ($settings->reward_type === 'fixed' || $priceMinor <= 0) {
            return null;
        }

        return [
            'source' => 'store',
            'type' => 'percent',
            'value' => (string) $settings->reward_value,
            'amount' => OrderMoney::decimal($this->reward($settings, null, $priceMinor, $precision), $precision),
        ];
    }

    /**
     * Record a pending referrer reward for an order placed by a referred customer.
     */
    public function orderPlaced(Order $order, Customer $customer): ?ReferralTransaction
    {
        $settings = $this->settings($customer->workspace_id);
        $referral = Referral::query()->where('workspace_id', $customer->workspace_id)->where('referee_customer_id', $customer->id)->where('status', 'active')->first();
        if (! $settings->enabled || $settings->reward_trigger === 'signup' || ! $referral) {
            return null;
        }
        if ($settings->reward_scope === 'first_order' && $referral->transactions()->where('status', '!=', 'cancelled')->exists()) {
            return null;
        }
        $store = StoreOrderSetting::forWorkspace($customer->workspace_id);
        $precision = $store->precision();
        $subtotal = OrderMoney::minor($order->subtotal, $precision);
        $discount = min($subtotal, $this->priceDiscountMinor($order, $precision));
        $amount = $subtotal - $discount;
        $rule = $this->rule($referral->referrer_customer_id, $customer->workspace_id);
        if ($amount < OrderMoney::minor($rule?->min_order_amount ?? $settings->min_order_amount, $precision)) {
            return null;
        }

        $commission = $this->orderCommission($order, $settings, $rule, $subtotal, $discount, $precision);

        return ReferralTransaction::query()->firstOrCreate(['referral_id' => $referral->id, 'order_id' => $order->id], [
            'workspace_id' => $customer->workspace_id,
            'order_amount_minor' => $amount,
            'reward_minor' => $commission['reward_minor'],
            'breakdown' => $commission['breakdown'],
            'currency' => $store->currency,
            'status' => 'pending',
        ]);
    }

    public function orderStatusChanged(Order $order): void
    {
        if ($order->status === 'cancelled') {
            $this->orderVoided($order);
        }
        $shippedAndPaid = $order->status === 'shipped' && $order->payment_state === 'paid' && $this->settings($order->workspace_id)->reward_trigger === 'shipped_order';
        if ($order->status === 'completed' || $shippedAndPaid) {
            ReferralTransaction::query()->where('order_id', $order->id)->where('status', 'pending')->get()->each(fn (ReferralTransaction $t) => $this->credit($t));
        }
    }

    /**
     * Return the reward balance an order used and drop the referrer's pending reward, for a cancelled or deleted order.
     */
    public function orderVoided(Order $order, string $note = 'Order cancelled'): void
    {
        $this->wallet->refundOrderRedemption($order->workspace_id, $order, $note);
        ReferralTransaction::query()->where('order_id', $order->id)->where('status', 'pending')->update(['status' => 'cancelled']);
    }

    /**
     * Bring back the referrer's reward when an order cancelled by an expired payment window is reopened.
     */
    public function orderReopened(Order $order): void
    {
        ReferralTransaction::query()->where('order_id', $order->id)->where('status', 'cancelled')->update(['status' => 'pending']);
    }

    public function credit(ReferralTransaction $transaction): void
    {
        DB::transaction(function () use ($transaction): void {
            $locked = ReferralTransaction::query()->with('referral')->lockForUpdate()->findOrFail($transaction->id);
            if ($locked->status !== 'pending') {
                return;
            }
            if ($locked->reward_minor > 0) {
                $this->wallet->post($locked->workspace_id, $locked->referral->referrer_customer_id, $locked->reward_minor, 'referral_reward', 'referral:'.$locked->id, $locked, 'Referral reward');
            }
            $locked->update(['status' => 'credited', 'credited_at' => now()]);
            RefreshCustomerBadges::dispatch((int) $locked->workspace_id, (int) $locked->referral->referrer_customer_id, null, 'referral')->afterCommit();
        });
    }

    /**
     * Credit target slab bonuses for the period that has just ended.
     */
    public function awardTargetSlabs(?Carbon $now = null): int
    {
        $now ??= now();
        $awarded = 0;
        ReferralTargetSlab::query()->where('active', true)->get()->each(function (ReferralTargetSlab $slab) use ($now, &$awarded): void {
            $settings = $this->settings($slab->workspace_id);
            if (! $settings->enabled) {
                return;
            }
            [$from, $to, $key] = match ($slab->period) {
                'daily' => [$now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay(), $now->copy()->subDay()->format('Y-m-d')],
                'weekly' => [$now->copy()->subWeek()->startOfWeek(), $now->copy()->subWeek()->endOfWeek(), $now->copy()->subWeek()->format('o-\WW')],
                default => [$now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth(), $now->copy()->subMonthNoOverflow()->format('Y-m')],
            };
            $reward = OrderMoney::minor($slab->reward_amount, StoreOrderSetting::forWorkspace($slab->workspace_id)->precision());
            ReferralTransaction::query()
                ->join('commerce_referrals', 'commerce_referrals.id', '=', 'commerce_referral_transactions.referral_id')
                ->where('commerce_referral_transactions.workspace_id', $slab->workspace_id)
                ->where('commerce_referral_transactions.status', 'credited')
                ->whereBetween('commerce_referral_transactions.credited_at', [$from, $to])
                ->groupBy('commerce_referrals.referrer_customer_id')
                ->havingRaw('COUNT(*) >= ?', [$slab->min_referrals])
                ->pluck('commerce_referrals.referrer_customer_id')
                ->each(function (int $customer) use ($slab, $reward, $key, &$awarded): void {
                    $entry = $this->wallet->post($slab->workspace_id, $customer, $reward, 'target_bonus', "slab:{$slab->id}:{$customer}:{$key}", $slab, $slab->name);
                    $awarded += $entry->wasRecentlyCreated ? 1 : 0;
                });
        });

        return $awarded;
    }

    public function rule(int $customer, int $workspace): ?ReferralCustomerRule
    {
        return ReferralCustomerRule::query()->where('workspace_id', $workspace)->where('customer_id', $customer)->where('active', true)->first();
    }

    /**
     * Commission for one order: items whose product has its own commission earn it per item, and the rest of the
     * order earns the default rule (the referrer's own rule, else the store setting). Percentages apply to the
     * amount left after coupon and welcome discounts, spread over the lines by value. The breakdown snapshots the
     * rule behind every amount, so later changes to products or settings never rewrite this earning.
     *
     * @return array{reward_minor: int, breakdown: array{lines: list<array<string, mixed>>, default: array<string, mixed>|null}}
     */
    private function orderCommission(Order $order, ReferralSetting $settings, ?ReferralCustomerRule $rule, int $subtotalMinor, int $discountMinor, int $precision): array
    {
        $items = [];
        $productLinesMinor = 0;
        foreach ($order->items()->with('variant.product:id,referral_commission_type,referral_commission_value')->get() as $item) {
            $product = $item->variant?->product;
            if (! in_array($product?->referral_commission_type, ['fixed', 'percent'], true) || $product->referral_commission_value === null) {
                continue;
            }
            $lineMinor = OrderMoney::minor($item->line_total, $precision);
            $productLinesMinor += $lineMinor;
            $items[] = [$item, $product, $lineMinor];
        }
        $restMinor = max(0, $subtotalMinor - $productLinesMinor);
        $shares = OrderMoney::allocate($discountMinor, [...array_map(fn (array $i): int => $i[2], $items), 'rest' => $restMinor]);

        $lines = [];
        $productRewardMinor = 0;
        foreach ($items as $index => [$item, $product, $lineMinor]) {
            $type = $product->referral_commission_type;
            $netMinor = max(0, $lineMinor - $shares[$index]);
            $quantity = (int) $item->quantity;
            $amountMinor = $type === 'fixed'
                ? OrderMoney::minor($product->referral_commission_value, $precision) * $quantity
                : intdiv($netMinor * (int) round((float) $product->referral_commission_value * 100), 10000);
            $productRewardMinor += $amountMinor;
            $lines[] = [
                'product_id' => $product->id,
                'sku' => $item->sku,
                'name' => $item->product_name,
                'quantity' => $quantity,
                'line_total_minor' => $lineMinor,
                'net_minor' => $netMinor,
                'type' => $type,
                'value' => (string) $product->referral_commission_value,
                'commission_minor' => $amountMinor,
            ];
        }

        $restNetMinor = max(0, $restMinor - $shares['rest']);
        $default = null;
        $defaultRewardMinor = 0;
        if ($restMinor > 0) {
            $defaultRewardMinor = $this->reward($settings, $rule, $restNetMinor, $precision);
            $default = [
                'source' => $rule ? 'referrer_rule' : 'store',
                'type' => $rule?->reward_type ?? $settings->reward_type,
                'value' => (string) ($rule?->reward_value ?? $settings->reward_value),
                'cap' => ($rule ? $rule->reward_cap : $settings->reward_cap) === null ? null : (string) ($rule ? $rule->reward_cap : $settings->reward_cap),
                'base_minor' => $restMinor,
                'net_minor' => $restNetMinor,
                'commission_minor' => $defaultRewardMinor,
            ];
        }

        return [
            'reward_minor' => $productRewardMinor + $defaultRewardMinor,
            'breakdown' => ['lines' => $lines, 'default' => $default],
        ];
    }

    /**
     * Coupon, welcome and customer badge discounts on the order, in minor units. Reward-wallet spend is a way of paying, so it
     * does not lower the referrer's commission.
     */
    private function priceDiscountMinor(Order $order, int $precision): int
    {
        return (int) collect($order->adjustments ?? [])
            ->filter(fn (mixed $a): bool => is_array($a) && in_array($a['type'] ?? null, ['coupon', 'referral_welcome', 'customer_badge'], true))
            ->sum(fn (array $a): int => OrderMoney::minor((string) ($a['amount'] ?? '0'), $precision));
    }

    private function reward(ReferralSetting $settings, ?ReferralCustomerRule $rule, int $orderMinor, int $precision): int
    {
        $type = $rule?->reward_type ?? $settings->reward_type;
        $value = $rule?->reward_value ?? $settings->reward_value;
        $cap = $rule ? $rule->reward_cap : $settings->reward_cap;
        if ($type === 'fixed') {
            return OrderMoney::minor($value, $precision);
        }
        $reward = intdiv($orderMinor * (int) round((float) $value * 100), 10000);

        return $type === 'percent_capped' && $cap !== null ? min($reward, OrderMoney::minor($cap, $precision)) : $reward;
    }
}
