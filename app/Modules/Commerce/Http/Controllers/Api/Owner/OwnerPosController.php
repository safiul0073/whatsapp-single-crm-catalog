<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\PosCheckoutRequest;
use App\Modules\Commerce\Http\Requests\PosContactAddressRequest;
use App\Modules\Commerce\Http\Requests\RecordOrderPaymentRequest;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderPayment;
use App\Modules\Commerce\Models\PosHeldSale;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderDocumentPresenter;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Services\OwnerOrderPresenter;
use App\Modules\Commerce\Services\PosCustomerAddressResolver;
use App\Modules\Commerce\Services\PosService;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Services\UnifiedOrderService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The counter of the owner web app: prices a cart, takes payments and prints receipts. */
class OwnerPosController extends Controller
{
    public function __construct(
        protected WorkspaceResolver $workspaces,
        protected PosService $pos,
        protected OwnerOrderPresenter $presenter,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $storeId = $this->workspaces->current($request->user())->id;
        $settings = StoreOrderSetting::forWorkspace($storeId);

        return response()->json(['data' => [
            'currency' => $settings->currency,
            'precision' => $settings->precision(),
            'retail' => StoreFeatures::retailEnabled($storeId),
            'wholesale' => StoreFeatures::wholesaleEnabled($storeId),
            'categories' => Category::query()->where('workspace_id', $storeId)->where('is_active', true)->whereHas('products', fn ($query) => $query->where('status', 'active'))
                ->orderBy('name')->get(['id', 'name'])->map(fn (Category $category): array => ['id' => $category->id, 'name' => $category->name])->all(),
            'payment_methods' => $this->pos->paymentMethods($storeId),
        ]]);
    }

    public function preview(PosCheckoutRequest $request, UnifiedOrderService $orders): JsonResponse
    {
        $store = $this->workspaces->current($request->user());
        $data = $this->pos->withDiscounts($store, $request->validated(), $request->user());
        $preview = $orders->preview($store, [...$data, 'source' => 'pos']);

        return response()->json(['data' => $this->presenter->preview($preview, array_keys(array_values($data['groups'])))]);
    }

    public function checkout(PosCheckoutRequest $request): JsonResponse
    {
        $store = $this->workspaces->current($request->user());
        $order = $this->pos->checkout($store, $this->pos->withDiscounts($store, $request->validated(), $request->user()), $request->user());
        $precision = $order->moneyPrecision();

        return response()->json(['message' => __('Sale :number saved.', ['number' => $order->number]), 'data' => [
            'id' => $order->id,
            'number' => $order->number,
            'currency' => $order->currency,
            'total' => $this->money($order, $order->total),
            'paid' => $order->paidAmount(),
            'balance_due' => $order->balanceDue(),
            'change' => OrderMoney::decimal((int) $order->payments->sum(fn (OrderPayment $payment): int => OrderMoney::minor($payment->change_amount ?? 0, $precision)), $precision),
            'needs_quote' => (bool) $order->shipping_quote_required,
        ]], 201);
    }

    public function storeAddress(PosContactAddressRequest $request, string $workspace, Contact $contact, PosCustomerAddressResolver $addresses): JsonResponse
    {
        $address = $addresses->saveContactAddress($contact, $request->validated());

        return response()->json(['message' => __('Address saved.'), 'data' => $address->only(['id', 'name', 'phone', 'line1', 'line2', 'city', 'state', 'postal_code', 'country', 'is_default'])], 201);
    }

    public function customerBalance(string $workspace, Contact $contact): JsonResponse
    {
        return response()->json(['data' => $this->pos->customerBalances($contact)]);
    }

    public function releaseHeldSale(Request $request, string $workspace, int $held): JsonResponse
    {
        PosHeldSale::query()->where('workspace_id', (int) $request->attributes->get('mobile_workspace_id'))->findOrFail($held)->delete();

        return response()->json(['message' => __('Held sale removed.'), 'data' => null]);
    }

    public function payment(RecordOrderPaymentRequest $request, string $workspace, Order $order): JsonResponse
    {
        abort_unless($order->source === 'pos', 404);
        $this->pos->recordPayment($order, $request->validated(), $request->user());

        return $this->saved($request, $order, __('Payment recorded.'));
    }

    public function pickup(Request $request, string $workspace, Order $order): JsonResponse
    {
        abort_unless($order->source === 'pos', 404);
        $this->pos->pickup($order);

        return $this->saved($request, $order, __('Pickup completed.'));
    }

    /** Everything the 80 mm receipt prints, already added up. */
    public function receipt(string $workspace, Order $order, OrderDocumentPresenter $documents): JsonResponse
    {
        $order->ensureInvoice();
        $document = $documents->present($documents->load($order));
        $methods = array_column($this->pos->paymentMethods($order->workspace_id), 'name', 'id');

        return response()->json(['data' => [
            'id' => $order->id,
            'number' => $order->number,
            'invoice_number' => $order->invoice_number,
            'created_at' => $order->created_at->toIso8601String(),
            'currency' => $order->currency,
            'source' => $order->source,
            'fulfillment_type' => $order->fulfillment_type,
            'brand' => $document['brand'],
            'customer' => ['name' => $document['customer']['name'], 'phone' => $document['customer']['phone']],
            'groups' => $document['groups']->map(fn (array $group): array => [
                'name' => $group['first']->product_name,
                'color' => $group['first']->attributes['color'] ?? null,
                'pieces' => $group['pieces'],
                'total' => $this->sum($order, $group['items']->pluck('line_total')->all()),
                'sizes' => $group['has_sizes'] ? $group['items']->map(fn ($item): array => ['size' => $item->attributes['size'] ?? '—', 'quantity' => (int) $item->quantity])->all() : [],
            ])->all(),
            'subtotal' => $this->money($order, $order->subtotal),
            'discount' => $this->money($order, $order->discount_amount ?? 0),
            'shipping' => $order->shipping_quote_required ? null : $this->money($order, $order->shipping_amount ?? 0),
            'total' => $this->money($order, $order->total),
            'paid' => $order->paidAmount(),
            'balance_due' => $order->balanceDue(),
            'payments' => $order->payments->map(fn (OrderPayment $payment): array => [
                'id' => $payment->id,
                'method' => $methods[$payment->method] ?? str($payment->method)->headline()->toString(),
                'reference' => $payment->reference,
                'staff' => $payment->staff?->name,
                'recorded_at' => $payment->recorded_at?->toIso8601String(),
                'amount' => $this->money($order, $payment->amount),
                'tendered' => $this->money($order, $payment->tendered_amount),
                'change' => $this->money($order, $payment->change_amount),
            ])->all(),
        ]]);
    }

    /** @param  list<mixed>  $amounts */
    protected function sum(Order $order, array $amounts): string
    {
        $precision = $order->moneyPrecision();

        return OrderMoney::decimal(array_sum(array_map(fn (mixed $amount): int => OrderMoney::minor($amount ?? 0, $precision), $amounts)), $precision);
    }

    protected function money(Order $order, mixed $amount): ?string
    {
        return $amount === null ? null : $this->sum($order, [$amount]);
    }

    protected function saved(Request $request, Order $order, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'data' => $this->presenter->detail($order->refresh(), $request->user())]);
    }
}
