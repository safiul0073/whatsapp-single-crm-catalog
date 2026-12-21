<?php

namespace App\Modules\Manufacturing\Services;

use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\ManufacturingOrder;
use App\Modules\Manufacturing\Models\Payment;
use App\Modules\Manufacturing\Models\Quotation;
use App\Modules\Manufacturing\Models\Sample;

/**
 * Read-only helpers for the staff inquiry page: where the inquiry stands, what to do next
 * and the customer's notes split into the parts the storefront form composed them from.
 */
class InquiryOverviewService
{
    /** Same names and shades as the storefront colour picker. */
    private const SWATCHES = [
        'black' => '#171717', 'white' => '#ffffff', 'navy' => '#1e3a5f', 'heather grey' => '#9ca3af',
        'charcoal' => '#374151', 'olive' => '#556b2f', 'sand' => '#d6c6b2', 'maroon' => '#6b1d2f',
    ];

    private const NOTES_HEADING = "Production details\n";

    /**
     * @return list<string>
     */
    public function steps(): array
    {
        return [__('Inquiry'), __('Quotation'), __('Order'), __('Production'), __('Delivery')];
    }

    /**
     * Index of the step in hand; the number of steps once everything is delivered.
     */
    public function currentStep(Inquiry $inquiry): int
    {
        return match ($inquiry->order?->status) {
            null => $inquiry->status === Inquiry::ACCEPTED ? 2 : 1,
            ManufacturingOrder::DELIVERED => count($this->steps()),
            ManufacturingOrder::READY_TO_SHIP, ManufacturingOrder::SHIPPED => 4,
            ManufacturingOrder::IN_PRODUCTION => 3,
            default => 2,
        };
    }

