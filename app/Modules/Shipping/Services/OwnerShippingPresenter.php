<?php

namespace App\Modules\Shipping\Services;

use App\Models\User;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Shipping\Models\AgentRateChart;
use App\Modules\Shipping\Models\AgentRateRow;
use App\Modules\Shipping\Models\CarrierAccount;
use App\Modules\Shipping\Models\InvoiceLine;
use App\Modules\Shipping\Models\RemoteArea;
use App\Modules\Shipping\Models\Shipment;
use App\Modules\Shipping\Models\ShipmentCarton;
use App\Modules\Shipping\Models\ShippingAgent;
use App\Modules\Shipping\Models\ShippingAuditEntry;
use App\Modules\Shipping\Models\ShippingCharge;
use App\Modules\Shipping\Models\ShippingDocument;
use App\Modules\Shipping\Models\ShippingInvoice;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingPayment;
use App\Modules\Shipping\Models\ShippingQuote;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingZone;
use App\Modules\Shipping\Models\TrackingEvent;

/** The shipping records as the owner app shows them: chosen fields only, never courier passwords or keys. */
class OwnerShippingPresenter
{
    public function money(string|int|float|null $amount, ?string $currency): ?string
    {
        return $amount === null ? null : ShippingMoney::round($amount, ShippingMoney::precision($currency ?: 'USD'));
    }

    public function minor(?int $amount, int $precision): ?string
    {
        return $amount === null ? null : ($amount < 0 ? '-' : '').OrderMoney::decimal(abs($amount), $precision);
    }

