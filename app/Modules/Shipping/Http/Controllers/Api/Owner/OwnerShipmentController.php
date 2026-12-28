<?php

namespace App\Modules\Shipping\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use App\Modules\Shipping\Http\Controllers\User\RemoteAreaController;
use App\Modules\Shipping\Http\Controllers\User\ShipmentController;
use App\Modules\Shipping\Http\Controllers\User\ToolsController;
use App\Modules\Shipping\Http\Requests\CalculatorRequest;
use App\Modules\Shipping\Models\CarrierAccount;
use App\Modules\Shipping\Models\RemoteArea;
use App\Modules\Shipping\Models\Shipment;
use App\Modules\Shipping\Models\ShippingAgent;
use App\Modules\Shipping\Models\ShippingCharge;
use App\Modules\Shipping\Models\ShippingQuote;
use App\Modules\Shipping\Services\OwnerShippingPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class OwnerShipmentController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(private OwnerShippingPresenter $present) {}

    public function overview(): JsonResponse
    {
        $page = $this->panelData([ShipmentController::class, 'overview']);
        $rows = fn (Collection $shipments): Collection => $shipments->map(fn (Shipment $shipment): array => $this->present->shipmentRow($shipment, $page['canViewCosts']))->values();

        return response()->json(['data' => ['counts' => $page['counts'], 'needs_review' => $rows($page['needsReview']), 'recent' => $rows($page['recent'])]]);
    }

    public function index(Request $request): JsonResponse
    {
        $page = $this->panelData([ShipmentController::class, 'index']);

        return $this->page($page['shipments'], fn (Shipment $shipment): array => $this->present->shipmentRow($shipment, $page['canViewCosts']), [
            'shows_costs' => $page['canViewCosts'],
            'can_manage' => $request->user()->can('shipping.shipments.manage'),
        ]);
    }

    /** Orders a new shipment can be made for. */
    public function create(): JsonResponse
    {
        $page = $this->panelData([ShipmentController::class, 'create']);

        return response()->json(['data' => $page['orders']->map(fn (Order $order): array => [
            ...$order->only(['id', 'number', 'status']),
            'customer' => $order->shipping_address['name'] ?? $order->customer_snapshot['name'] ?? null,
            'pieces' => (int) $order->pieces,
            'shipments' => (int) ($page['shipmentCounts'][$order->id] ?? 0),
            'created_at' => $order->created_at?->toIso8601String(),
        ])->values()]);
    }

    public function show(Request $request, Shipment $shipment): JsonResponse
    {
        $page = $this->panelData([ShipmentController::class, 'show'], ['shipment' => $shipment]);
        $can = $this->present->abilities($request->user());
        $currency = $shipment->currency;

        return response()->json(['data' => [
            ...$this->present->shipmentRow($shipment, $can['costs']),
            ...$shipment->only(['phone', 'state', 'postal_code', 'address_line1', 'address_line2', 'address_type', 'total_sets', 'total_pieces', 'notes', 'carrier', 'service', 'tracking_url', 'tracking_error', 'booking_source']),
            'address_complete' => $shipment->hasCompleteAddress(),
            'exception_reason' => $shipment->status === 'exception' ? $shipment->exception_reason : null,
            'booked_by' => $shipment->booker?->name,
            'booked_at' => $shipment->booked_at?->toIso8601String(),
            'shipped_at' => $shipment->shipped_at?->toIso8601String(),
            'delivered_at' => $shipment->delivered_at?->toIso8601String(),
            'tracking_synced_at' => $shipment->tracking_synced_at?->toIso8601String(),
            'cartons' => $shipment->cartons->map($this->present->carton(...))->values(),
            'weight' => $page['weight'] ? $this->present->weight($page['weight']) : null,
            'quotes' => $page['quotes']->map(fn (array $row): array => $this->present->quote($row, $currency))->values(),
            'approved_quote_id' => $can['costs'] ? $shipment->approved_quote_id : null,
            'is_approved' => $shipment->approved_quote_id !== null,
            'approved_by' => $can['costs'] ? $shipment->approver?->name : null,
            'providers' => $can['quotes'] ? $this->providers($page['agents'], $page['carrierAccounts']) : [],
            'reasons' => collect(ShippingCharge::REASONS)->map(fn (string $label): string => __($label)),
            'billing' => $can['see_billing'] && $shipment->approved_quote_id ? $this->billing($shipment, $page['variance']) : null,
            'booking' => $this->booking($shipment, $page, $request->user()),
            'void_request' => $shipment->wasBookedThroughApi() && $shipment->hasPendingVoidRequest() ? ['person' => $shipment->voidRequester?->name, 'reason' => $shipment->void_reason] : null,
            'can_request_void' => $can['manage'] && $shipment->wasBookedThroughApi() && $shipment->status === 'booked' && ! $shipment->hasPendingVoidRequest(),
            'can_refresh_tracking' => $can['manage'] && $shipment->tracking_number && in_array($shipment->status, Shipment::TRACKABLE_STATUSES, true) && isset(CarrierAccount::CARRIERS[(string) $shipment->carrier]),
            'tracking' => $shipment->trackingEvents->map($this->present->trackingEvent(...))->values(),
            'documents' => $shipment->documents->map($this->present->document(...))->values(),
            'remote_areas' => $page['remoteStatuses']->map(fn (array $row): array => $this->present->remoteStatus($can['costs'] ? $row : ['currency' => null] + $row))->values(),
            'products' => $this->products($shipment->order),
            'siblings' => $page['siblings']->map(fn (Shipment $sibling): array => $sibling->only(['id', 'reference', 'status']))->values(),
            'audit' => $page['auditEntries']->map($this->present->auditEntry(...))->values(),
            'can' => $can,
        ]]);
    }

    public function comparison(): JsonResponse
    {
        $page = $this->panelData([ToolsController::class, 'comparison']);

        return $this->page($page['shipments'], function (Shipment $shipment): array {
            $lowest = $shipment->quotes->where('status', '!=', 'rejected')->reject->isExpired()->sortBy(fn (ShippingQuote $quote): float => (float) $quote->total_store)->first();

            return [
                ...$shipment->only(['id', 'reference', 'status', 'city', 'postal_code', 'country_code', 'currency']),
                'quotes' => (int) $shipment->quotes_count,
                'lowest' => $lowest ? ['provider' => $lowest->providerLabel(), 'amount' => $this->present->money($lowest->total_store, $shipment->currency), 'is_confirmed' => $lowest->isConfirmedPrice()] : null,
                'approved' => $shipment->approvedQuote ? ['provider' => $shipment->approvedQuote->providerLabel(), 'amount' => $this->present->money($shipment->approved_cost, $shipment->currency)] : null,
            ];
        });
    }

    /** What the typed cartons would weigh with each courier's own rule. */
    public function calculate(CalculatorRequest $request): JsonResponse
    {
        $page = $this->panelData([ToolsController::class, 'calculate'], ['request' => $request]);

        return response()->json(['data' => $page['cartons'] === [] ? [] : $page['results']->map(fn (array $result): array => ['name' => $result['name'], ...$this->present->weight($result)])->values()]);
    }

    public function remoteAreas(): JsonResponse
    {
        $page = $this->panelData([RemoteAreaController::class, 'index']);

        return $this->page($page['areas'], $this->present->remoteArea(...), [
            'results' => $page['results']?->map($this->present->remoteStatus(...)),
            'providers' => [
                ...collect($page['carriers'])->map(fn (string $label, string $carrier): array => ['value' => 'carrier:'.$carrier, 'label' => $label])->values(),
                ...$page['canManage'] ? $page['agents']->map(fn (ShippingAgent $agent): array => ['value' => 'agent:'.$agent->id, 'label' => $agent->name])->values() : [],
            ],
            'statuses' => collect(RemoteArea::STATUSES)->map(fn (string $label): string => __($label)),
            'can_manage' => $page['canManage'],
        ]);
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
            ...collect(CarrierAccount::CARRIERS)->map(fn (string $label, string $carrier): array => ['value' => 'carrier:'.$carrier, 'label' => __(':carrier direct', ['carrier' => $label]), 'currency' => null])->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function billing(Shipment $shipment, ?string $variance): array
    {
        $billedCurrency = $shipment->billed_currency ?: $shipment->currency;

        return [
            'estimated' => $this->present->money($shipment->estimated_cost, $shipment->currency),
            'approved' => $this->present->money($shipment->approved_cost, $shipment->currency),
            'final' => $this->present->money($shipment->final_cost, $shipment->currency),
            'variance' => $variance,
            'billed_amount' => $this->present->money($shipment->billed_amount, $billedCurrency),
            'billed_currency' => $shipment->billed_currency ?: ($shipment->approvedQuote?->currency ?? $shipment->currency),
            'billed_exchange_rate' => $this->present->number($shipment->billed_exchange_rate),
            'payment_status' => $shipment->payment_status,
            'charges' => $shipment->charges->map(fn (ShippingCharge $charge): array => ['reason' => $charge->reason, 'label' => __($charge->reasonLabel()), 'amount' => $this->present->money($charge->amount, $billedCurrency)])->values(),
        ];
    }

    /**
     * Booking with the courier's own system, when this shipment was approved on one of the store's accounts.
     *
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>|null
     */
    private function booking(Shipment $shipment, array $page, User $user): ?array
    {
        if (! $user->can('shipping.bookings.create') || $shipment->tracking_number || ! $shipment->approved_quote_id || ! $shipment->carrierAccount || $shipment->agent) {
            return null;
        }

        return ['account' => $shipment->carrierAccount->name, 'environment' => $shipment->carrierAccount->environment, 'courier' => $shipment->carrierLabel(), 'service' => $shipment->service, 'blockers' => array_values($page['bookingBlockers'])];
    }

    /** @return list<array<string, mixed>> */
    private function products(?Order $order): array
    {
        return collect($order?->items ?? [])->map(fn ($item): array => [
            'name' => $item->product_name,
            'details' => collect($item->attributes ?? [])->filter(fn ($value): bool => is_scalar($value) && filled($value))->values()->implode(' · '),
            'quantity' => (int) $item->quantity,
            'image_url' => $item->productImages()[0]['url'] ?? null,
        ])->values()->all();
    }
}
