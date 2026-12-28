<?php

namespace App\Modules\Commerce\Services;

use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\PaymentReceiver;
use App\Modules\Commerce\Models\ReceiverAccount;
use App\Modules\Commerce\Models\ReceiverEntry;
use App\Modules\Commerce\Models\ReceiverSettlement;
use App\Modules\Commerce\Models\StoreOrderSetting;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tracks how much each payment receiver has collected from customers and how much they have handed over to the owner.
 * A receiver's balance is confirmed entries minus every settlement they have recorded.
 */
class ReceiverLedgerService
{
    /**
     * Records (or resets) the ledger entry for an order whose customer just uploaded payment evidence.
     * The receiver comes from the account name the customer typed; no single match leaves it for the owner to assign.
     *
     * @param  array<string, mixed>  $method
     *                                        Older app versions send no receiver name or amount; the entry then waits for the owner with the order total.
     * @param  array{receiver_name?: ?string, amount?: ?string, transaction_id?: ?string}  $evidence
     */
    public function recordEvidence(Order $order, array $method, array $evidence): ReceiverEntry
    {
        $precision = StoreOrderSetting::forWorkspace($order->workspace_id)->precision();
        $receiverName = trim((string) ($evidence['receiver_name'] ?? ''));

        return ReceiverEntry::query()->updateOrCreate(['order_id' => $order->id], [
            'workspace_id' => $order->workspace_id,
            'receiver_id' => $this->matchReceiver($order->workspace_id, $receiverName)?->id,
            'receiver_name' => $receiverName !== '' ? $receiverName : null,
            'payment_method_id' => (string) $method['id'],
            'payment_method_name' => (string) ($method['name'] ?? $method['id']),
            'amount_minor' => OrderMoney::minor(filled($evidence['amount'] ?? null) ? $evidence['amount'] : $order->total, $precision),
            'currency' => (string) $order->currency,
            'transaction_id' => $evidence['transaction_id'] ?? null,
            'status' => 'pending',
            'decided_by_type' => null,
            'decided_by_id' => null,
            'decided_at' => null,
            'note' => null,
        ]);
    }

    /**
     * The one active receiver whose active account name matches, ignoring case, spacing and punctuation.
     */
    public function matchReceiver(int $workspaceId, string $typedName): ?PaymentReceiver
    {
        $name = ReceiverAccount::normalize($typedName);
        if ($name === '') {
            return null;
        }
        $receiverIds = ReceiverAccount::query()->where('workspace_id', $workspaceId)->where('active', true)->where('normalized_name', $name)
            ->whereHas('receiver', fn ($q) => $q->where('active', true))->distinct()->pluck('receiver_id');

        return $receiverIds->count() === 1 ? PaymentReceiver::query()->find($receiverIds->first()) : null;
    }

