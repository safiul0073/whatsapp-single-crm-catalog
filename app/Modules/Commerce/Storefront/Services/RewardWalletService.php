<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\ReferralSetting;
use App\Modules\Commerce\Storefront\Models\RewardLedgerEntry;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RewardWalletService
{
    public function balance(int $workspace, int $customer): int
    {
        return (int) RewardLedgerEntry::query()->where('workspace_id', $workspace)->where('customer_id', $customer)->sum('amount_minor');
    }

    /**
     * Append a signed entry to the customer's wallet. Entries with an idempotency key are written once.
     */
    public function post(int $workspace, int $customer, int $amount, string $type, ?string $key = null, ?Model $source = null, ?string $note = null, ?int $by = null): RewardLedgerEntry
    {
        return DB::transaction(function () use ($workspace, $customer, $amount, $type, $key, $source, $note, $by): RewardLedgerEntry {
            Customer::query()->where('workspace_id', $workspace)->lockForUpdate()->findOrFail($customer);
            if ($key && ($existing = RewardLedgerEntry::query()->where('workspace_id', $workspace)->where('idempotency_key', $key)->first())) {
                return $existing;
            }
            $balance = $this->balance($workspace, $customer) + $amount;
            abort_if($balance < 0, 422, 'Insufficient reward balance.');

            return RewardLedgerEntry::query()->create([
                'workspace_id' => $workspace,
                'customer_id' => $customer,
                'amount_minor' => $amount,
                'balance_after_minor' => $balance,
                'currency' => StoreOrderSetting::forWorkspace($workspace)->currency,
                'type' => $type,
                'idempotency_key' => $key,
                'source_type' => $source?->getMorphClass(),
                'source_id' => $source?->getKey(),
                'note' => $note,
                'created_by' => $by,
            ]);
        });
    }

    /**
     * Change a customer's wallet by hand: add to it, deduct from it, or set it to an exact amount.
     * $expected is the balance the owner saw; an exact amount is refused when the balance has moved since.
     *
     * @throws ValidationException when the change is not possible
     */
    public function adjust(int $workspace, int $customer, string $direction, int $amount, string $note, ?int $by = null, ?int $expected = null): RewardLedgerEntry
    {
        return DB::transaction(function () use ($workspace, $customer, $direction, $amount, $note, $by, $expected): RewardLedgerEntry {
            Customer::query()->where('workspace_id', $workspace)->lockForUpdate()->findOrFail($customer);
            $balance = $this->balance($workspace, $customer);
            if ($direction === 'set' && $expected !== null && $expected !== $balance) {
                throw ValidationException::withMessages(['amount' => __('This balance changed while you were editing it. Check the new balance and try again.')]);
            }
            $change = match ($direction) {
                'set' => $amount - $balance,
                'debit' => -$amount,
                default => $amount,
            };
            if ($change === 0) {
                throw ValidationException::withMessages(['amount' => __('This amount does not change the balance.')]);
            }
            if ($balance + $change < 0) {
                throw ValidationException::withMessages(['amount' => __('You cannot deduct more than the current balance.')]);
            }

            return $this->post($workspace, $customer, $change, 'adjustment', null, null, $note, $by);
        });
    }

    /**
     * The wallet amount that may pay for an order of the given payable amount.
     */
    public function redeemable(int $workspace, int $customer, int $payableMinor, int $precision): int
    {
        $settings = ReferralSetting::query()->where('workspace_id', $workspace)->first();
        $balance = $this->balance($workspace, $customer);
        if (! $settings || $balance <= 0 || $balance < OrderMoney::minor($settings->min_spend_balance, $precision)) {
            return 0;
        }

        return max(0, min($balance, intdiv($payableMinor * $settings->max_redeem_percent, 100)));
    }

    /**
     * Give back whatever reward balance the order still holds. Works on the net of all its redeem and refund
     * entries, so an order that is cancelled, reopened and cancelled again is refunded exactly once each time.
     */
    public function refundOrderRedemption(int $workspace, Model $order, string $note = 'Order cancelled'): void
    {
        $entries = $this->redemptionEntries($workspace, $order);
        $held = -(int) $entries->sum('amount_minor');
        if ($held <= 0) {
            return;
        }
        $refunds = $entries->where('type', 'redeem_refund')->count();
        $key = 'redeem-refund:order:'.$order->getKey().($refunds > 0 ? ':'.$refunds : '');
        $this->post($workspace, $entries->first()->customer_id, $held, 'redeem_refund', $key, $order, $note);
    }

    /**
     * Take the reward balance again for a reopened order whose earlier redemption was refunded.
     *
     * @throws ValidationException when the customer no longer has enough balance
     */
    public function redeemOrderAgain(int $workspace, Order $order): void
    {
        $entries = $this->redemptionEntries($workspace, $order);
        if ($entries->isEmpty()) {
            return;
        }
        $precision = $order->moneyPrecision();
        $applied = (int) collect($order->adjustments ?? [])
            ->filter(fn (mixed $a): bool => is_array($a) && ($a['type'] ?? null) === 'reward_wallet')
            ->sum(fn (array $a): int => OrderMoney::minor((string) ($a['amount'] ?? '0'), $precision));
        $needed = $applied + (int) $entries->sum('amount_minor');
        if ($needed <= 0) {
            return;
        }
        $customer = $entries->first()->customer_id;
        Customer::query()->where('workspace_id', $workspace)->lockForUpdate()->findOrFail($customer);
        if ($this->balance($workspace, $customer) < $needed) {
            throw ValidationException::withMessages(['status' => 'The customer no longer has enough reward balance to reopen this order.']);
        }
        $redeems = $entries->where('type', 'redeem')->count();
        $this->post($workspace, $customer, -$needed, 'redeem', 'redeem:order:'.$order->getKey().':'.$redeems, $order, 'Used on reopened order '.$order->number);
    }

    /**
     * @return Collection<int, RewardLedgerEntry>
     */
    private function redemptionEntries(int $workspace, Model $order): Collection
    {
        return RewardLedgerEntry::query()
            ->where('workspace_id', $workspace)
            ->where('source_type', $order->getMorphClass())
            ->where('source_id', $order->getKey())
            ->whereIn('type', ['redeem', 'redeem_refund'])
            ->orderBy('id')
            ->get();
    }
}
