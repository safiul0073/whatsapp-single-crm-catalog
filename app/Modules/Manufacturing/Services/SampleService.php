<?php

namespace App\Modules\Manufacturing\Services;

use App\Models\User;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\Sample;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pre-production samples: requested, priced (optional fee), made, dispatched with photos,
 * then approved or sent back with changes by the customer.
 */
class SampleService
{
    public function __construct(
        private InquiryService $inquiries,
        private ManufacturingNumberService $numbers,
        private MediaService $media,
        private CostingService $costings,
    ) {}

    public function request(Inquiry $inquiry, ?string $notes, string $actorType, ?int $actorId): Sample
    {
        if (in_array($inquiry->status, [Inquiry::CANCELLED, Inquiry::REJECTED], true)) {
            throw ValidationException::withMessages(['sample' => __('This inquiry is closed.')]);
        }
        if ($inquiry->samples()->whereIn('status', Sample::OPEN_STATUSES)->exists()) {
            throw ValidationException::withMessages(['sample' => __('A sample is already in progress for this inquiry.')]);
        }

        return DB::transaction(function () use ($inquiry, $notes, $actorType, $actorId): Sample {
            $sample = $inquiry->samples()->create([
                'number' => $this->numbers->next($inquiry->workspace_id, 'sample'),
                'status' => Sample::REQUESTED,
                'currency' => $inquiry->currency,
                'request_notes' => $notes,
                'requested_by_type' => $actorType,
            ]);
            $this->inquiries->event($inquiry, 'sample_requested', __('Sample :number requested', ['number' => $sample->number]), 'customer', $actorType, $actorId);

            return $sample;
        });
    }

    /**
     * Sets the sample fee. With no fee the sample goes straight into making.
     */
    public function price(Sample $sample, string $fee, ?string $staffNote, User $actor): Sample
    {
        $this->expect($sample, [Sample::REQUESTED, Sample::CHANGES_REQUESTED, Sample::FEE_PENDING]);
        $feeMinor = OrderMoney::minor($fee, $this->costings->precision($sample->inquiry));
        $paid = $sample->confirmedPaidMinor();
        $status = $feeMinor > $paid ? Sample::FEE_PENDING : Sample::IN_PROGRESS;

        return DB::transaction(function () use ($sample, $feeMinor, $staffNote, $actor, $status): Sample {
            $sample->update(['fee_minor' => $feeMinor, 'staff_note' => $staffNote, 'status' => $status]);
            $label = $status === Sample::FEE_PENDING
                ? __('Sample :number fee: :fee :currency. Pay to start the sample.', ['number' => $sample->number, 'fee' => OrderMoney::decimal($feeMinor, $this->costings->precision($sample->inquiry)), 'currency' => $sample->currency])
                : __('Sample :number is being made', ['number' => $sample->number]);
            $this->inquiries->event($sample->inquiry, $status === Sample::FEE_PENDING ? 'sample_fee' : 'sample_in_progress', $label, 'customer', 'staff', $actor->id);

            return $sample;
        });
    }

    /**
     * Starts the sample once its fee is covered (called after a payment is confirmed).
     */
    public function startIfPaid(Sample $sample, ?int $actorId): void
    {
        if ($sample->status === Sample::FEE_PENDING && $sample->confirmedPaidMinor() >= (int) $sample->fee_minor) {
            $sample->update(['status' => Sample::IN_PROGRESS]);
            $this->inquiries->event($sample->inquiry, 'sample_in_progress', __('Sample :number fee received. The sample is being made.', ['number' => $sample->number]), 'customer', 'staff', $actorId);
        }
    }

    /**
     * @param  list<UploadedFile>  $files
     */
    public function dispatch(Sample $sample, ?string $courier, ?string $tracking, array $files, User $actor): Sample
    {
        $this->expect($sample, [Sample::IN_PROGRESS]);

        return DB::transaction(function () use ($sample, $courier, $tracking, $files, $actor): Sample {
            $sample->update(['status' => Sample::DISPATCHED, 'courier' => $courier, 'tracking_number' => $tracking, 'dispatched_at' => now()]);
            $this->media->storeMany($sample->inquiry, 'sample', $sample->id, $files, 'staff', $actor->id);
            $this->inquiries->event($sample->inquiry, 'sample_dispatched', __('Sample :number is ready for your approval', ['number' => $sample->number]), 'customer', 'staff', $actor->id, array_filter(['courier' => $courier, 'tracking' => $tracking]));

            return $sample;
        });
    }

    public function respond(Sample $sample, string $decision, ?string $feedback, int $customerId): Sample
    {
        $this->expect($sample, [Sample::DISPATCHED]);
        $approved = $decision === 'approve';

        return DB::transaction(function () use ($sample, $approved, $feedback, $customerId): Sample {
            $sample->update(['status' => $approved ? Sample::APPROVED : Sample::CHANGES_REQUESTED, 'customer_feedback' => $feedback, 'decided_at' => now()]);
            $this->inquiries->event(
                $sample->inquiry,
                $approved ? 'sample_approved' : 'sample_changes_requested',
                $approved ? __('Sample :number approved', ['number' => $sample->number]) : __('Changes requested on sample :number', ['number' => $sample->number]),
                'customer',
                'customer',
                $customerId,
                array_filter(['note' => $feedback]),
            );

            return $sample;
        });
    }

    public function cancel(Sample $sample, User $actor): Sample
    {
        $this->expect($sample, Sample::OPEN_STATUSES);
        $sample->update(['status' => Sample::CANCELLED]);
        $this->inquiries->event($sample->inquiry, 'sample_cancelled', __('Sample :number cancelled', ['number' => $sample->number]), 'customer', 'staff', $actor->id);

        return $sample;
    }

    /**
     * @param  list<string>  $allowed
     */
    private function expect(Sample $sample, array $allowed): void
    {
        if (! in_array($sample->status, $allowed, true)) {
            throw ValidationException::withMessages(['sample' => __('Sample :number is :status and cannot do that now.', ['number' => $sample->number, 'status' => str_replace('_', ' ', $sample->status)])]);
        }
    }
}