    /**
     * Customer payments, newest first.
     *
     * @param  array{receiver?: ?int, status?: ?string, from?: ?CarbonInterface, to?: ?CarbonInterface}  $filters
     */
    public function entries(int $workspaceId, array $filters): Builder
    {
        $status = $filters['status'] ?? null;

        return ReceiverEntry::query()->where('workspace_id', $workspaceId)->with(['receiver:id,name', 'order:id,number,total'])
            ->when($filters['receiver'] ?? null, fn (Builder $q, int $id) => $q->where('receiver_id', $id))
            ->when($status === 'unassigned', fn (Builder $q) => $q->whereNull('receiver_id')->where('status', 'pending'))
            ->when(in_array($status, ReceiverEntry::STATUSES, true), fn (Builder $q) => $q->where('status', $status))
            ->when($filters['from'] ?? null, fn (Builder $q, CarbonInterface $day) => $q->where('created_at', '>=', $day->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn (Builder $q, CarbonInterface $day) => $q->where('created_at', '<=', $day->endOfDay()->utc()))
            ->latest('id');
    }

    /**
     * An empty password keeps the old one. A new password, or switching the receiver off, signs them out everywhere.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateReceiver(PaymentReceiver $receiver, array $data): void
    {
        $hasNewPassword = filled($data['password'] ?? null);
        if (! $hasNewPassword) {
            unset($data['password']);
        }
        if ($hasNewPassword || ! $data['active']) {
            $receiver->tokens()->delete();
        }
        $receiver->update($data);
    }

    public function removeReceiver(PaymentReceiver $receiver): void
    {
        abort_if($receiver->entries()->exists() || $receiver->settlements()->exists(), 422, __('This receiver has ledger history. Deactivate them instead.'));
        $receiver->tokens()->delete();
        $receiver->delete();
    }

    public function assign(ReceiverEntry $entry, PaymentReceiver $receiver): ReceiverEntry
    {
        abort_unless($receiver->workspace_id === $entry->workspace_id, 404);
        abort_unless($entry->status === 'pending', 422, 'Only pending payments can be moved to another receiver.');
        $entry->update(['receiver_id' => $receiver->id]);

        return $entry;
    }

    public function decide(ReceiverEntry $entry, string $status, string $actorType, int $actorId, ?string $note = null): ReceiverEntry
    {
        abort_if($status === 'confirmed' && $entry->receiver_id === null, 422, 'Assign a receiver before confirming this payment.');
        abort_unless(in_array($status, ['confirmed', 'rejected'], true), 422, 'Choose confirm or reject.');

        return DB::transaction(function () use ($entry, $status, $actorType, $actorId, $note): ReceiverEntry {
            $entry = ReceiverEntry::query()->lockForUpdate()->findOrFail($entry->id);
            $entry->update(['status' => $status, 'decided_by_type' => $actorType, 'decided_by_id' => $actorId, 'decided_at' => now(), 'note' => $note]);

            return $entry;
        });
    }

    /**
     * @param  array{amount: string, method: string, reference?: ?string, note?: ?string}  $data
     */
    public function settle(PaymentReceiver $receiver, array $data, ?UploadedFile $proof): ReceiverSettlement
    {
        $store = StoreOrderSetting::forWorkspace($receiver->workspace_id);
        $amount = OrderMoney::minor($data['amount'], $store->precision());
        abort_if($amount <= 0, 422, 'Enter an amount above zero.');

        return DB::transaction(function () use ($receiver, $data, $proof, $amount, $store): ReceiverSettlement {
            PaymentReceiver::query()->lockForUpdate()->findOrFail($receiver->id);
            abort_if($amount > $this->summary($receiver->workspace_id, $receiver->id)['balance_minor'], 422, 'The amount is more than your confirmed balance.');

            return ReceiverSettlement::query()->create([
                'workspace_id' => $receiver->workspace_id,
                'receiver_id' => $receiver->id,
                'amount_minor' => $amount,
                'currency' => $store->currency,
                'method' => $data['method'],
                'reference' => $data['reference'] ?? null,
                'note' => $data['note'] ?? null,
                'proof_path' => $proof?->store('commerce-receiver-settlements/'.$receiver->workspace_id, 'local'),
                'status' => 'sent',
            ]);
        });
    }

    public function markReceived(ReceiverSettlement $settlement, int $userId): ReceiverSettlement
    {
        $settlement->update(['status' => 'received', 'received_by' => $userId, 'received_at' => now()]);

        return $settlement;
    }

    /**
     * @return array{pending_minor: int, confirmed_minor: int, settled_minor: int, in_transit_minor: int, balance_minor: int, pending_count: int, unassigned_count: int}
     */
    public function summary(int $workspaceId, ?int $receiverId = null): array
    {
        $entries = ReceiverEntry::query()->where('workspace_id', $workspaceId)->when($receiverId, fn ($q) => $q->where('receiver_id', $receiverId))
            ->selectRaw('status, COUNT(*) as entries, SUM(amount_minor) as amount_minor')->groupBy('status')->get()->keyBy('status');
        $settlements = ReceiverSettlement::query()->where('workspace_id', $workspaceId)->when($receiverId, fn ($q) => $q->where('receiver_id', $receiverId))
            ->selectRaw('status, SUM(amount_minor) as amount_minor')->groupBy('status')->get()->keyBy('status');
        $confirmed = (int) ($entries->get('confirmed')->amount_minor ?? 0);
        $settled = (int) $settlements->sum('amount_minor');

        return [
            'pending_minor' => (int) ($entries->get('pending')->amount_minor ?? 0),
            'pending_count' => (int) ($entries->get('pending')->entries ?? 0),
            'confirmed_minor' => $confirmed,
            'settled_minor' => $settled,
            'in_transit_minor' => (int) ($settlements->get('sent')->amount_minor ?? 0),
            'balance_minor' => $confirmed - $settled,
            'unassigned_count' => $receiverId ? 0 : ReceiverEntry::query()->where('workspace_id', $workspaceId)->whereNull('receiver_id')->where('status', 'pending')->count(),
        ];
    }

    /**
     * Totals per receiver for the owner's overview.
     *
     * @return Collection<int, array{receiver: PaymentReceiver, summary: array<string, int>}>
     */
    public function perReceiver(int $workspaceId): Collection
    {
        return PaymentReceiver::query()->where('workspace_id', $workspaceId)->with('accounts')->orderBy('name')->get()
            ->map(fn (PaymentReceiver $receiver): array => ['receiver' => $receiver, 'summary' => $this->summary($workspaceId, $receiver->id)]);
    }

    /**
     * Confirmed amounts per payment service.
     *
     * @return Collection<int, object>
     */
    public function perService(int $workspaceId): Collection
    {
        return ReceiverEntry::query()->where('workspace_id', $workspaceId)
            ->selectRaw('payment_method_name, status, COUNT(*) as entries, SUM(amount_minor) as amount_minor')
            ->groupBy('payment_method_name', 'status')->orderBy('payment_method_name')->get();
    }
}
