<?php

namespace App\Modules\Commerce\Services;

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\CustomerAddress;
use App\Modules\Commerce\Storefront\Services\CustomerBadgeService;
use App\Modules\Commerce\Storefront\Services\OpenCartService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Services\ContactConsentService;
use Illuminate\Support\Collection;

/**
 * Store customers and their open carts as the owner web app shows them. Only chosen fields leave the server.
 */
class OwnerCustomerPresenter
{
    private const ADDRESS_FIELDS = ['name', 'phone', 'line1', 'line2', 'city', 'state', 'postal_code', 'country'];

    public function __construct(
        protected CustomerBadgeService $badges,
        protected OpenCartService $openCarts,
        protected ContactConsentService $consent,
        protected CustomerAccountService $accounts,
    ) {}

    /**
     * @param  Collection<int, Collection<int, Order>>  $spending
     * @return array<string, mixed>
     */
    public function row(Customer $customer, Collection $spending, int $pieces): array
    {
        $address = $this->defaultAddress($customer)?->address ?? [];

        return [
            ...$this->person($customer),
            'source' => $this->source($customer),
            'verified' => $customer->verified_at !== null,
            'badge' => $this->badges->summary($this->badges->current($customer)),
            'orders' => (int) $customer->orders_count,
            'spent' => $this->spent($spending->get($customer->contact_id)),
            'cart_pieces' => $pieces,
            'city' => ($address['city'] ?? null) ?: $customer->contact?->city,
            'country' => ($address['country'] ?? null) ?: $customer->contact?->country,
            'registered_at' => ($customer->registered_at ?? $customer->created_at)?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function detail(Customer $customer, User $user): array
    {
        $customer->unsetRelations()->load(['contact.preference', 'addresses', 'currentBadgeAward.badge'])->loadCount('orders');
        $contact = $customer->contact;
        $manages = $user->can('commerce.customers.manage');

        return [
            ...$this->person($customer),
            'contact_id' => $customer->contact_id,
            'contact_phone' => $contact?->phone,
            'source' => $this->source($customer),
            'blocked' => $contact?->blocked_at !== null,
            'verified_at' => $customer->verified_at?->toIso8601String(),
            'registered_at' => ($customer->registered_at ?? $customer->created_at)?->toIso8601String(),
            'last_login_at' => $customer->last_login_at?->toIso8601String(),
            'last_login_source' => $customer->last_login_at ? ($customer->last_login_channel ?: 'storefront') : null,
            'orders_count' => (int) $customer->orders_count,
            'spent' => $this->spent($this->accounts->spending($customer->workspace_id, collect([$customer->contact_id]))->first()),
            'orders' => $user->can('commerce.orders.view') ? $this->orders($customer, $user) : null,
            'choices' => $contact ? $this->choices($contact) : null,
            'badge' => $this->progress($customer),
            'addresses' => $customer->addresses->sortByDesc('is_default')->map($this->address(...))->values(),
            'carts' => $this->openCarts->forCustomer($customer)->map(fn (array $open): array => $this->cart($open['cart'], $open))->values(),
            'can' => [
                'manage' => $manages,
                'login' => $user->can('commerce.customers.login') && $contact !== null && $contact->blocked_at === null,
                'order' => $user->can('commerce.orders.create'),
                'badges' => $user->can('commerce.badges.view'),
            ],
        ];
    }

    /** @return array{id: int, name: string|null, phone: string|null, email: string|null} */
    public function person(Customer $customer): array
    {
        return [
            'id' => $customer->id,
            'name' => $customer->contact?->name,
            'phone' => $customer->verified_phone ?: $customer->contact?->phone,
            'email' => $customer->contact?->email,
        ];
    }

    /** @return array<string, mixed> */
    public function address(CustomerAddress $saved): array
    {
        return [
            'id' => $saved->id,
            'label' => $saved->label,
            'is_default' => $saved->is_default,
            ...collect(self::ADDRESS_FIELDS)->mapWithKeys(fn (string $field): array => [$field => $saved->address[$field] ?? null]),
        ];
    }

    /**
     * An open cart, with its sizes grouped by product and color. Boxes and packs keep their own group.
     *
     * @param  array{summary: array<string, mixed>, presence: array<string, mixed>, lastChanged: mixed, couponProblem: string|null}  $details  OpenCartService::details()
     * @return array<string, mixed>
     */
    public function cart(Cart $cart, array $details): array
    {
        $summary = $details['summary'];
        $warnings = collect($summary['warnings'])->groupBy(fn (array $warning): string => (string) $warning['item_id']);
        $boxes = collect($summary['groups'])->filter(fn (array $group): bool => $group['type'] !== 'retail' && $group['items'] !== []);
        $singles = collect($summary['items'])->whereNotIn('group_id', $boxes->pluck('id'));

        return [
            'id' => $cart->id,
            'last_changed' => $details['lastChanged']?->toIso8601String(),
            'expires_at' => $cart->expires_at->toIso8601String(),
            'online' => $details['presence']['online'],
            'last_seen' => $details['presence']['last_seen']?->toIso8601String(),
            'currency' => $summary['currency'],
            'pieces' => (int) collect($summary['items'])->sum('quantity'),
            'boxes' => $boxes->map(fn (array $group): array => [
                'id' => $group['id'],
                'type' => $group['type'],
                'name' => $group['name'],
                'boxes' => match ($group['type']) {
                    'custom_pack' => (int) ($group['selection']['pack_count'] ?? 1),
                    'standard_wholesale' => (int) array_sum(array_column($group['selection']['colors'] ?? [], 'box_count')),
                    default => null,
                },
                'pieces' => (int) $group['total_pieces'],
                'total' => $group['total'],
                'problems' => array_values($group['violations']),
                'products' => $this->cartProducts(collect($group['items']), $warnings, $summary['precision']),
            ])->values(),
            'products' => $this->cartProducts($singles, $warnings, $summary['precision']),
            'coupon' => $details['couponProblem'] ? $cart->coupon_code : $summary['coupon_code'],
            'coupon_problem' => $details['couponProblem'],
            'subtotal' => $summary['subtotal'],
            'badge' => $summary['badge']['name'] ?? null,
            'badge_discount' => $summary['badge_discount'],
            'coupon_discount' => $summary['discount'],
            'free_shipping' => $summary['free_shipping'],
            'total' => $summary['total'],
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $items
     * @param  Collection<string, Collection<int, array<string, mixed>>>  $warnings
     * @return list<array<string, mixed>>
     */
    private function cartProducts(Collection $items, Collection $warnings, int $precision): array
    {
        return $items->groupBy(fn (array $item): string => $item['product_id'].'|'.$item['color_id'])->map(function (Collection $rows, string $key) use ($warnings, $precision): array {
            $first = $rows->first();

            return [
                'key' => $key,
                'name' => $first['name'],
                'color' => $first['color_name'],
                'image_url' => $first['image'],
                'pieces' => (int) $rows->sum('quantity'),
                'total' => OrderMoney::decimal((int) $rows->sum('minor_total'), $precision),
                'price_from' => $rows->sortBy(fn (array $item): float => (float) $item['price'])->first()['price'],
                'price_to' => $rows->sortByDesc(fn (array $item): float => (float) $item['price'])->first()['price'],
                'lines' => $rows->map(fn (array $item): array => [
                    ...collect($item)->only(['id', 'size', 'sku', 'quantity', 'price', 'stock'])->all(),
                    'total' => $item['line_total'],
                    'problems' => $warnings->get((string) $item['id'], collect())->pluck('message')->unique()->values(),
                ])->values(),
            ];
        })->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function orders(Customer $customer, User $user): array
    {
        $showsMoney = $user->can('commerce.orders.summary.view');

        return Order::query()->where('workspace_id', $customer->workspace_id)->where('contact_id', $customer->contact_id)->latest()->limit(20)->get()
            ->map(fn (Order $order): array => [
                'id' => $order->id,
                'number' => $order->number,
                'status' => $order->status,
                'currency' => $order->currency,
                'total' => $showsMoney ? OrderMoney::decimal(OrderMoney::minor((string) ($order->total ?? $order->subtotal ?? 0))) : null,
                'created_at' => $order->created_at?->toIso8601String(),
            ])->all();
    }

    /** @return array<string, mixed> */
    private function choices(Contact $contact): array
    {
        return [
            ...$this->consent->marketing($contact),
            'source' => $contact->preference?->source,
            'changed_at' => $contact->preference?->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function progress(Customer $customer): ?array
    {
        $progress = $this->badges->progress($customer);
        if ($progress['levels'] === []) {
            return null;
        }
        $short = fn (?array $badge): ?array => $badge ? collect($badge)->only(['id', 'name', 'color', 'icon'])->all() : null;

        return [
            'currency' => $progress['currency'],
            'current' => $short($progress['badge']),
            'metrics' => $progress['metrics'],
            'next' => $progress['next'] ? [
                ...$short($progress['next']),
                'match' => $progress['next']['match'],
                'targets' => $progress['next']['targets'],
            ] : null,
        ];
    }

    /**
     * @param  Collection<int, Order>|null  $rows
     * @return list<array{currency: string, amount: string}>
     */
    private function spent(?Collection $rows): array
    {
        return collect($rows)->map(fn (Order $row): array => ['currency' => (string) $row->currency, 'amount' => OrderMoney::decimal(OrderMoney::minor((string) $row->total_spent))])->values()->all();
    }

    private function defaultAddress(Customer $customer): ?CustomerAddress
    {
        return $customer->addresses->firstWhere('is_default', true) ?? $customer->addresses->first();
    }

    private function source(Customer $customer): string
    {
        return in_array($customer->source, ['mobile_app', 'admin'], true) ? $customer->source : 'storefront';
    }
}
