<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\Api\Owner\OwnerOrderLookupRequest;
use App\Modules\Commerce\Http\Requests\Api\Owner\OwnerOrderPreviewRequest;
use App\Modules\Commerce\Http\Requests\CreateUnifiedOrderRequest;
use App\Modules\Commerce\Http\Requests\UpdateOrderRequest;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderFormService;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Services\OwnerOrderPresenter;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Services\UnifiedOrderService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Workspaces\Models\Workspace;
use Closure;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** New order, confirm details and edit order in the owner web app. Prices and totals always come from the server. */
class OwnerOrderFormController extends Controller
{
    private const PRODUCTS = 20;

    private const CONTACTS = 10;

    public function __construct(
        protected WorkspaceResolver $workspaces,
        protected UnifiedOrderService $orders,
        protected OrderFormService $forms,
        protected OwnerOrderPresenter $presenter,
    ) {}

    public function create(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->options($this->currentStore($request))]);
    }

    /** A WhatsApp catalog order whose sizes, boxes or address staff still have to confirm. */
    public function completeForm(Request $request, string $workspace, Order $order): JsonResponse
    {
        $this->assertCanComplete($order);

        return response()->json(['data' => $this->options($this->currentStore($request)) + [
            'number' => $order->number,
            'contact' => $order->contact ? $this->contact($order->contact) : null,
            'customer' => $order->customer_snapshot ? collect($order->customer_snapshot)->only(['name', 'phone', 'email'])->all() : null,
            'address' => $order->shipping_address ?: null,
            'requested' => $order->items->map(fn ($item): array => ['name' => $item->product_name, 'sku' => $item->sku, 'quantity' => $item->quantity])->all(),
        ]]);
    }

    public function edit(Request $request, string $workspace, Order $order): JsonResponse
    {
        $this->assertEditable($order);
        $store = $this->currentStore($request);
        $order->load(['groups', 'items', 'contact']);
        $products = $this->sellable($store, fn (Builder $query) => $query->whereKey($order->groups->pluck('product_id')->filter()->unique()->values()));
        $lines = $this->forms->editLines($store, $order, $products->pluck('id')->all());

        return response()->json(['data' => $this->options($store) + [
            'number' => $order->number,
            'version' => $order->updated_at?->timestamp,
            'currency' => $order->currency,
            'is_paid' => $order->payment_state === 'paid' || $order->inventory_adjusted_at !== null,
            'has_packed_boxes' => $order->boxes()->whereNotNull('packed_at')->exists(),
            'products' => $products->values(),
            'groups' => $lines['groups'],
            'boxes' => $lines['boxes'],
            'templates' => $lines['templates'],
            'unavailable' => $lines['unavailable'],
        ]]);
    }

    /** Finds products by name or SKU, twenty at a time. */
    public function products(OwnerOrderLookupRequest $request): JsonResponse
    {
        $store = $this->currentStore($request);
        $like = $request->like();
        $page = $request->integer('page', 1);
        $products = $this->sellable($store, fn (Builder $query) => $query
            ->when(! StoreFeatures::retailEnabled($store->id), fn (Builder $wholesale) => $wholesale->where('ws_enabled', true)->whereIn('selling_mode', ['wholesale', 'both']))
            ->when($like, fn (Builder $found) => $found->where(fn (Builder $match) => $match->whereLike('name', $like)
                ->orWhereLike('sku', $like)
                ->orWhereHas('variants', fn (Builder $variant) => $variant->whereLike('sku', $like))))
            ->orderBy('name')->orderBy('id')->offset(($page - 1) * self::PRODUCTS)->limit(self::PRODUCTS + 1));

        return response()->json(['data' => $products->take(self::PRODUCTS)->values(), 'meta' => ['more' => $products->count() > self::PRODUCTS]]);
    }

    public function contacts(OwnerOrderLookupRequest $request): JsonResponse
    {
        $like = $request->like();
        $contacts = Contact::query()->where('workspace_id', $this->currentStore($request)->id)
            ->when($like, fn (Builder $query) => $query->where(fn (Builder $match) => $match->whereLike('name', $like)->orWhereLike('phone', $like)->orWhereLike('email', $like)))
            ->orderBy('name')->limit(self::CONTACTS)->get();

        return response()->json(['data' => $contacts->map(fn (Contact $contact): array => $this->contact($contact))->all()]);
    }

    public function preview(OwnerOrderPreviewRequest $request): JsonResponse
    {
        $data = $this->withoutDiscounts($request->validated());

        return response()->json(['data' => $this->presenter->preview($this->orders->preview($this->currentStore($request), $data), $this->rows($request, count($data['groups'])))]);
    }

    public function store(CreateUnifiedOrderRequest $request): JsonResponse
    {
        $data = ['source' => 'manual'] + $this->withoutDiscounts($request->validated());

        return $this->saved($this->orders->create($this->currentStore($request), $data), __('Order saved.'), 201);
    }

    public function complete(CreateUnifiedOrderRequest $request, string $workspace, Order $order): JsonResponse
    {
        $this->assertCanComplete($order);
        $this->orders->completeRequest($order, $this->currentStore($request), $this->withoutDiscounts($request->validated()));

        return $this->saved($order, __('Order details confirmed.'));
    }

    public function previewEdit(UpdateOrderRequest $request, string $workspace, Order $order): JsonResponse
    {
        $this->assertEditable($order);
        $data = $request->validated();
        $preview = $this->orders->previewEdit($order, $this->currentStore($request), $data);

        return response()->json(['data' => $this->presenter->preview($preview, $this->rows($request, count($data['groups'] ?? [])), $order)]);
    }

    public function update(UpdateOrderRequest $request, string $workspace, Order $order): JsonResponse
    {
        $this->assertEditable($order);
        $this->orders->updateOrder($order, $this->currentStore($request), $request->validated());

        return $this->saved($order, __('Order updated.'));
    }

    /**
     * One form row can hold several sizes, each sent as its own line. "rows" says which row a line belongs to.
     *
     * @return list<int>
     */
    protected function rows(Request $request, int $lineCount): array
    {
        $rows = array_values(array_filter((array) $request->input('rows'), 'is_numeric'));

        return $lineCount > 0 && count($rows) === $lineCount ? array_map(intval(...), $rows) : array_keys(array_fill(0, $lineCount, null));
    }

    protected function currentStore(Request $request): Workspace
    {
        return $this->workspaces->current($request->user());
    }

    protected function assertEditable(Order $order): void
    {
        if (! $order->isEditable()) {
            throw ValidationException::withMessages(['order' => __('This order can no longer be edited.')]);
        }
    }

    protected function assertCanComplete(Order $order): void
    {
        if ($order->status !== 'needs_details' || $order->source !== 'native_whatsapp' || $order->groups()->exists()) {
            throw ValidationException::withMessages(['order' => __('This request has already been completed.')]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function withoutDiscounts(array $data): array
    {
        unset($data['adjustments'], $data['customer_reference']);

        return $data;
    }

    /** @return array{currency: string, retail: bool, wholesale: bool} */
    protected function options(Workspace $store): array
    {
        return [
            'currency' => StoreOrderSetting::forWorkspace($store->id)->currency,
            'retail' => StoreFeatures::retailEnabled($store->id),
            'wholesale' => StoreFeatures::wholesaleEnabled($store->id),
        ];
    }

    /** @return Collection<int, array<string, mixed>> */
    protected function sellable(Workspace $store, Closure $filter): Collection
    {
        $precision = StoreOrderSetting::forWorkspace($store->id)->precision();

        return $this->forms->products($store, $filter)->map(fn (array $product): array => array_replace($product, [
            'price' => $product['price'] === null ? null : OrderMoney::decimal(OrderMoney::minor($product['price'], $precision), $precision),
            'variants' => collect($product['variants'])->map(fn (array $variant): array => collect($variant)->except('price')->all())->values(),
            'ratios' => (object) $product['ratios'],
        ]));
    }

    /** @return array<string, mixed> */
    protected function contact(Contact $contact): array
    {
        return $contact->only(['id', 'name', 'phone', 'email', 'city', 'country']) + ['address' => $contact->custom_fields['address'] ?? null];
    }

    protected function saved(Order $order, string $message, int $status = 200): JsonResponse
    {
        return response()->json(['message' => $message, 'data' => ['id' => $order->id, 'number' => $order->number]], $status);
    }
}
