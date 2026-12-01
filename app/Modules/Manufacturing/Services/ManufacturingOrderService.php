<?php

namespace App\Modules\Manufacturing\Services;

use App\Models\User;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Services\InvoiceService;
use App\Modules\Manufacturing\Models\ManufacturingOrder;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\Manufacturing\Models\ProductionStage;
use App\Modules\Manufacturing\Models\Quotation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The bulk manufacturing order: created from an accepted quotation, with its proforma
 * invoice, purchase order, advance/balance schedule and production stages.
 */
class ManufacturingOrderService
{
    public const PRINT_CUSTOMIZATIONS = ['screen_print', 'dtf_print', 'sublimation'];

    public function __construct(
        private InquiryService $inquiries,
        private ManufacturingNumberService $numbers,
        private MediaService $media,
        private CostingService $costings,
    ) {}

    /**
     * Must run inside the transaction that accepts the quotation.
     */
    public function createFromQuotation(Quotation $quotation, ?int $actorId): ManufacturingOrder
    {
        $inquiry = $quotation->inquiry;
        if ($inquiry->order()->exists()) {
            return $inquiry->order;
        }
        $settings = ManufacturingSetting::forWorkspace($inquiry->workspace_id);
        $percent = max(0, min(100, (int) ($settings->options['advance_percent'] ?? 50)));
        $total = (int) $quotation->total_minor;
        $advance = $percent === 0 ? 0 : ($percent === 100 ? $total : OrderMoney::allocate($total, [$percent, 100 - $percent])[0]);

        $order = ManufacturingOrder::query()->create([
            'workspace_id' => $inquiry->workspace_id,
            'inquiry_id' => $inquiry->id,
            'quotation_id' => $quotation->id,
            'number' => $this->numbers->next($inquiry->workspace_id, 'order'),
            'proforma_number' => $this->numbers->next($inquiry->workspace_id, 'proforma'),
            'po_number' => $this->numbers->next($inquiry->workspace_id, 'po'),
            'status' => $advance > 0 ? ManufacturingOrder::AWAITING_ADVANCE : ManufacturingOrder::IN_PRODUCTION,
            'items' => $quotation->items,
            'currency' => $quotation->currency,
            'total_minor' => $total,
            'advance_percent' => $percent,
            'advance_minor' => $advance,
            'expected_ship_date' => $quotation->lead_time_days ? now()->addDays((int) $quotation->lead_time_days)->toDateString() : $inquiry->required_by?->toDateString(),
            'production_started_at' => $advance > 0 ? null : now(),
        ]);
        $this->seedStages($order);
        $this->inquiries->event($inquiry, 'order_created', __('Order :number confirmed. Proforma invoice :pi is ready.', ['number' => $order->number, 'pi' => $order->proforma_number]), 'customer', 'customer', $actorId, ['order' => $order->number]);

        return $order;
    }

    /**
     * Default production stages; printing and embroidery are skipped when the inquiry did not ask for them.
     */
    public function seedStages(ManufacturingOrder $order): void
    {
        $types = collect($order->inquiry->customization ?? [])->pluck('type')->all();
        $position = 0;
        foreach (ProductionStage::DEFAULTS as $key => $label) {
            $needed = match ($key) {
                'printing' => array_intersect($types, self::PRINT_CUSTOMIZATIONS) !== [],
                'embroidery' => in_array('embroidery', $types, true),
                default => true,
            };
            $order->stages()->create(['key' => $key, 'label' => $label, 'position' => $position++, 'status' => $needed ? 'pending' : 'skipped']);
        }
    }

    /**
     * Re-totals confirmed payments and starts production once the advance is covered.
     */
    public function refreshPayments(ManufacturingOrder $order, ?int $actorId): ManufacturingOrder
    {
        $paid = (int) $order->payments()->where('status', 'confirmed')->sum('amount_minor');
        $order->update(['paid_minor' => $paid]);
        if ($order->status === ManufacturingOrder::AWAITING_ADVANCE && $order->advancePaid()) {
            $order->update(['status' => ManufacturingOrder::IN_PRODUCTION, 'production_started_at' => now()]);
            $this->inquiries->event($order->inquiry, 'production_started', __('Advance received. Production of :number has started.', ['number' => $order->number]), 'customer', 'staff', $actorId);
        }

        return $order;
    }

