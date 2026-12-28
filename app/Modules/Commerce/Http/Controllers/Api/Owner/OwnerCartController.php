<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\OwnerCartItemRequest;
use App\Modules\Commerce\Http\Requests\OwnerCartOrderRequest;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OwnerCustomerPresenter;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Services\CartService;
use App\Modules\Commerce\Storefront\Services\OpenCartService;
use App\Modules\Commerce\Storefront\Services\StaffCartOrderService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Open storefront carts in the owner web app: see them, change them and place the order for the shopper. Products to add come from CartController. */
class OwnerCartController extends Controller
{
    public function __construct(protected CartService $carts, protected OpenCartService $openCarts, protected OwnerCustomerPresenter $presenter) {}

    public function index(Request $request): JsonResponse
    {
        $storeId = (int) $request->attributes->get('mobile_workspace_id');
        $who = in_array($request->query('who'), ['customers', 'guests'], true) ? $request->query('who') : 'all';
        $carts = $this->openCarts->list($storeId, $who, mb_substr(trim((string) $request->query('search', '')), 0, 100));
        $presence = $this->openCarts->presence($carts->getCollection());
        $values = $this->carts->subtotals($storeId, $carts->getCollection()->toBase()->mapWithKeys(fn (Cart $cart): array => [$cart->id => $presence[$cart->id]['country']]));

        return response()->json([
            'data' => $carts->getCollection()->map(fn (Cart $cart): array => [
                'id' => $cart->id,
                'customer' => $cart->customer ? $this->presenter->person($cart->customer) : null,
                'online' => $presence[$cart->id]['online'],
                'last_seen' => $presence[$cart->id]['last_seen']?->toIso8601String(),
                'items' => (int) $cart->items_count,
                'pieces' => (int) $cart->pieces,
                'value' => $values[$cart->id],
                'last_changed' => $cart->last_changed?->toIso8601String(),
                'expires_at' => $cart->expires_at->toIso8601String(),
            ])->values(),
            'meta' => [
                'stats' => $this->openCarts->stats($storeId),
                'currency' => StoreOrderSetting::forWorkspace($storeId)->currency,
                'page' => $carts->currentPage(),
                'pages' => $carts->lastPage(),
                'from' => $carts->firstItem(),
                'to' => $carts->lastItem(),
                'total' => $carts->total(),
            ],
        ]);
    }

    public function show(Request $request, string $workspace, Cart $cart): JsonResponse
    {
        $this->assertOpen($cart);

        return response()->json(['data' => $this->cart($request, $cart)]);
    }

    public function addItem(OwnerCartItemRequest $request, string $workspace, Cart $cart): JsonResponse
    {
        return $this->change($request, $cart, fn (Cart $locked) => $this->carts->addRetail($locked, $request->integer('variant_id'), $request->integer('quantity')), __('Product added to the cart.'));
    }

    public function updateItem(OwnerCartItemRequest $request, string $workspace, Cart $cart, int $item): JsonResponse
    {
        return $this->change($request, $cart, fn (Cart $locked) => $this->carts->setRetailQuantity($locked, $item, $request->integer('quantity')), __('Quantity updated.'));
    }

    public function destroyItem(Request $request, string $workspace, Cart $cart, int $item): JsonResponse
    {
        return $this->change($request, $cart, fn (Cart $locked) => $this->carts->removeLine($locked, $item), __('Item removed from the cart.'));
    }

    public function destroyGroup(Request $request, string $workspace, Cart $cart, int $group): JsonResponse
    {
        return $this->change($request, $cart, fn (Cart $locked) => $this->carts->removeGroup($locked, $group), __('Pack removed from the cart.'));
    }

    public function clear(Request $request, string $workspace, Cart $cart): JsonResponse
    {
        return $this->change($request, $cart, fn (Cart $locked) => $this->carts->clear($locked), __('Cart cleared.'));
    }

    /** What staff choose from before ordering for the shopper: saved addresses and payment methods. */
    public function order(Request $request, string $workspace, Cart $cart): JsonResponse
    {
        $this->assertOpen($cart);
        abort_unless($cart->items()->exists(), 422, __('This cart is empty.'));
        $cart->load('customer.addresses');

        return response()->json(['data' => [
            ...$this->cart($request, $cart),
            'country' => $this->openCarts->presence(collect([$cart]))[$cart->id]['country'],
            'addresses' => collect($cart->customer?->addresses)->sortByDesc('is_default')->map($this->presenter->address(...))->values(),
            'payment_methods' => collect(StoreOrderSetting::paymentMethods($cart->workspace_id, true))->map(fn (array $method): array => ['id' => (string) $method['id'], 'name' => $method['name'] ?? $method['id']])->values(),
        ]]);
    }

    public function previewOrder(OwnerCartOrderRequest $request, string $workspace, Cart $cart, StaffCartOrderService $orders): JsonResponse
    {
        $this->assertOpen($cart);

        return response()->json(['data' => $orders->preview($cart, $request->validated())]);
    }

    public function storeOrder(OwnerCartOrderRequest $request, string $workspace, Cart $cart, StaffCartOrderService $orders): JsonResponse
    {
        $this->assertOpen($cart);
        $order = $orders->place($cart, $request->validated(), $request->user());

        return response()->json(['message' => __('Order :number placed for the customer.', ['number' => $order->number]), 'data' => ['id' => $order->id, 'number' => $order->number]], 201);
    }

    /**
     * @param  Closure(Cart): mixed  $change
     */
    private function change(Request $request, Cart $cart, Closure $change, string $message): JsonResponse
    {
        $this->assertOpen($cart);
        $this->carts->change($cart, $change);

        return response()->json(['message' => $message, 'data' => $this->cart($request, $cart->refresh())]);
    }

    /** @return array<string, mixed> */
    private function cart(Request $request, Cart $cart): array
    {
        $cart->loadMissing('customer.contact');
        $manages = $request->user()->can('commerce.customers.manage');

        return [
            ...$this->presenter->cart($cart, $this->openCarts->details($cart)),
            'customer' => $cart->customer ? $this->presenter->person($cart->customer) : null,
            'can' => [
                'manage' => $manages,
                'add' => $manages && StoreFeatures::retailEnabled($cart->workspace_id),
                'order' => $request->user()->can('commerce.orders.create'),
            ],
        ];
    }

    private function assertOpen(Cart $cart): void
    {
        abort_if($cart->completed_at !== null || $cart->expires_at->isPast(), 404, __('This cart was already ordered or has expired.'));
    }
}
