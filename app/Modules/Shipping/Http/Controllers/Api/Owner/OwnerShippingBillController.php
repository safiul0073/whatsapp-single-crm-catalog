<?php

namespace App\Modules\Shipping\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use App\Modules\Shipping\Http\Controllers\User\BillingController;
use App\Modules\Shipping\Http\Controllers\User\InvoiceController;
use App\Modules\Shipping\Http\Controllers\User\PaymentController;
use App\Modules\Shipping\Models\CarrierAccount;
use App\Modules\Shipping\Models\InvoiceLine;
use App\Modules\Shipping\Models\Shipment;
use App\Modules\Shipping\Models\ShippingAgent;
use App\Modules\Shipping\Models\ShippingCharge;
use App\Modules\Shipping\Models\ShippingInvoice;
use App\Modules\Shipping\Models\ShippingPayment;
use App\Modules\Shipping\Services\OwnerShippingPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** What couriers and agents charge the store, and what the store has paid them. */
class OwnerShippingBillController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(private OwnerShippingPresenter $present) {}

    public function shipments(): JsonResponse
    {
        $page = $this->panelData([BillingController::class, 'index']);

        return $this->page($page['shipments'], fn (Shipment $shipment): array => [
            ...$shipment->only(['id', 'reference', 'status', 'currency', 'payment_status', 'needs_review', 'review_reason']),
            'order' => $shipment->order?->only(['id', 'number']),
            'provider' => $shipment->providerLabel(),
            'estimated' => $this->present->money($shipment->estimated_cost, $shipment->currency),
            'approved' => $this->present->money($shipment->approved_cost, $shipment->currency),
            'billed' => $this->present->money($shipment->final_cost, $shipment->currency),
            'variance' => $page['variances'][$shipment->id] ?? null,
            'charges' => $shipment->charges->map(fn (ShippingCharge $charge): string => __($charge->reasonLabel()))->values(),
        ]);
    }

    public function invoices(): JsonResponse
    {
        $page = $this->panelData([InvoiceController::class, 'index']);

        return $this->page($page['invoices'], fn (ShippingInvoice $invoice): array => [
            ...$this->present->invoiceRow($invoice),
            'lines_count' => (int) $invoice->lines_count,
            'open_lines' => (int) $invoice->open_lines_count,
        ], ['can_manage' => $page['canManage']]);
    }

    /** Who can send the store a bill. */
    public function createInvoice(): JsonResponse
    {
        $page = $this->panelData([InvoiceController::class, 'create']);

        return response()->json(['data' => [
            'providers' => [
                ...$this->providers($page['agents'], $page['carrierAccounts']),
                ...collect(CarrierAccount::CARRIERS)->map(fn (string $label, string $carrier): array => ['value' => 'carrier:'.$carrier, 'label' => __(':carrier direct', ['carrier' => $label]), 'currency' => null])->values(),
            ],
            'currency' => $page['storeCurrency'],
        ]]);
    }

    public function invoice(ShippingInvoice $invoice): JsonResponse
    {
        $page = $this->panelData([InvoiceController::class, 'show'], ['invoice' => $invoice]);

        return response()->json(['data' => [
            ...$this->present->invoiceRow($invoice),
            'exchange_rate' => $this->present->number($invoice->exchange_rate),
            'stated_total' => $this->present->money($invoice->stated_total, $invoice->currency),
            'lines_total' => $this->present->money($invoice->lines_total, $invoice->currency),
            'total_mismatch' => $invoice->totalMismatch(),
            'store_currency' => $page['storeCurrency'],
            'notes' => $invoice->notes,
            'file_name' => $invoice->file_path ? ($invoice->original_name ?: basename($invoice->file_path)) : null,
            'uploaded_by' => $invoice->uploader?->name,
            'reconciled_at' => $invoice->reconciled_at?->toIso8601String(),
            'lines' => $invoice->lines->map(fn (InvoiceLine $line): array => $this->present->invoiceLine($line, $invoice->currency))->values(),
            'payments' => $invoice->payments->map($this->present->payment(...))->values(),
            'linkable' => $page['linkable']->map(fn (Shipment $shipment): array => $shipment->only(['id', 'reference', 'tracking_number']))->values(),
            'reasons' => collect(ShippingCharge::REASONS)->map(fn (string $label): string => __($label)),
            'can_manage' => $page['canManage'],
        ]]);
    }

    public function payments(): JsonResponse
    {
        $page = $this->panelData([PaymentController::class, 'index']);

        return $this->page($page['payments'], $this->present->payment(...), [
            'balances' => $page['balances']->map(fn (array $row): array => [
                ...$row['agent']->only(['id', 'name', 'currency', 'payment_status']), 'balance' => $row['balance'], 'open_invoices' => $row['open_invoices'],
            ])->values(),
            'providers' => $this->providers($page['agents'], $page['carrierAccounts']),
            'open_invoices' => $page['openInvoices']->filter(fn (ShippingInvoice $invoice): bool => $invoice->shipping_agent_id || $invoice->shipping_carrier_account_id)->map($this->present->invoiceRow(...))->values(),
            'methods' => collect(ShippingPayment::METHODS)->map(fn (string $label): string => __($label)),
            'currency' => $page['defaults']['currency'],
            'can_manage' => $page['canManage'],
        ]);
    }

    public function statement(Request $request, ShippingAgent $agent): JsonResponse
    {
        $page = $this->panelData([PaymentController::class, 'statement'], ['agent' => $agent]);
        $statement = $page['statement'];

        return response()->json(['data' => [
            'agent' => $agent->only(['id', 'name', 'company_name', 'currency', 'payment_status']),
            'from' => $page['from']->toDateString(),
            'to' => $page['to']->toDateString(),
            ...collect($statement)->only(['opening', 'closing', 'billed', 'paid'])->all(),
            'entries' => $statement['entries']->map(fn (array $entry): array => [
                ...collect($entry)->only(['type', 'description', 'debit', 'credit', 'balance'])->all(),
                'date' => $entry['date']->toDateString(),
                'invoice_id' => $entry['type'] === 'invoice' ? $entry['model']->id : $entry['model']->shipping_invoice_id,
            ])->values(),
        ]]);
    }

    /**
     * @param  Collection<int, ShippingAgent>  $agents
     * @param  Collection<int, CarrierAccount>  $accounts
     * @return list<array{value: string, label: string, currency: string|null}>
     */
    private function providers(Collection $agents, Collection $accounts): array
    {
        return [
            ...$agents->map(fn (ShippingAgent $agent): array => ['value' => 'agent:'.$agent->id, 'label' => $agent->name, 'currency' => $agent->currency]),
            ...$accounts->map(fn (CarrierAccount $account): array => ['value' => 'account:'.$account->id, 'label' => $account->name.' ('.$account->carrierLabel().')', 'currency' => null]),
        ];
    }
}
