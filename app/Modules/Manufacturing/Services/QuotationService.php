<?php

namespace App\Modules\Manufacturing\Services;

use App\Models\User;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Services\InvoiceService;
use App\Modules\Manufacturing\Models\Costing;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\Manufacturing\Models\Quotation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Customer-facing quotations. Only the lines, totals and terms reach the customer; the
 * costing a quotation was priced from stays internal.
 */
class QuotationService
{
    public const RESPONSES = ['accept' => Quotation::ACCEPTED, 'reject' => Quotation::REJECTED, 'revision' => Quotation::REVISION_REQUESTED];

    public function __construct(private InquiryService $inquiries, private ManufacturingNumberService $numbers, private CostingService $costings, private ManufacturingOrderService $orders) {}

    /**
     * Suggested draft lines: one per colour at the costing's unit price (or the target price).
     *
     * @return list<array{description: string, quantity: int, unit_price: string}>
     */
    public function suggestedItems(Inquiry $inquiry, ?Costing $costing): array
    {
        $precision = $this->costings->precision($inquiry);
        $unit = $costing?->unit_price_minor ?? (int) $inquiry->target_price_minor;
        $spec = trim(implode(', ', array_filter([$inquiry->fabric, $inquiry->gsm ? $inquiry->gsm.' GSM' : null])));

        return collect($inquiry->size_breakdown)->groupBy('color')->map(fn ($rows, $color): array => [
            'description' => trim($inquiry->product_name.' – '.$color.($spec !== '' ? ' ('.$spec.')' : '')),
            'quantity' => (int) $rows->sum('qty'),
            'unit_price' => OrderMoney::decimal($unit, $precision),
        ])->values()->all();
    }

    /**
     * Creates a new draft, or updates the given draft.
     *
     * @param  array{costing_id?: int|null, items: list<array{description: string, quantity: int|string, unit_price: int|float|string}>, discount?: int|float|string|null, valid_until?: string|null, lead_time_days?: int|string|null, terms?: string|null}  $data
     */
    public function saveDraft(Inquiry $inquiry, array $data, User $actor, ?Quotation $draft = null): Quotation
    {
        if ($draft && $draft->status !== Quotation::DRAFT) {
            throw ValidationException::withMessages(['quotation' => __('Only draft quotations can be edited.')]);
        }
        if (! $inquiry->isOpen() && $inquiry->status !== Inquiry::REJECTED) {
            throw ValidationException::withMessages(['quotation' => __('This inquiry is closed.')]);
        }
        $precision = $this->costings->precision($inquiry);
        $items = [];
        $subtotal = 0;
        foreach (array_values($data['items']) as $item) {
            $unit = OrderMoney::minor((string) $item['unit_price'], $precision);
            $quantity = (int) $item['quantity'];
            $line = $unit * $quantity;
            $subtotal += $line;
            $items[] = ['description' => trim((string) $item['description']), 'quantity' => $quantity, 'unit_price_minor' => $unit, 'line_total_minor' => $line];
        }
        $discount = min($subtotal, OrderMoney::minor((string) ($data['discount'] ?? 0), $precision));
        $costingId = isset($data['costing_id']) ? Costing::query()->where('inquiry_id', $inquiry->id)->whereKey($data['costing_id'])->value('id') : null;
        $validDays = (int) ManufacturingSetting::forWorkspace($inquiry->workspace_id)->quotation_valid_days;
        $attributes = [
            'costing_id' => $costingId,
            'items' => $items,
            'subtotal_minor' => $subtotal,
            'discount_minor' => $discount,
            'total_minor' => $subtotal - $discount,
            'currency' => $inquiry->currency,
            'valid_until' => $data['valid_until'] ?? now()->addDays($validDays)->toDateString(),
            'lead_time_days' => $data['lead_time_days'] ?? null,
            'terms' => $data['terms'] ?? null,
        ];

        return DB::transaction(function () use ($inquiry, $actor, $draft, $attributes): Quotation {
            if ($draft) {
                $draft->update($attributes);

                return $draft;
            }
            $version = (int) Quotation::query()->where('inquiry_id', $inquiry->id)->lockForUpdate()->max('version') + 1;

            return $inquiry->quotations()->create([
                ...$attributes,
                'number' => $this->numbers->next($inquiry->workspace_id, 'quotation'),
                'version' => $version,
                'status' => Quotation::DRAFT,
                'created_by' => $actor->id,
            ]);
        });
    }