    /** A rate or percentage without the empty decimals the database adds. */
    public function number(string|int|float|null $value): ?string
    {
        $text = $value === null ? null : (string) $value;

        return $text !== null && str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /** @return array<string, mixed> */
    public function shipmentRow(Shipment $shipment, bool $showCosts): array
    {
        return [
            ...$shipment->only(['id', 'reference', 'status', 'recipient_name', 'city', 'country_code', 'tracking_number', 'needs_review']),
            'order' => $shipment->order ? $shipment->order->only(['id', 'number']) : null,
            'provider' => $showCosts ? $shipment->providerLabel() : $shipment->carrierLabel(),
            'currency' => $shipment->currency,
            'cost' => $showCosts ? $this->money($shipment->final_cost ?? $shipment->approved_cost ?? $shipment->estimated_cost, $shipment->currency) : null,
            'cost_kind' => $shipment->final_cost !== null ? 'billed' : ($shipment->approved_cost !== null ? 'approved' : 'estimated'),
            'review_reason' => $showCosts ? $shipment->review_reason : null,
            'created_at' => $shipment->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function carton(ShipmentCarton $carton): array
    {
        return [
            'quantity' => $carton->quantity,
            'packaging_type' => $carton->packaging_type,
            ...array_map($this->number(...), $carton->only(['actual_weight_kg', 'length_cm', 'width_cm', 'height_cm'])),
        ];
    }

    /** @param array<string, mixed> $weight */
    public function weight(array $weight): array
    {
        $labels = ShipmentWeightCalculator::flagLabels();

        return [
            ...collect($weight)->only(['packages', 'actual_weight_kg', 'dimensional_weight_kg', 'billable_weight_kg', 'divisor', 'rounding_step'])->all(),
            'flags' => array_values(array_map(fn (string $flag): string => __($labels[$flag] ?? $flag), $weight['flags'])),
        ];
    }

    /** @param array{quote: ShippingQuote, is_lowest: bool, is_expired: bool, is_confirmed: bool, charges_by_reason: array<string, string>} $row */
    public function quote(array $row, string $storeCurrency): array
    {
        $quote = $row['quote'];

        return [
            ...$quote->only(['id', 'service', 'source', 'currency', 'status', 'transit_days', 'remote_status', 'notes']),
            'provider' => $quote->providerLabel(),
            'source_label' => __($quote->sourceLabel()),
            'remote_label' => __(RemoteArea::statusLabel((string) $quote->remote_status)),
            'weight_kg' => $this->number($quote->billable_weight_kg),
            'base_rate' => $this->money($quote->base_rate, $quote->currency),
            'total' => $this->money($quote->total, $quote->currency),
            'total_store' => $this->money($quote->total_store, $storeCurrency),
            'charges' => collect($row['charges_by_reason'])->map(fn (string $amount, string $reason): array => ['label' => __(ShippingCharge::REASONS[$reason] ?? $reason), 'amount' => $amount])->values(),
            'is_lowest' => $row['is_lowest'],
            'is_expired' => $row['is_expired'],
            'is_confirmed' => $row['is_confirmed'],
            'quoted_at' => $quote->quoted_at?->toIso8601String(),
            'valid_until' => $quote->valid_until?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function document(ShippingDocument $document): array
    {
        return [...$document->only(['id', 'type', 'size', 'source']), 'name' => $document->original_name, 'label' => __($document->typeLabel()), 'created_at' => $document->created_at?->toIso8601String()];
    }

    /** @return array<string, mixed> */
    public function trackingEvent(TrackingEvent $event): array
    {
        return [...$event->only(['id', 'status', 'description', 'location']), 'at' => $event->occurred_at?->toIso8601String()];
    }

    /** @return array<string, mixed> */
    public function auditEntry(ShippingAuditEntry $entry): array
    {
        return [
            ...$entry->only(['id', 'action', 'summary']),
            'person' => $entry->user?->name,
            'shipment' => $entry->relationLoaded('shipment') && $entry->shipment ? $entry->shipment->only(['id', 'reference']) : null,
            'old' => $entry->old_values,
            'new' => $entry->new_values,
            'at' => $entry->created_at?->toIso8601String(),
        ];
    }

    /** @param array<string, mixed> $row */
    public function remoteStatus(array $row): array
    {
        return ['provider' => $row['provider'], 'status' => $row['status'], 'label' => __($row['label']), 'fee' => $row['currency'] ? $this->money($row['fee'], $row['currency']) : null, 'currency' => $row['currency']];
    }

    /** @return array<string, mixed> */
    public function remoteArea(RemoteArea $area): array
    {
        return [
            ...$area->only(['id', 'country_code', 'postal_from', 'postal_to', 'city', 'status', 'currency', 'notes']),
            'provider' => $area->agent?->name ?? (CarrierAccount::CARRIERS[$area->carrier] ?? strtoupper((string) $area->carrier)),
            'label' => __(RemoteArea::statusLabel($area->status)),
            'fee' => $this->money($area->fee, $area->currency),
            'confirmed' => $area->verified_at !== null,
        ];
    }

    /** @return array<string, mixed> */
    public function agent(ShippingAgent $agent): array
    {
        return [
            ...$agent->only(['id', 'name', 'company_name', 'phone', 'whatsapp', 'carrier', 'currency', 'other_fee_label', 'dim_divisor', 'payment_status', 'is_active', 'notes']),
            ...array_map($this->number(...), $agent->only(['exchange_rate', 'fuel_surcharge_percent', 'weight_rounding_step'])),
            'other_fee' => $this->money($agent->other_fee, $agent->currency),
            'carrier_label' => $agent->carrierLabel(),
        ];
    }

    /** @return array<string, mixed> */
    public function chart(AgentRateChart $chart): array
    {
        return [
            ...$chart->only(['id', 'name', 'currency', 'status', 'source_type']),
            'file_name' => $chart->file_path ? ($chart->original_name ?: basename($chart->file_path)) : null,
            'effective_from' => $chart->effective_from?->toDateString(),
            'expires_on' => $chart->expires_on?->toDateString(),
            'is_expired' => $chart->isExpired(),
            'rows_count' => (int) $chart->rows_count,
            'rows' => $chart->rows->map(fn (AgentRateRow $row): array => [
                ...$row->only(['id', 'country_code', 'zone', 'transit_days']),
                'min_weight_kg' => $this->number($row->min_weight_kg),
                'max_weight_kg' => $this->number($row->max_weight_kg),
                'price' => $this->money($row->price, $chart->currency),
                'price_per_kg' => $this->money($row->price_per_kg, $chart->currency),
            ])->values(),
        ];
    }

    /** Which keys are filled in, never the keys themselves. */
    public function carrierAccount(CarrierAccount $account): array
    {
        $saved = array_keys(array_filter((array) $account->credentials, fn ($value): bool => filled($value)));

        return [
            ...$account->only(['id', 'name', 'carrier', 'account_number', 'environment', 'origin_name', 'origin_address_line1', 'origin_city', 'origin_state', 'origin_postal_code', 'origin_country_code', 'origin_phone', 'dim_divisor', 'is_active', 'booking_enabled', 'notes', 'last_error']),
            'carrier_label' => $account->carrierLabel(),
            'exchange_rate' => $this->number($account->exchange_rate),
            'weight_rounding_step' => $this->number($account->weight_rounding_step),
            'options' => (object) collect($account->options)->only(['pickup_type', 'goods_description', 'product_group', 'product_type', 'payment_type'])->all(),
            'saved_credentials' => $saved,
            'rate_gaps' => $account->liveRateGaps(),
            'booking_gaps' => $account->bookingGaps(),
            'last_success_at' => $account->last_success_at?->toIso8601String(),
            'last_error_at' => $account->last_error_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function invoiceRow(ShippingInvoice $invoice): array
    {
        return [
            ...$invoice->only(['id', 'invoice_number', 'currency', 'status', 'payment_status']),
            'provider' => $invoice->providerLabel(),
            'provider_key' => $this->providerKey($invoice->shipping_agent_id, $invoice->shipping_carrier_account_id),
            'invoice_date' => $invoice->invoice_date?->toDateString(),
            'due_date' => $invoice->due_date?->toDateString(),
            'is_overdue' => $invoice->isOverdue(),
            'total' => $invoice->amountDue(),
            'paid' => $this->money($invoice->paid_amount, $invoice->currency),
            'outstanding' => $invoice->outstanding(),
        ];
    }

    public function providerKey(?int $agentId, ?int $accountId): ?string
    {
        return $agentId ? 'agent:'.$agentId : ($accountId ? 'account:'.$accountId : null);
    }

    /** @return array<string, mixed> */
    public function invoiceLine(InvoiceLine $line, string $currency): array
    {
        return [
            ...$line->only(['id', 'tracking_number', 'reference', 'match_status', 'manually_linked', 'note']),
            'ship_date' => $line->ship_date?->toDateString(),
            'weight_kg' => $this->number($line->billed_weight_kg),
            'base_amount' => $this->money($line->base_amount, $currency),
            'total' => $this->money($line->total_amount, $currency),
            'charges' => $line->charges->map(fn (ShippingCharge $charge): array => ['label' => __($charge->reasonLabel()), 'amount' => $this->money($charge->amount, $currency)])->values(),
            'shipment' => $line->shipment ? [...$line->shipment->only(['id', 'reference']), 'needs_review' => (bool) $line->shipment->needs_review, 'review_reason' => $line->shipment->review_reason] : null,
        ];
    }

    /** @return array<string, mixed> */
    public function payment(ShippingPayment $payment): array
    {
        return [
            ...$payment->only(['id', 'currency', 'method', 'reference', 'notes']),
            'amount' => $this->money($payment->amount, $payment->currency),
            'method_label' => __($payment->methodLabel()),
            'provider' => $payment->providerLabel(),
            'paid_on' => $payment->paid_on?->toDateString(),
            'receipt_name' => $payment->receipt_path ? ($payment->receipt_original_name ?: basename($payment->receipt_path)) : null,
            'invoice' => $payment->relationLoaded('invoice') && $payment->invoice ? ['id' => $payment->invoice->id, 'number' => $payment->invoice->invoice_number] : null,
            'person' => $payment->recorder?->name,
        ];
    }

    /** @return array<string, mixed> */
    public function method(ShippingMethod $method): array
    {
        return [
            ...$method->only(['id', 'name', 'carrier', 'description', 'estimated_delivery_min_days', 'estimated_delivery_max_days', 'is_active', 'live_carrier_account_id', 'live_service_code', 'live_sync_error']),
            'round_up_to_kg' => $this->number($method->round_up_to_kg),
            'live_markup_percent' => $this->number($method->live_markup_percent),
            'live_markup_fixed' => $this->number($method->live_markup_fixed),
            'live_account' => $method->liveCarrierAccount?->name,
            'live_synced_at' => $method->live_synced_at?->toIso8601String(),
            'is_live' => $method->isLive(),
        ];
    }

    /** @return array<string, mixed> */
    public function zone(ShippingZone $zone, string $currency): array
    {
        return [
            ...$zone->only(['id', 'name', 'is_active']),
            'countries' => $zone->countries->pluck('country_code')->values(),
            'fuel_surcharge_percent' => $this->number($zone->fuel_surcharge_percent),
            'extra_charge' => $this->money($zone->extra_charge, $currency),
            'rates' => $zone->rates->sortBy([['shipping_method_id', 'asc'], ['min_weight_kg', 'asc']])->map(fn (ShippingRate $rate): array => [
                ...$rate->only(['id', 'shipping_method_id', 'is_active', 'is_sample']),
                'method' => $rate->method?->name,
                'min_weight_kg' => $this->number($rate->min_weight_kg),
                'max_weight_kg' => $this->number($rate->max_weight_kg),
                'price' => $this->money($rate->price, $rate->currency ?: $currency),
                'price_per_kg' => $this->money($rate->price_per_kg, $rate->currency ?: $currency),
                'currency' => $rate->currency ?: $currency,
            ])->values(),
        ];
    }

    /** @return array<string, bool> */
    public function abilities(User $user): array
    {
        return collect([
            'costs' => 'shipping.costs.view', 'manage' => 'shipping.shipments.manage', 'book' => 'shipping.bookings.create', 'void' => 'shipping.bookings.void',
            'quotes' => 'shipping.quotes.manage', 'approve' => 'shipping.quotes.approve', 'billing' => 'shipping.billing.manage', 'review' => 'shipping.billing.approve', 'see_billing' => 'shipping.billing.view', 'see_order' => 'commerce.orders.view', 'audit' => 'shipping.audit.view',
        ])->map(fn (string $permission): bool => $user->can($permission))->all();
    }
}
