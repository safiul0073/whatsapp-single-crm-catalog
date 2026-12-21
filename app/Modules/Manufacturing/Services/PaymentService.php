<?php

namespace App\Modules\Manufacturing\Services;

use App\Models\User;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\ManufacturingOrder;
use App\Modules\Manufacturing\Models\Payment;
use App\Modules\Manufacturing\Models\PaymentRequest;
use App\Modules\Manufacturing\Models\Sample;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Manual, proof-based payments for samples and the order's advance and balance, using the
 * store's own payment methods. Staff confirm or reject each one, and can ask for an exact amount.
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
     * Everything the staff payments card needs besides the payments themselves.
     *
     * @return array{dues: array<string, array{amount_minor: int, sample_id?: int}>, requestable: array<string, int>, canRequest: bool, paymentRequests: list<array{request: PaymentRequest, state: string}>, paymentServices: list<array<string, mixed>>}
     */
    public function panel(Inquiry $inquiry): array
    {
        $dues = $this->dues($inquiry);
        $requests = $inquiry->paymentRequests()->with(['payment', 'requester:id,name,first_name,last_name'])->get();

        return [
            'dues' => $dues,
            'requestable' => $this->requestable($inquiry, $dues),
            'canRequest' => $this->acceptsRequests($inquiry),
            'paymentRequests' => $requests->map(fn (PaymentRequest $request): array => ['request' => $request, 'state' => $this->requestState($request, $inquiry, $dues)])->all(),
            'paymentServices' => StoreOrderSetting::paymentMethods($inquiry->workspace_id, true),
        ];
    }

    /**
     * Requests the customer can pay right now, newest first.
     *
     * @param  array<string, array{amount_minor: int, sample_id?: int}>  $dues
     * @return Collection<int, PaymentRequest>
     */
    public function openRequests(Inquiry $inquiry, array $dues): Collection
    {
        return $inquiry->paymentRequests()->with('payment')->get()
            ->filter(fn (PaymentRequest $request): bool => $this->requestState($request, $inquiry, $dues) === PaymentRequest::OPEN)->values();
    }

    /**
     * @param  array<string, array{amount_minor: int, sample_id?: int}>  $dues
     */
    public function requestState(PaymentRequest $request, Inquiry $inquiry, array $dues): string
    {
        $payment = $request->payment;
        if ($payment?->status === Payment::CONFIRMED) {
            return PaymentRequest::PAID;
        }
        if ($payment?->status === Payment::SUBMITTED) {
            return PaymentRequest::SUBMITTED;
        }
        if ($request->cancelled_at || ! $this->acceptsRequests($inquiry)) {
            return PaymentRequest::CANCELLED;
        }
        if ($request->purpose === Payment::EXTRA) {
            return PaymentRequest::OPEN;
        }
        $due = $dues[$request->purpose] ?? null;

        return $due && $due['amount_minor'] >= (int) $request->amount_minor && ($due['sample_id'] ?? null) === $request->sample_id
            ? PaymentRequest::OPEN
            : PaymentRequest::OUTDATED;
    }

    /**
     * Ask the customer for an exact amount. The event tells them by email and WhatsApp.
     *
     * @param  array{purpose: string, amount: string|int|float, note?: string|null, due_date?: string|null, method_ids: list<string>}  $data
     */
    public function request(Inquiry $inquiry, array $data, User $actor): PaymentRequest
    {
        if (! $this->acceptsRequests($inquiry)) {
            throw ValidationException::withMessages(['payment' => __('This inquiry is closed, so no payment can be requested.')]);
        }
        $services = collect(StoreOrderSetting::paymentMethods($inquiry->workspace_id, true))->pluck('id')->map(fn ($id): string => (string) $id);
        $chosen = $services->intersect($data['method_ids'])->values();
        if ($chosen->isEmpty()) {
            throw ValidationException::withMessages(['method_ids' => __('Choose at least one active payment service.')]);
        }
        $precision = $this->costings->precision($inquiry);
        $amount = OrderMoney::minor((string) $data['amount'], $precision);
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => __('Enter an amount above zero.')]);
        }

        return DB::transaction(function () use ($inquiry, $data, $actor, $services, $chosen, $precision, $amount): PaymentRequest {
            // One request at a time per inquiry, so two cannot ask for the same money.
            Inquiry::query()->whereKey($inquiry->id)->lockForUpdate()->first();
            $dues = $this->dues($inquiry);
            if ($data['purpose'] !== Payment::EXTRA) {
                $left = $this->requestable($inquiry, $dues)[$data['purpose']] ?? 0;
                if ($left <= 0) {
                    throw ValidationException::withMessages(['purpose' => __('Nothing more can be requested for this. It is paid or already requested.')]);
                }
                if ($amount > $left) {
                    throw ValidationException::withMessages(['amount' => __('Enter an amount up to :due.', ['due' => OrderMoney::decimal($left, $precision)])]);
                }
            }
            $request = $inquiry->paymentRequests()->create([
                'workspace_id' => $inquiry->workspace_id,
                'sample_id' => $dues[$data['purpose']]['sample_id'] ?? null,
                'purpose' => $data['purpose'],
                'amount_minor' => $amount,
                'currency' => $inquiry->currency,
                'note' => $data['note'] ?? null,
                'due_date' => $data['due_date'] ?? null,
                'method_ids' => $chosen->count() === $services->count() ? null : $chosen->all(),
                'requested_by' => $actor->id,
            ]);
            $label = $request->due_date
                ? __('Please pay :amount :currency by :date (:purpose)', ['amount' => OrderMoney::decimal($amount, $precision), 'currency' => $inquiry->currency, 'date' => $request->due_date->format('d M Y'), 'purpose' => Payment::purposeLabel($request->purpose)])
                : __('Please pay :amount :currency (:purpose)', ['amount' => OrderMoney::decimal($amount, $precision), 'currency' => $inquiry->currency, 'purpose' => Payment::purposeLabel($request->purpose)]);
            $this->inquiries->event($inquiry, 'payment_requested', Str::limit($label.($request->note ? ': '.$request->note : ''), 250), 'customer', 'staff', $actor->id, ['payment_request_id' => $request->id]);

            return $request;
        });
    }

    public function cancelRequest(PaymentRequest $request, User $actor): PaymentRequest
    {
        return DB::transaction(function () use ($request, $actor): PaymentRequest {
            $request = PaymentRequest::query()->with(['payment', 'inquiry'])->lockForUpdate()->findOrFail($request->id);
            if ($request->cancelled_at || in_array($request->payment?->status, [Payment::SUBMITTED, Payment::CONFIRMED], true)) {
                throw ValidationException::withMessages(['payment' => __('This request is already paid, being checked or cancelled.')]);
            }
            $request->update(['cancelled_at' => now()]);
            $this->inquiries->event($request->inquiry, 'payment_request_cancelled', __('The request to pay :amount :currency was cancelled. Please do not pay it.', ['amount' => OrderMoney::decimal((int) $request->amount_minor, $this->costings->precision($request->inquiry)), 'currency' => $request->currency]), 'customer', 'staff', $actor->id);

            return $request;
        });
    }

    /**
     * With request_id the purpose and amount come from the request, never from the form.
     *
     * @param  array{purpose?: string|null, amount?: string|int|float|null, request_id?: int|string|null, method?: string|null, reference?: string|null, note?: string|null}  $data
     */
    public function submit(Inquiry $inquiry, array $data, ?UploadedFile $proof, string $submissionReference, string $actorType, ?int $actorId): Payment
    {
        $existing = Payment::query()->where('workspace_id', $inquiry->workspace_id)->where('submission_reference', $submissionReference)->first();
        if ($existing) {
            return $existing;
        }
        $precision = $this->costings->precision($inquiry);
        $dues = $this->dues($inquiry);
        $request = null;
        if (! empty($data['request_id'])) {
            $request = $inquiry->paymentRequests()->with('payment')->find($data['request_id']);
            $this->expectOpen($request, $inquiry, $dues);
            $data['purpose'] = $request->purpose;
            $due = ['amount_minor' => (int) $request->amount_minor, 'sample_id' => $request->sample_id];
            $amount = $due['amount_minor'];
        } else {
            $due = $dues[$data['purpose']] ?? null;
            if (! $due) {
                throw ValidationException::withMessages(['purpose' => __('Nothing is due for this payment right now.')]);
            }
            $amount = OrderMoney::minor((string) $data['amount'], $precision);
            if ($amount <= 0 || $amount > $due['amount_minor']) {
                throw ValidationException::withMessages(['amount' => __('Enter an amount up to :due.', ['due' => OrderMoney::decimal($due['amount_minor'], $precision)])]);
            }
        }
        if ($actorType === 'customer' && ! $proof) {
            throw ValidationException::withMessages(['proof' => __('Upload a screenshot or receipt of your payment.')]);
        }

        return DB::transaction(function () use ($inquiry, $data, $proof, $submissionReference, $actorType, $actorId, $amount, $due, $dues, $precision, $request): Payment {
            if ($request) {
                $request = PaymentRequest::query()->with('payment')->lockForUpdate()->find($request->id);
                $this->expectOpen($request, $inquiry, $dues);
            }
            $payment = $inquiry->payments()->create([
                'workspace_id' => $inquiry->workspace_id,
                'order_id' => in_array($data['purpose'], ['sample', Payment::EXTRA], true) ? null : $inquiry->order?->id,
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
            $request?->update(['payment_id' => $payment->id]);
            if ($proof) {
                $this->media->store($inquiry, 'payment', $payment->id, $proof, $actorType, $actorId);
            }
            $this->inquiries->event($inquiry, 'payment_submitted', __(':purpose of :amount :currency submitted for review', ['purpose' => Payment::purposeLabel($payment->purpose), 'amount' => OrderMoney::decimal($amount, $precision), 'currency' => $inquiry->currency]), 'customer', $actorType, $actorId);

            return $payment;
        });
    }

    public function confirm(Payment $payment, User $actor, ?string $note = null): Payment
    {
        $this->expectSubmitted($payment);

        return DB::transaction(function () use ($payment, $actor, $note): Payment {
            $payment->update(['status' => Payment::CONFIRMED, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'staff_note' => $note ?? $payment->staff_note]);
            $precision = $this->costings->precision($payment->inquiry);
            $this->inquiries->event($payment->inquiry, 'payment_confirmed', __(':purpose of :amount :currency received', ['purpose' => Payment::purposeLabel($payment->purpose), 'amount' => OrderMoney::decimal((int) $payment->amount_minor, $precision), 'currency' => $payment->currency]), 'customer', 'staff', $actor->id);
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

    /**
     * What is due per purpose and not asked for yet, in minor units.
     *
     * @param  array<string, array{amount_minor: int, sample_id?: int}>  $dues
     * @return array<string, int>
     */
    private function requestable(Inquiry $inquiry, array $dues): array
    {
        $asked = $this->openRequests($inquiry, $dues)->groupBy('purpose');

        return collect($dues)->map(fn (array $due, string $purpose): int => $due['amount_minor'] - (int) $asked->get($purpose, collect())->sum('amount_minor'))
            ->filter(fn (int $left): bool => $left > 0)->all();
    }

    private function acceptsRequests(Inquiry $inquiry): bool
    {
        return ! in_array($inquiry->status, [Inquiry::CANCELLED, Inquiry::REJECTED], true) && $inquiry->order?->status !== ManufacturingOrder::CANCELLED;
    }

    /**
     * @param  array<string, array{amount_minor: int, sample_id?: int}>  $dues
     */
    private function expectOpen(?PaymentRequest $request, Inquiry $inquiry, array $dues): void
    {
        if (! $request || $this->requestState($request, $inquiry, $dues) !== PaymentRequest::OPEN) {
            throw ValidationException::withMessages(['request_id' => __('This payment request is no longer open. Refresh the page to see what is due.')]);
        }
    }

    private function expectSubmitted(Payment $payment): void
    {
        if ($payment->status !== Payment::SUBMITTED) {
            throw ValidationException::withMessages(['payment' => __('This payment was already reviewed.')]);
        }
    }
}
