<?php

namespace App\Modules\Manufacturing\Services;

use App\Models\User;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Manufacturing\Models\Costing;
use App\Modules\Manufacturing\Models\CostingLine;
use App\Modules\Manufacturing\Models\FabricPlan;
use App\Modules\Manufacturing\Models\GalleryItem;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\InquiryEvent;
use App\Modules\Manufacturing\Models\InquiryFile;
use App\Modules\Manufacturing\Models\ManufacturingOrder;
use App\Modules\Manufacturing\Models\Media;
use App\Modules\Manufacturing\Models\Message;
use App\Modules\Manufacturing\Models\Payment;
use App\Modules\Manufacturing\Models\ProductionStage;
use App\Modules\Manufacturing\Models\Quotation;
use App\Modules\Manufacturing\Models\Sample;
use App\Modules\Manufacturing\Models\Shipment;
use Illuminate\Support\Collection;

/** Custom manufacturing as the owner app shows it: chosen fields, with costs only for people who may see them. */
class OwnerManufacturingPresenter
{
    public function __construct(private InquiryService $inquiries, private ProductionService $production) {}

    public function money(int|string|null $minor, int $precision): ?string
    {
        return $minor === null ? null : ((int) $minor < 0 ? '-' : '').OrderMoney::decimal(abs((int) $minor), $precision);
    }

