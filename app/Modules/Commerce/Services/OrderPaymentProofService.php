<?php

namespace App\Modules\Commerce\Services;

use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\StoreOrderSetting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Payment proof that staff add to an order: method, transaction ID, amount, note and screenshots. */
class OrderPaymentProofService
{
    public function __construct(protected UnifiedOrderService $orders) {}

    /**
     * @param  array{payment_method_id?: ?string, transaction_id?: ?string, amount?: ?string, note?: ?string, replace_receipts?: bool|string|null, receipts?: list<UploadedFile>|null}  $data
     */
    public function update(Order $order, array $data): void
    {
        $evidence = $order->payment_evidence ?? [];
        $method = filled($data['payment_method_id'] ?? null)
            ? collect(StoreOrderSetting::paymentMethods($order->workspace_id, true))->firstWhere('id', $data['payment_method_id'])
            : ($evidence['method'] ?? null);
        if (filled($data['payment_method_id'] ?? null) && ! $method) {
            throw ValidationException::withMessages(['payment_method_id' => __('Choose an available payment method.')]);
        }
        $existing = collect($evidence['receipts'] ?? [])->values();
        if ($existing->isEmpty() && filled($evidence['receipt_path'] ?? null)) {
            $existing = collect([['path' => $evidence['receipt_path'], 'name' => basename($evidence['receipt_path'])]]);
        }
        $replace = (bool) ($data['replace_receipts'] ?? false);
        $uploads = $data['receipts'] ?? [];
        $kept = $replace && $uploads ? collect() : $existing;
        if ($kept->count() + count($uploads) > 5) {
            throw ValidationException::withMessages(['receipts' => __('An order can keep up to 5 payment screenshots. Replace the current ones instead.')]);
        }
        if ($kept->isEmpty() && ! $uploads && blank($data['transaction_id'] ?? ($evidence['transaction_id'] ?? null))) {
            throw ValidationException::withMessages(['receipts' => __('Add a payment screenshot or a transaction ID.')]);
        }
        $stored = [];
        try {
            foreach ($uploads as $file) {
                $stored[] = ['path' => $file->store('commerce-receipts', 'local'), 'name' => $file->getClientOriginalName()];
            }
            $order->update([
                'payment_state' => $order->payment_state === 'unpaid' ? 'submitted' : $order->payment_state,
                'payment_evidence' => array_merge(collect($evidence)->except('receipt_path')->all(), [
                    'method' => $method,
                    'transaction_id' => $data['transaction_id'] ?? ($evidence['transaction_id'] ?? null),
                    'amount' => $data['amount'] ?? ($evidence['amount'] ?? null),
                    'note' => $data['note'] ?? ($evidence['note'] ?? null),
                    'receipts' => $kept->concat($stored)->values()->all(),
                ]),
            ]);
        } catch (\Throwable $exception) {
            foreach ($stored as $receipt) {
                Storage::disk('local')->delete($receipt['path']);
            }
            throw $exception;
        }
        if ($replace && $uploads) {
            foreach ($existing as $receipt) {
                Storage::disk('local')->delete($receipt['path']);
            }
        }
        $this->orders->event($order, 'payment_evidence_updated', 'Payment proof updated by staff');
    }
}