    public function uploadCustomerPo(ManufacturingOrder $order, ?string $poNumber, ?UploadedFile $file, Customer $customer): ManufacturingOrder
    {
        if (! $poNumber && ! $file) {
            throw ValidationException::withMessages(['po' => __('Add your PO number or upload your purchase order.')]);
        }

        return DB::transaction(function () use ($order, $poNumber, $file, $customer): ManufacturingOrder {
            if ($poNumber) {
                $order->update(['customer_po_number' => $poNumber]);
            }
            if ($file) {
                $this->media->store($order->inquiry, 'order', $order->id, $file, 'customer', $customer->id);
            }
            $this->inquiries->event($order->inquiry, 'customer_po_uploaded', __('Customer purchase order :po added', ['po' => $poNumber ?: $file?->getClientOriginalName()]), 'customer', 'customer', $customer->id);

            return $order;
        });
    }

    public function setStatus(ManufacturingOrder $order, string $status, User $actor): ManufacturingOrder
    {
        $allowed = match ($order->status) {
            ManufacturingOrder::AWAITING_ADVANCE => [ManufacturingOrder::IN_PRODUCTION, ManufacturingOrder::CANCELLED],
            ManufacturingOrder::IN_PRODUCTION => [ManufacturingOrder::READY_TO_SHIP, ManufacturingOrder::CANCELLED],
            ManufacturingOrder::READY_TO_SHIP => [ManufacturingOrder::IN_PRODUCTION],
            ManufacturingOrder::SHIPPED => [ManufacturingOrder::DELIVERED],
            default => [],
        };
        if (! in_array($status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => __('Order :number cannot move from :from to :to.', ['number' => $order->number, 'from' => str_replace('_', ' ', $order->status), 'to' => str_replace('_', ' ', $status)])]);
        }
        $order->update(array_filter(['status' => $status, 'production_started_at' => $status === ManufacturingOrder::IN_PRODUCTION ? ($order->production_started_at ?? now()) : null]));
        if ($status === ManufacturingOrder::DELIVERED) {
            $order->shipments()->whereNull('delivered_at')->update(['delivered_at' => now()]);
        }
        $this->inquiries->event($order->inquiry, 'order_'.$status, __('Order :number: :status', ['number' => $order->number, 'status' => $order->statusLabel()]), 'customer', 'staff', $actor->id);

        return $order;
    }

    public function proformaPdf(ManufacturingOrder $order): string
    {
        return $this->documentPdf($order, 'PROFORMA INVOICE', $order->proforma_number);
    }

    public function purchaseOrderPdf(ManufacturingOrder $order): string
    {
        return $this->documentPdf($order, 'PURCHASE ORDER', $order->po_number);
    }

    private function documentPdf(ManufacturingOrder $order, string $heading, string $number): string
    {
        $order->loadMissing('inquiry.contact');
        $inquiry = $order->inquiry;
        $precision = $this->costings->precision($inquiry);
        $fmt = fn (int $minor): string => OrderMoney::decimal($minor, $precision).' '.$order->currency;
        $rows = collect($order->items)->map(fn (array $item): array => [
            'title' => (string) $item['description'],
            'subtitle' => $order->number,
            'breakdown' => '',
            'type_label' => 'Custom',
            'qty' => $item['quantity'].' pc(s)',
            'unit_price' => $fmt((int) $item['unit_price_minor']),
            'line_total' => $fmt((int) $item['line_total_minor']),
            'image_url' => null,
        ])->all();

        return app(InvoiceService::class)->documentPdf($inquiry->workspace_id, [
            'heading' => $heading,
            'number' => $number,
            'date' => $order->created_at->format('d M Y'),
            'reference' => 'Order: '.$order->number.($order->customer_po_number ? ' · Your PO: '.$order->customer_po_number : ''),
            'status' => 'Status: '.strtoupper($order->statusLabel()),
            'is_paid' => $order->fullyPaid(),
            'bill_to' => ['name' => (string) ($inquiry->contact?->name ?? ''), 'lines' => array_values(array_filter([$inquiry->contact?->phone, $inquiry->contact?->email]))],
            'ship_to' => ['label' => 'DELIVERY', 'name' => $order->expected_ship_date ? 'Expected ship date '.$order->expected_ship_date->format('d M Y') : '', 'lines' => array_values(array_filter([$inquiry->delivery_destination]))],
            'notes_label' => 'PAYMENT TERMS',
            'notes' => $order->advance_percent.'% advance ('.$fmt((int) $order->advance_minor).') to start production; balance before shipment.',
            'totals' => [['Order total:', $fmt((int) $order->total_minor), 'F2', [0.07, 0.09, 0.15]]],
            'total' => $fmt((int) $order->total_minor),
            'after_total' => [
                ['Paid:', $fmt((int) $order->paid_minor), 'F1', [0.10, 0.50, 0.30]],
                ['Balance due:', $fmt($order->balanceMinor()), 'F2', [0.07, 0.09, 0.15]],
            ],
            'url' => '',
        ], $rows);
    }
}
