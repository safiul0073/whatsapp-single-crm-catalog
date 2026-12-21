<?php

namespace App\Modules\Manufacturing\Services;

use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\InquiryEvent;
use App\Modules\Manufacturing\Models\InquiryFile;
use App\Modules\Manufacturing\Models\ManufacturingOrder;
use App\Modules\Manufacturing\Models\Media;
use App\Modules\Manufacturing\Models\Payment;
use App\Modules\Manufacturing\Models\PaymentRequest;
use App\Modules\Manufacturing\Models\ProductionStage;
use App\Modules\Manufacturing\Models\Quotation;
use App\Modules\Manufacturing\Models\Sample;
use App\Modules\Manufacturing\Models\Shipment;
use Closure;

/**
 * The only shape of an inquiry the customer ever sees. Built from an explicit allow-list so
 * costing, margins, internal events and staff details can never leak through.
 */
class InquiryPresenter
{
    public function __construct(private InquiryService $inquiries, private PaymentService $payments, private MediaService $media, private ProductionService $production) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(Inquiry $inquiry): array
    {
        return [
            'number' => $inquiry->number,
            'status' => $inquiry->status,
            'status_label' => $this->inquiries->statusLabel($inquiry->status),
            'product_name' => $inquiry->product_name,
            'total_qty' => (int) $inquiry->total_qty,
            'required_by' => $inquiry->required_by?->toDateString(),
            'created_at' => $inquiry->created_at?->toIso8601String(),
            'has_open_quotation' => $inquiry->relationLoaded('quotations') && $inquiry->quotations->contains(fn (Quotation $q): bool => $q->awaitsCustomer()),
        ];
    }

    /**
     * Expects files, events and quotations to be loaded.
     *
     * @return array<string, mixed>
     */
    public function detail(Inquiry $inquiry): array
    {
        $precision = (new StoreOrderSetting(['currency' => $inquiry->currency]))->precision();
        $money = fn (?int $minor): ?string => $minor === null ? null : OrderMoney::decimal($minor, $precision);

        return [
            ...$this->summary($inquiry),
            'fabric' => $inquiry->fabric,
            'gsm' => $inquiry->gsm,
            'colors' => array_values((array) $inquiry->colors),
            'size_breakdown' => array_values((array) $inquiry->size_breakdown),
            'customization' => array_values((array) $inquiry->customization),
            'target_price' => $money($inquiry->target_price_minor),
            'currency' => $inquiry->currency,
            'delivery_destination' => $inquiry->delivery_destination,
            'notes' => $inquiry->notes,
            'can_cancel' => in_array($inquiry->status, [Inquiry::SUBMITTED, Inquiry::UNDER_REVIEW], true),
            'can_upload' => $inquiry->isOpen(),
            'files' => $inquiry->files->map(fn (InquiryFile $file): array => [
                'id' => $file->id,
                'kind' => $file->kind,
                'name' => $file->original_name,
                'size' => (int) $file->size,
                'mime' => $file->mime,
                'uploaded_at' => $file->created_at?->toIso8601String(),
            ])->values()->all(),
            'timeline' => $inquiry->events->where('visibility', 'customer')->sortBy('id')->map(fn (InquiryEvent $event): array => [
                'key' => $event->key,
                'label' => $event->label,
                'at' => $event->created_at?->toIso8601String(),
            ])->values()->all(),
            'quotations' => $inquiry->quotations->whereNotIn('status', [Quotation::DRAFT])->sortByDesc('version')->map(fn (Quotation $quotation): array => [
                'id' => $quotation->id,
                'number' => $quotation->number,
                'version' => (int) $quotation->version,
                'status' => $quotation->isExpired() && $quotation->status === Quotation::SENT ? 'expired' : $quotation->status,
                'items' => collect($quotation->items)->map(fn (array $item): array => [
                    'description' => $item['description'],
                    'quantity' => (int) $item['quantity'],
                    'unit_price' => $money((int) $item['unit_price_minor']),
                    'line_total' => $money((int) $item['line_total_minor']),
                ])->values()->all(),
                'subtotal' => $money($quotation->subtotal_minor),
                'discount' => $money($quotation->discount_minor),
                'total' => $money($quotation->total_minor),
                'currency' => $quotation->currency,
                'valid_until' => $quotation->valid_until?->toDateString(),
                'lead_time_days' => $quotation->lead_time_days,
                'terms' => $quotation->terms,
                'customer_note' => $quotation->customer_note,
                'sent_at' => $quotation->sent_at?->toIso8601String(),
                'responded_at' => $quotation->responded_at?->toIso8601String(),
                'can_respond' => $quotation->awaitsCustomer(),
            ])->values()->all(),
            ...$this->workflow($inquiry, $money),
        ];
    }

