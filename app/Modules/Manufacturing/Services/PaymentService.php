<?php

namespace App\Modules\Manufacturing\Services;

use App\Models\User;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\ManufacturingOrder;
use App\Modules\Manufacturing\Models\Payment;
use App\Modules\Manufacturing\Models\Sample;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Manual, proof-based payments for samples and the order's advance and balance, using the
 * store's own payment methods. Staff confirm or reject each one.
 */
class PaymentService
{
    public function __construct(
        private InquiryService $inquiries,
        private ManufacturingOrderService $orders,
        private SampleService $samples,
        private MediaService $media,
        private CostingService $costings,
    ) {}

    /**
     * What the customer can pay now: purpose => amount due in minor units.
     *
     * @return array<string, array{amount_minor: int, sample_id?: int}>
     */
    public function dues(Inquiry $inquiry): array
    {
        $dues = [];
        $order = $inquiry->order;
        if ($order && ! in_array($order->status, [ManufacturingOrder::CANCELLED], true)) {
            $pending = (int) $order->payments()->where('status', Payment::SUBMITTED)->sum('amount_minor');
            if ($order->advanceDueMinor() - $pending > 0) {
                $dues['advance'] = ['amount_minor' => $order->advanceDueMinor() - $pending];
            } elseif ($order->balanceMinor() - $pending > 0) {
                $dues['balance'] = ['amount_minor' => $order->balanceMinor() - $pending];
            }
        }
        $sample = $inquiry->samples()->where('status', Sample::FEE_PENDING)->first();
        if ($sample) {
            $pending = (int) $sample->payments()->whereIn('status', [Payment::SUBMITTED, Payment::CONFIRMED])->sum('amount_minor');
            if ((int) $sample->fee_minor - $pending > 0) {
                $dues['sample'] = ['amount_minor' => (int) $sample->fee_minor - $pending, 'sample_id' => $sample->id];
            }
        }

        return $dues;
    }

    /**
     * @param  array{purpose: string, amount: string|int|float, method?: string|null, reference?: string|null, note?: string|null}  $data
     */
    public function submit(Inquiry $inquiry, array $data, ?UploadedFile $proof, string $submissionReference, string $actorType, ?int $actorId): Payment
    {
        $existing = Payment::query()->where('workspace_id', $inquiry->workspace_id)->where('submission_reference', $submissionReference)->first();
        if ($existing) {
            return $existing;
        }
        $due = $this->dues($inquiry)[$data['purpose']] ?? null;
        if (! $due) {
            throw ValidationException::withMessages(['purpose' => __('Nothing is due for this payment right now.')]);
        }
        $precision = $this->costings->precision($inquiry);
        $amount = OrderMoney::minor((string) $data['amount'], $precision);
        if ($amount <= 0 || $amount > $due['amount_minor']) {
            throw ValidationException::withMessages(['amount' => __('Enter an amount up to :due.', ['due' => OrderMoney::decimal($due['amount_minor'], $precision)])]);
        }
        if ($actorType === 'customer' && ! $proof) {
            throw ValidationException::withMessages(['proof' => __('Upload a screenshot or receipt of your payment.')]);
        }

        return DB::transaction(function () use ($inquiry, $data, $proof, $submissionReference, $actorType, $actorId, $amount, $due, $precision): Payment {
            $payment = $inquiry->payments()->create([
                'workspace_id' => $inquiry->workspace_id,
                'order_id' => $data['purpose'] === 'sample' ? null : $inquiry->order?->id,
                'sample_id' => $due['sample_id'] ?? null,
                'purpose' => $data['purpose'],
                'amount_minor' => $amount,
                'currency' => $inquiry->currency,
                'method' => $data['method'] ?? null,
                'reference' => $data['reference'] ?? null,
                'customer_note' => $actorType === 'customer' ? ($data['note'] ?? null) : null,
                'staff_note' => $actorType === 'staff' ? ($data['note'] ?? null) : null,
                'submitted_by_type' => $actorType,
                'submission_reference' => $submissionReference,
                'status' => Payment::SUBMITTED,
            ]);
            if ($proof) {
                $this->media->store($inquiry, 'payment', $payment->id, $proof, $actorType, $actorId);
            }
            $this->inquiries->event($inquiry, 'payment_submitted', __(':purpose payment of :amount :currency submitted for review', ['purpose' => ucfirst($payment->purpose), 'amount' => OrderMoney::decimal($amount, $precision), 'currency' => $inquiry->currency]), 'customer', $actorType, $actorId);

            return $payment;
        });
    }

    public function confirm(Payment $payment, User $actor, ?string $note = null): Payment
    {
        $this->expectSubmitted($payment);

        return DB::transaction(function () use ($payment, $actor, $note): Payment {
            $payment->update(['status' => Payment::CONFIRMED, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'staff_note' => $note ?? $payment->staff_note]);
            $precision = $this->costings->precision($payment->inquiry);
            $this->inquiries->event($payment->inquiry, 'payment_confirmed', __(':purpose payment of :amount :currency received', ['purpose' => ucfirst($payment->purpose), 'amount' => OrderMoney::decimal((int) $payment->amount_minor, $precision), 'currency' => $payment->currency]), 'customer', 'staff', $actor->id);
            if ($payment->order) {
                $this->orders->refreshPayments($payment->order, $actor->id);
            }
            if ($payment->sample) {
                $this->samples->startIfPaid($payment->sample, $actor->id);
            }

            return $payment;
        });
    }

    public function reject(Payment $payment, User $actor, string $reason): Payment
    {
        $this->expectSubmitted($payment);
        $payment->update(['status' => Payment::REJECTED, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'staff_note' => $reason]);
        $this->inquiries->event($payment->inquiry, 'payment_rejected', __('A payment could not be verified: :reason', ['reason' => $reason]), 'customer', 'staff', $actor->id);

        return $payment;
    }

    private function expectSubmitted(Payment $payment): void
    {
        if ($payment->status !== Payment::SUBMITTED) {
            throw ValidationException::withMessages(['payment' => __('This payment was already reviewed.')]);
        }
    }
}