    public function send(Quotation $quotation, User $actor): Quotation
    {
        if ($quotation->status !== Quotation::DRAFT) {
            throw ValidationException::withMessages(['quotation' => __('This quotation was already sent.')]);
        }
        if ($quotation->total_minor <= 0 || $quotation->isExpired()) {
            throw ValidationException::withMessages(['quotation' => __('Set a total above zero and a validity date in the future before sending.')]);
        }

        return DB::transaction(function () use ($quotation, $actor): Quotation {
            $inquiry = Inquiry::query()->lockForUpdate()->findOrFail($quotation->inquiry_id);
            Quotation::query()->where('inquiry_id', $inquiry->id)->where('status', Quotation::SENT)->update(['status' => Quotation::SUPERSEDED]);
            $quotation->update(['status' => Quotation::SENT, 'sent_at' => now()]);
            if ($inquiry->status !== Inquiry::QUOTED) {
                $this->inquiries->transition($inquiry, Inquiry::QUOTED, 'staff', $actor->id);
            }
            $this->inquiries->event($inquiry, 'quotation_sent', __('Quotation :number is ready for your review', ['number' => $quotation->number]), 'customer', 'staff', $actor->id, ['quotation' => $quotation->number]);

            return $quotation;
        });
    }

    public function respond(Quotation $quotation, Customer $customer, string $response, ?string $note): Quotation
    {
        $status = self::RESPONSES[$response] ?? null;
        if (! $status) {
            throw ValidationException::withMessages(['response' => __('Unknown response.')]);
        }

        return DB::transaction(function () use ($quotation, $customer, $response, $status, $note): Quotation {
            $quotation = Quotation::query()->lockForUpdate()->findOrFail($quotation->id);
            if (! $quotation->awaitsCustomer()) {
                throw ValidationException::withMessages(['quotation' => $quotation->isExpired() ? __('This quotation has expired. Ask for a revision.') : __('This quotation is no longer open.')]);
            }
            $inquiry = Inquiry::query()->lockForUpdate()->findOrFail($quotation->inquiry_id);
            $quotation->update(['status' => $status, 'customer_note' => $note, 'responded_at' => now()]);
            $this->inquiries->transition($inquiry, match ($response) {
                'accept' => Inquiry::ACCEPTED,
                'reject' => Inquiry::REJECTED,
                default => Inquiry::REVISION_REQUESTED,
            }, 'customer', $customer->id, $note);
            if ($response === 'accept') {
                $this->orders->createFromQuotation($quotation->setRelation('inquiry', $inquiry), $customer->id);
            }

            return $quotation;
        });
    }

    public function pdf(Quotation $quotation): string
    {
        $quotation->loadMissing('inquiry.contact');
        $inquiry = $quotation->inquiry;
        $precision = $this->costings->precision($inquiry);
        $fmt = fn (int $minor): string => OrderMoney::decimal($minor, $precision).' '.$quotation->currency;
        $rows = collect($quotation->items)->map(fn (array $item): array => [
            'title' => (string) $item['description'],
            'subtitle' => $inquiry->number,
            'breakdown' => '',
            'type_label' => 'Custom',
            'qty' => $item['quantity'].' pc(s)',
            'unit_price' => $fmt((int) $item['unit_price_minor']),
            'line_total' => $fmt((int) $item['line_total_minor']),
            'image_url' => null,
        ])->all();
        $totals = [['Subtotal:', $fmt($quotation->subtotal_minor), 'F2', [0.07, 0.09, 0.15]]];
        if ($quotation->discount_minor > 0) {
            $totals[] = ['Discount:', '-'.$fmt($quotation->discount_minor), 'F1', [0.10, 0.50, 0.30]];
        }

        return app(InvoiceService::class)->documentPdf($inquiry->workspace_id, [
            'heading' => 'QUOTATION',
            'number' => (string) $quotation->number,
            'date' => ($quotation->sent_at ?? $quotation->created_at ?? now())->format('d M Y'),
            'reference' => $quotation->valid_until ? 'Valid until: '.$quotation->valid_until->format('d M Y') : '',
            'status' => 'Status: '.strtoupper(str_replace('_', ' ', $quotation->status)),
            'is_paid' => false,
            'bill_to' => ['name' => (string) ($inquiry->contact?->name ?? ''), 'lines' => array_values(array_filter([$inquiry->contact?->phone, $inquiry->contact?->email]))],
            'ship_to' => ['label' => 'DELIVERY', 'name' => $inquiry->required_by ? 'Required by '.$inquiry->required_by->format('d M Y') : '', 'lines' => array_values(array_filter([$inquiry->delivery_destination, $quotation->lead_time_days ? 'Lead time: '.$quotation->lead_time_days.' days' : null]))],
            'notes_label' => 'TERMS',
            'notes' => trim((string) $quotation->terms),
            'totals' => $totals,
            'total' => $fmt($quotation->total_minor),
            'after_total' => [],
            'url' => '',
        ], $rows);
    }
}