    /**
     * Samples, the order with production and shipments, payments and what is due now.
     * Expects samples.media, order.stages.media, order.shipments.media, payments.media and
     * messages to be loaded.
     *
     * @return array<string, mixed>
     */
    private function workflow(Inquiry $inquiry, Closure $money): array
    {
        $visible = fn ($items) => collect($items)->where('customer_visible', true)->map(fn (Media $media): array => $this->media->present($media))->values()->all();
        $dues = $this->payments->dues($inquiry);
        $requests = $this->payments->openRequests($inquiry, $dues);
        $order = $inquiry->order;

        return [
            'samples' => $inquiry->samples->map(fn (Sample $sample): array => [
                'id' => $sample->id,
                'number' => $sample->number,
                'status' => $sample->status,
                'fee' => $money((int) $sample->fee_minor),
                'note' => $sample->staff_note,
                'request_notes' => $sample->request_notes,
                'feedback' => $sample->customer_feedback,
                'courier' => $sample->courier,
                'tracking_number' => $sample->tracking_number,
                'dispatched_at' => $sample->dispatched_at?->toIso8601String(),
                'media' => $visible($sample->media),
                'can_respond' => $sample->status === Sample::DISPATCHED,
            ])->values()->all(),
            'can_request_sample' => ! in_array($inquiry->status, [Inquiry::CANCELLED, Inquiry::REJECTED], true)
                && ! $inquiry->samples->contains(fn (Sample $sample): bool => in_array($sample->status, Sample::OPEN_STATUSES, true))
                && (! $order || $order->status === ManufacturingOrder::AWAITING_ADVANCE),
            'order' => $order ? [
                'number' => $order->number,
                'status' => $order->status,
                'status_label' => $order->statusLabel(),
                'proforma_number' => $order->proforma_number,
                'po_number' => $order->po_number,
                'customer_po_number' => $order->customer_po_number,
                'total' => $money((int) $order->total_minor),
                'advance_percent' => (int) $order->advance_percent,
                'advance' => $money((int) $order->advance_minor),
                'paid' => $money((int) $order->paid_minor),
                'balance' => $money($order->balanceMinor()),
                'expected_ship_date' => $order->expected_ship_date?->toDateString(),
                'percent_complete' => $this->production->percentComplete($order),
                'stages' => $order->stages->where('customer_visible', true)->where('status', '!=', 'skipped')->map(fn (ProductionStage $stage): array => [
                    'key' => $stage->key,
                    'label' => __($stage->label),
                    'status' => $stage->status,
                    'progress' => (int) $stage->progress,
                    'planned_end' => $stage->planned_end?->toDateString(),
                    'started_at' => $stage->started_at?->toIso8601String(),
                    'completed_at' => $stage->completed_at?->toIso8601String(),
                    'notes' => $stage->notes,
                    'media' => $visible($stage->media),
                ])->values()->all(),
                'shipments' => $order->shipments->map(fn (Shipment $shipment): array => [
                    'carrier' => $shipment->carrier,
                    'tracking_number' => $shipment->tracking_number,
                    'tracking_url' => $shipment->tracking_url,
                    'cartons' => $shipment->cartons,
                    'notes' => $shipment->notes,
                    'shipped_at' => $shipment->shipped_at?->toIso8601String(),
                    'delivered_at' => $shipment->delivered_at?->toIso8601String(),
                    'documents' => $visible($shipment->media),
                ])->values()->all(),
            ] : null,
            'payments' => $inquiry->payments->sortByDesc('id')->map(fn (Payment $payment): array => [
                'id' => $payment->id,
                'purpose' => $payment->purpose,
                'amount' => $money((int) $payment->amount_minor),
                'method' => $payment->method,
                'reference' => $payment->reference,
                'status' => $payment->status,
                'reason' => $payment->status === Payment::REJECTED ? $payment->staff_note : null,
                'submitted_at' => $payment->created_at?->toIso8601String(),
            ])->values()->all(),
            'dues' => collect($dues)->map(fn (array $due, string $purpose): array => ['purpose' => $purpose, 'amount' => $money($due['amount_minor'])])->values()->all(),
            'payment_requests' => $requests->map(fn (PaymentRequest $request): array => [
                'id' => $request->id,
                'purpose' => $request->purpose,
                'amount' => $money((int) $request->amount_minor),
                'note' => $request->note,
                'due_date' => $request->due_date?->toDateString(),
                'method_ids' => $request->method_ids,
            ])->all(),
            'payment_methods' => $dues === [] && $requests->isEmpty() ? [] : collect(StoreOrderSetting::paymentMethods($inquiry->workspace_id, true))->map(fn (array $method): array => [
                'id' => $method['id'] ?? null,
                'name' => $method['name'] ?? null,
                'recipient_details' => $method['recipient_details'] ?? null,
                'instructions' => $method['instructions'] ?? null,
                'qr_url' => $method['qr_url'] ?? null,
            ])->values()->all(),
            'unread_messages' => $inquiry->messages->where('sender_type', 'staff')->where('internal', false)->whereNull('read_at')->count(),
        ];
    }
}