    /** @return array<string, mixed> */
    public function inquiryRow(Inquiry $inquiry): array
    {
        return [
            ...$inquiry->only(['id', 'number', 'status', 'product_name']),
            'status_label' => $this->inquiries->statusLabel($inquiry->status),
            'customer' => $inquiry->contact?->name ?: ($inquiry->contact?->phone ?? $inquiry->customer?->verified_phone),
            'phone' => $inquiry->contact?->phone ?? $inquiry->customer?->verified_phone,
            'quantity' => (int) $inquiry->total_qty,
            'required_by' => $inquiry->required_by?->toDateString(),
            'assignee' => $inquiry->relationLoaded('assignee') && $inquiry->assignee ? ['id' => $inquiry->assignee->id, 'name' => $inquiry->assignee->name] : null,
            'created_at' => $inquiry->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function file(InquiryFile $file, Collection $names): array
    {
        return [
            ...$file->only(['id', 'kind', 'mime']),
            'name' => $file->original_name,
            'size' => (int) $file->size,
            'by' => $file->uploaded_by_type === 'staff' ? ($names[$file->uploaded_by_id] ?? null) : __('Customer'),
            'at' => $file->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function media(Media $media): array
    {
        return [...$media->only(['id', 'kind', 'mime', 'customer_visible']), 'name' => $media->original_name, 'size' => (int) $media->size, 'at' => $media->created_at?->toIso8601String()];
    }

    /** @return array<string, mixed> */
    public function event(InquiryEvent $event, Collection $names): array
    {
        return [
            ...$event->only(['id', 'label', 'visibility']),
            'by' => match ($event->actor_type) {
                'staff' => $names[$event->actor_id] ?? null,
                'customer' => __('Customer'),
                default => null,
            },
            'note' => is_scalar($event->meta['note'] ?? null) ? (string) $event->meta['note'] : null,
            'at' => $event->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function costing(Costing $costing, int $precision): array
    {
        return [
            ...$costing->only(['id', 'version', 'notes']),
            'quantity' => (int) $costing->quantity,
            'margin_percent' => $this->number($costing->margin_percent),
            'total_cost' => $this->money($costing->total_cost_minor, $precision),
            'unit_cost' => $this->money($costing->unit_cost_minor, $precision),
            'unit_price' => $this->money($costing->unit_price_minor, $precision),
            'person' => $costing->author?->name,
            'created_at' => $costing->created_at?->toIso8601String(),
            'lines' => $costing->lines->map(fn (CostingLine $line): array => [
                ...$line->only(['category', 'description', 'basis']),
                'qty' => $this->number($line->qty),
                'unit_cost' => $this->money($line->unit_cost_minor, $precision),
                'amount' => $this->money($line->amount_minor, $precision),
            ])->values(),
        ];
    }

    /** @return array<string, mixed> */
    public function quotation(Quotation $quotation, int $precision, bool $showCosting): array
    {
        return [
            ...$quotation->only(['id', 'number', 'version', 'currency', 'lead_time_days', 'terms', 'customer_note']),
            'costing_id' => $showCosting ? $quotation->costing_id : null,
            'status' => $quotation->status === Quotation::SENT && $quotation->isExpired() ? 'expired' : $quotation->status,
            'items' => $this->items((array) $quotation->items, $precision),
            'subtotal' => $this->money($quotation->subtotal_minor, $precision),
            'discount' => $this->money($quotation->discount_minor, $precision),
            'total' => $this->money($quotation->total_minor, $precision),
            'valid_until' => $quotation->valid_until?->toDateString(),
            'sent_at' => $quotation->sent_at?->toIso8601String(),
            'responded_at' => $quotation->responded_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function items(array $items, int $precision): array
    {
        return array_values(array_map(fn (array $item): array => [
            'description' => $item['description'],
            'quantity' => (int) $item['quantity'],
            'unit_price' => $this->money($item['unit_price_minor'], $precision),
            'total' => $this->money($item['line_total_minor'], $precision),
        ], $items));
    }

    /** @return array<string, mixed> */
    public function sample(Sample $sample, int $precision): array
    {
        return [
            ...$sample->only(['id', 'number', 'status', 'currency', 'request_notes', 'staff_note', 'customer_feedback', 'courier', 'tracking_number']),
            'fee' => $this->money($sample->fee_minor, $precision),
            'paid' => $this->money($sample->payments->where('status', Payment::CONFIRMED)->sum('amount_minor'), $precision),
            'dispatched_at' => $sample->dispatched_at?->toIso8601String(),
            'media' => $sample->media->map($this->media(...))->values(),
        ];
    }

    /** @return array<string, mixed> */
    public function payment(Payment $payment, int $precision): array
    {
        return [
            ...$payment->only(['id', 'purpose', 'currency', 'method', 'reference', 'status', 'customer_note', 'staff_note']),
            'label' => Payment::purposeLabel($payment->purpose),
            'amount' => $this->money($payment->amount_minor, $precision),
            'sample' => $payment->sample?->number,
            'by_customer' => $payment->submitted_by_type === 'customer',
            'reviewer' => $payment->reviewer?->name,
            'reviewed_at' => $payment->reviewed_at?->toIso8601String(),
            'created_at' => $payment->created_at?->toIso8601String(),
            'media' => $payment->media->map($this->media(...))->values(),
        ];
    }

    /**
     * What is due, what was asked for, and which payment services the customer can use.
     *
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    public function paymentPanel(array $page, int $precision): array
    {
        $amounts = fn (array $values): array => collect($values)->map(fn (int $minor, string $purpose): array => ['purpose' => $purpose, 'label' => Payment::purposeLabel($purpose), 'amount' => $this->money($minor, $precision)])->values()->all();

        return [
            'dues' => $amounts(array_map(fn (array $due): int => $due['amount_minor'], $page['dues'])),
            'requestable' => $amounts($page['requestable']),
            'can_request' => $page['canRequest'],
            'services' => collect($page['paymentServices'])->map(fn (array $service): array => ['id' => (string) $service['id'], 'name' => $service['name'] ?? '—'])->values(),
            'requests' => array_map(fn (array $row): array => [
                'id' => $row['request']->id,
                'state' => $row['state'],
                'purpose' => $row['request']->purpose,
                'label' => Payment::purposeLabel($row['request']->purpose),
                'amount' => $this->money($row['request']->amount_minor, $precision),
                'note' => $row['request']->note,
                'due_date' => $row['request']->due_date?->toDateString(),
                'person' => $row['request']->requester?->name,
                'created_at' => $row['request']->created_at?->toIso8601String(),
            ], $page['paymentRequests']),
        ];
    }

    /** @return array<string, mixed> */
    public function orderRow(ManufacturingOrder $order, int $precision): array
    {
        $current = $order->stages->firstWhere('status', 'in_progress') ?? $order->stages->firstWhere('status', 'pending');

        return [
            ...$order->only(['id', 'number', 'status', 'currency']),
            'status_label' => $order->statusLabel(),
            'inquiry' => ['id' => $order->inquiry->id, 'number' => $order->inquiry->number],
            'product_name' => $order->inquiry->product_name,
            'quantity' => (int) $order->inquiry->total_qty,
            'customer' => $order->inquiry->contact?->name,
            'assignee' => $order->inquiry->assignee?->name,
            'total' => $this->money($order->total_minor, $precision),
            'balance' => $this->money($order->balanceMinor(), $precision),
            'expected_ship_date' => $order->expected_ship_date?->toDateString(),
            'percent' => $this->production->percentComplete($order),
            'stage' => $current ? __($current->label) : null,
            'late_stages' => $order->stages->filter->isOverdue()->count(),
        ];
    }

    /** @return array<string, mixed> */
    public function stage(ProductionStage $stage): array
    {
        return [
            ...$stage->only(['id', 'key', 'status', 'notes', 'customer_visible']),
            'label' => __($stage->label),
            'progress' => (int) $stage->progress,
            'planned_start' => $stage->planned_start?->toDateString(),
            'planned_end' => $stage->planned_end?->toDateString(),
            'started_at' => $stage->started_at?->toIso8601String(),
            'completed_at' => $stage->completed_at?->toIso8601String(),
            'is_late' => $stage->isOverdue(),
            'media' => $stage->media->map($this->media(...))->values(),
        ];
    }

    /** @return array<string, mixed> */
    public function shipment(Shipment $shipment): array
    {
        return [
            ...$shipment->only(['id', 'carrier', 'tracking_number', 'tracking_url', 'cartons', 'notes']),
            'shipped_at' => $shipment->shipped_at?->toIso8601String(),
            'delivered_at' => $shipment->delivered_at?->toIso8601String(),
            'media' => $shipment->media->map($this->media(...))->values(),
        ];
    }

    /** @return array<string, mixed> */
    public function message(Message $message, Collection $names): array
    {
        return [
            ...$message->only(['id', 'body', 'internal']),
            'from_staff' => $message->sender_type === 'staff',
            'person' => $message->sender_type === 'staff' ? ($names[$message->sender_id] ?? null) : null,
            'read_at' => $message->read_at?->toIso8601String(),
            'at' => $message->created_at?->toIso8601String(),
            'media' => $message->media->map($this->media(...))->values(),
        ];
    }

    /**
     * How much fabric to buy. The price is left out for people who may not see costs.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    public function fabric(FabricPlan $plan, array $result, int $precision, bool $showCosts): array
    {
        return [
            'saved' => $plan->exists,
            ...$plan->only(['garment', 'fabric', 'gsm', 'unit', 'method', 'length_cm', 'width_cm', 'sleeve_cm', 'extra_percent', 'wastage_percent', 'fabric_width_cm', 'currency']),
            'price' => $showCosts ? $this->money($plan->price_minor, $precision) : null,
            'details' => collect($plan->details)->only(['sleeve_width_cm', 'panels', 'marker_length_cm', 'marker_pieces', 'sample_weight_g', 'cut_loss_percent', 'grade_percent']),
            'overrides' => (object) ($plan->overrides ?? []),
            'actuals' => (object) ($plan->actuals ?? []),
            'person' => $plan->exists ? $plan->editor?->name : null,
            'result' => [
                ...collect($result)->only(['ready', 'sizes', 'colors', 'pieces', 'buy', 'per_piece'])->all(),
                'cost' => $showCosts ? $this->money($result['cost_minor'], $precision) : null,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function galleryItem(GalleryItem $item): array
    {
        return [
            ...$item->only(['id', 'media_id', 'caption', 'category', 'product_type_id', 'active', 'position']),
            'kind' => $item->media?->type,
            'url' => $item->media?->url,
            'thumbnail_url' => $item->media?->type === 'video' ? null : $item->media?->thumbnail_url,
        ];
    }

    /** @return array<string, bool> */
    public function abilities(User $user): array
    {
        return collect([
            'manage' => 'manufacturing.inquiries.manage', 'assign' => 'manufacturing.inquiries.assign', 'see_costing' => 'manufacturing.costing.view', 'costing' => 'manufacturing.costing.manage',
            'quote' => 'manufacturing.quotations.manage', 'samples' => 'manufacturing.samples.manage', 'payments' => 'manufacturing.payments.manage', 'production' => 'manufacturing.production.manage', 'reply' => 'manufacturing.messages.reply',
        ])->map(fn (string $permission): bool => $user->can($permission))->all();
    }

    public function number(string|int|float|null $value): ?string
    {
        $text = $value === null ? null : (string) $value;

        return $text !== null && str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }
}