    /**
     * The single most useful thing for staff to do now. Expects order, payments, samples
     * and quotations to be loaded.
     *
     * @return array{tone: string, title: string, text: string, label: string|null, href: string|null}
     */
    public function nextStep(Inquiry $inquiry, bool $hasCosting, bool $canSeeCosting): array
    {
        $say = fn (string $tone, string $title, string $text, ?string $label = null, ?string $href = null): array => compact('tone', 'title', 'text', 'label', 'href');
        $order = $inquiry->order;

        if ($inquiry->status === Inquiry::CANCELLED || $order?->status === ManufacturingOrder::CANCELLED) {
            return $say('closed', __('This inquiry was cancelled'), __('Nothing more to do here.'));
        }
        if ($inquiry->payments->contains('status', Payment::SUBMITTED)) {
            return $say('action', __('Check a payment'), __('The customer sent a payment. Confirm it once the money has arrived.'), __('Check payment'), '#payments');
        }
        if ($order) {
            $link = route('user.manufacturing.orders.show', $order);

            return match ($order->status) {
                ManufacturingOrder::DELIVERED => $say('done', __('Order delivered'), __('Everything on this inquiry is complete.'), __('Open order'), $link),
                ManufacturingOrder::SHIPPED => $say('waiting', __('On the way to the customer'), __('Mark the order delivered when it arrives.'), __('Open order'), $link),
                ManufacturingOrder::READY_TO_SHIP => $say('action', __('Ship the order'), __('Add the carrier and tracking number when it leaves the factory.'), __('Open order'), $link),
                ManufacturingOrder::IN_PRODUCTION => $say('action', __('In production'), __('Keep the production stages up to date. The customer follows them.'), __('Open production'), $link),
                default => $say('waiting', __('Waiting for the advance payment'), __('Production starts once the advance is confirmed.'), __('Open order'), $link),
            };
        }
        if ($inquiry->status === Inquiry::REJECTED) {
            return $say('closed', __('The customer declined the quotation'), __('You can still send a new quotation if they change their mind.'), __('New quotation'), '#quotation');
        }

        $sample = $inquiry->samples->sortByDesc('id')->first();
        $sampleStep = match ($sample?->status) {
            Sample::REQUESTED => $say('action', __('Set the sample fee'), __('The customer is waiting for sample :number.', ['number' => $sample->number]), __('Open samples'), '#samples'),
            Sample::CHANGES_REQUESTED => $say('action', __('Rework the sample'), __('The customer asked for changes to sample :number.', ['number' => $sample->number]), __('Open samples'), '#samples'),
            Sample::IN_PROGRESS => $say('action', __('Finish and send the sample'), __('Sample :number is being made.', ['number' => $sample->number]), __('Open samples'), '#samples'),
            default => null,
        };
        if ($sampleStep) {
            return $sampleStep;
        }
        if ($inquiry->quotations->contains('status', Quotation::DRAFT)) {
            return $say('action', __('Send the draft quotation'), __('A draft is saved. Check it, then send it to the customer.'), __('Open draft'), '#quotation');
        }
        if ($inquiry->status === Inquiry::REVISION_REQUESTED) {
            return $say('action', __('Revise the quotation'), __('The customer asked for changes. Read their note and send a new version.'), __('Revise quotation'), '#quotation');
        }
        if ($inquiry->status === Inquiry::QUOTED) {
            return $inquiry->quotations->contains(fn (Quotation $quotation): bool => $quotation->awaitsCustomer())
                ? $say('waiting', __('Waiting for the customer'), __('The quotation is with the customer. You can follow up with a message.'), __('Write a message'), route('user.manufacturing.inquiries.messages.index', $inquiry))
                : $say('action', __('The quotation has expired'), __('Send a new version with a later validity date.'), __('New quotation'), '#quotation');
        }
        if ($inquiry->status === Inquiry::ACCEPTED) {
            return $say('waiting', __('Quotation accepted'), __('The order is being prepared.'));
        }
        if ($canSeeCosting && ! $hasCosting) {
            return $inquiry->fabricPlan
                ? $say('action', __('Work out the cost'), __('The fabric is ready. Add making, printing and other costs, then your profit.'), __('Open costing'), '#costing')
                : $say('action', __('Work out the cost'), __('Start with the fabric: it is already filled in for you to check.'), __('Check the fabric'), '#fabric');
        }

        return $say('action', __('Prepare the quotation'), __('Set the price and lead time, then send it to the customer.'), __('Write quotation'), '#quotation');
    }

    /**
     * The storefront form stores its production choices and ready-made requests inside the
     * notes text. This splits them out again; anything else stays as the customer's own words.
     *
     * @return array{specs: list<array{label: string, value: string}>, requests: list<string>, text: string}
     */
    public function parseNotes(?string $notes): array
    {
        $body = trim(str_replace(["\r\n", "\r"], "\n", (string) $notes));
        $specs = [];
        if (str_starts_with($body, self::NOTES_HEADING)) {
            [$block, $rest] = array_pad(explode("\n\n", substr($body, strlen(self::NOTES_HEADING)), 2), 2, '');
            $rows = array_map(fn (string $line): ?array => preg_match('/^([^:]+): (.+)$/', $line, $match) ? ['label' => $match[1], 'value' => $match[2]] : null, explode("\n", $block));
            if (! in_array(null, $rows, true)) {
                $specs = $rows;
                $body = trim($rest);
            }
        }

        $requests = [];
        $lines = [];
        foreach (explode("\n", $body) as $line) {
            if (preg_match('/^\s*•\s*(.+)$/u', $line, $match)) {
                $requests[] = trim($match[1]);
            } else {
                $lines[] = $line;
            }
        }

        return ['specs' => $specs, 'requests' => $requests, 'text' => trim(implode("\n", $lines))];
    }

    public function swatch(string $color): ?string
    {
        $name = mb_strtolower(trim($color));
        if (preg_match('/#(?:[0-9a-f]{6}|[0-9a-f]{3})\b/', $name, $match)) {
            return $match[0];
        }

        return self::SWATCHES[$name] ?? null;
    }
}
