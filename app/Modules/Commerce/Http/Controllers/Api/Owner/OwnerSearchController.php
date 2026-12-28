<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Commerce\Http\Requests\Api\Owner\OwnerSearchRequest;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\PlansSubscriptions\Services\PlanFeatureGate;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/** Quick search over one store's orders, products and customers. Each group needs its own permission. */
class OwnerSearchController extends Controller
{
    private const LIMIT = 5;

    public function __construct(protected WorkspaceResolver $workspaces, protected PlanFeatureGate $plans) {}

    public function __invoke(OwnerSearchRequest $request): JsonResponse
    {
        $user = $request->user();
        $storeId = $this->workspaces->current($user)->id;
        $like = '%'.addcslashes($request->validated('q'), '\\%_').'%';
        $may = fn (string $permission, string $page): bool => $user->can($permission) && $this->plans->allowsRoute($storeId, $page);

        return response()->json(['data' => array_values(array_filter([
            $may('commerce.orders.view', 'user.commerce.orders.index') ? $this->orders($storeId, $like, $user) : null,
            $may('commerce.products.view', 'user.commerce.products.index') ? $this->products($storeId, $like, $user) : null,
            $may('commerce.customers.view', 'user.commerce.customers.index') ? $this->customers($storeId, $like) : null,
        ], fn (?array $group): bool => $group !== null && $group['items'] !== []))]);
    }

    /** @return array<string, mixed> */
    protected function orders(int $storeId, string $like, User $user): array
    {
        $showsCustomer = $user->can('commerce.orders.customer.view');
        $orders = Order::query()->with('contact:id,name')->where('workspace_id', $storeId)
            ->where(fn (Builder $query) => $query->whereLike('number', $like)
                ->orWhereLike('tracking_code', $like)
                ->orWhereLike('tracking_number', $like)
                ->when($showsCustomer, fn (Builder $query) => $query
                    ->orWhereLike('customer_snapshot->name', $like)
                    ->orWhereLike('customer_snapshot->phone', $like)
                    ->orWhereLike('customer_snapshot->email', $like)
                    ->orWhereHas('contact', fn (Builder $contact) => $this->contactMatches($contact, $like))))
            ->latest()->limit(self::LIMIT)->get();

        return $this->group('orders', __('Orders'), $orders->map(fn (Order $order): array => [
            'id' => $order->id,
            'title' => $order->number,
            'subtitle' => implode(' · ', array_filter([
                $showsCustomer ? ($order->contact?->name ?: ($order->customer_snapshot['name'] ?? null)) : null,
                __((string) str($order->status)->replace('_', ' ')->ucfirst()),
            ])),
            'url' => route('user.commerce.orders.show', $order),
        ])->all());
    }

    /** @return array<string, mixed> */
    protected function products(int $storeId, string $like, User $user): array
    {
        $edits = $user->can('commerce.products.manage');
        $products = Product::query()->where('workspace_id', $storeId)
            ->where(fn (Builder $query) => $query->whereLike('name', $like)
                ->orWhereLike('sku', $like)
                ->orWhereHas('variants', fn (Builder $variant) => $variant->whereLike('sku', $like)))
            ->latest()->limit(self::LIMIT)->get(['id', 'workspace_id', 'name', 'sku', 'selling_mode']);

        return $this->group('products', __('Products'), $products->map(fn (Product $product): array => [
            'id' => $product->id,
            'title' => $product->name,
            'subtitle' => implode(' · ', array_filter([$product->sku, __((string) str($product->selling_mode)->ucfirst())])),
            'url' => $edits
                ? route('user.commerce.products.edit', $product)
                : route('user.commerce.products.index', ['mode' => $product->selling_mode]),
        ])->all());
    }

    /** @return array<string, mixed> */
    protected function customers(int $storeId, string $like): array
    {
        $customers = Customer::query()->with('contact:id,name,email,phone')->where('workspace_id', $storeId)
            ->where(fn (Builder $query) => $query->whereLike('verified_phone', $like)
                ->orWhereHas('contact', fn (Builder $contact) => $this->contactMatches($contact, $like)))
            ->latest('id')->limit(self::LIMIT)->get();

        return $this->group('customers', __('Customers'), $customers->map(fn (Customer $customer): array => [
            'id' => $customer->id,
            'title' => $customer->contact?->name ?: ($customer->verified_phone ?? __('Customer')),
            'subtitle' => (string) ($customer->contact?->email ?: ($customer->contact?->phone ?? $customer->verified_phone)),
            'url' => route('user.commerce.customers.show', $customer),
        ])->all());
    }

    protected function contactMatches(Builder $contact, string $like): Builder
    {
        return $contact->where(fn (Builder $query) => $query->whereLike('name', $like)->orWhereLike('phone', $like)->orWhereLike('email', $like));
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{type: string, label: string, items: list<array<string, mixed>>}
     */
    protected function group(string $type, string $label, array $items): array
    {
        return compact('type', 'label', 'items');
    }
}
