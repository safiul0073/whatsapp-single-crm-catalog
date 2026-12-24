<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Models\User;
use App\Modules\AuditLog\Services\AuditLogService;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Services\UnifiedOrderService;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\CustomerAddress;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Staff placing an order from a shopper's cart on their behalf. The customer's reward balance is never spent here.
 */
class StaffCartOrderService
{
    public function __construct(protected CartCheckoutService $checkout, protected UnifiedOrderService $orders, protected AuditLogService $audit) {}

    /**
     * What the order would cost. Changes nothing.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function preview(Cart $cart, array $input): array
    {
        [$data, , $couponProblem] = $this->order($cart, $input);
        $preview = $this->orders->preview(Workspace::query()->findOrFail($cart->workspace_id), $data);

        return [
            ...collect($preview)->only(['currency', 'subtotal', 'shipping_amount', 'shipping_required', 'shipping_quote_required', 'shipping_method_id', 'shipping_options', 'total'])->all(),
            'discounts' => collect($data['adjustments'])->filter(fn (array $a): bool => (float) $a['amount'] > 0)->map(fn (array $a): array => [
                'label' => ['customer_badge' => __('Badge discount'), 'coupon' => __('Coupon'), 'referral_welcome' => __('Welcome discount')][$a['type']] ?? __('Discount'),
                'reference' => $a['type'] === 'referral_welcome' ? null : $a['reference'],
                'amount' => $a['amount'],
            ])->values()->all(),
            'coupon_problem' => $couponProblem,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function place(Cart $cart, array $input, User $staff): Order
    {
        return DB::transaction(function () use ($cart, $input, $staff): Order {
            $workspace = Workspace::query()->lockForUpdate()->findOrFail($cart->workspace_id);
            $locked = Cart::query()->lockForUpdate()->findOrFail($cart->id);
            if ($locked->completed_at !== null) {
                throw ValidationException::withMessages(['cart' => __('This cart was already ordered.')]);
            }
            [$data, $customer] = $this->order($locked, $input);
            $data['submission_reference'] = (string) Str::uuid();
            $preview = $this->orders->preview($workspace, $data);
            // Staff agreed a total with the customer, so a price that moved since must be looked at again.
            if ($preview['total'] !== null && OrderMoney::minor($preview['total'], $preview['precision']) !== OrderMoney::minor($input['expected_total'], $preview['precision'])) {
                throw ValidationException::withMessages(['cart' => __('The total changed to :total. Check it with the customer, then place the order again.', ['total' => $preview['currency'].' '.$preview['total']])]);
            }
            $order = $this->checkout->place($workspace, $locked, $data, $customer, $input['payment_method_id'] ?? null);
            $this->audit->logCustom('commerce.cart.order_placed', ['order_id' => $order->id, 'cart_id' => $locked->id, 'staff_id' => $staff->id]);

            return $order;
        }, 3);
    }

    /**
     * The order data, the customer (null for a guest) and why the cart's coupon is not counted, if it is not.
     * A coupon that no longer works is taken off the given cart model, which only place() saves.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: array<string, mixed>, 1: Customer|null, 2: string|null}
     */
    private function order(Cart $cart, array $input): array
    {
        $customer = $cart->customer;
        if ($customer?->contact?->blocked_at) {
            throw ValidationException::withMessages(['cart' => __('This customer is blocked and cannot place orders.')]);
        }
        $address = $customer && ! empty($input['address_id'])
            ? CustomerAddress::query()->where('workspace_id', $cart->workspace_id)->where('customer_id', $customer->id)->findOrFail($input['address_id'])->address
            : $input['shipping_address'];
        $method = $input['shipping_method_id'] ?? null;
        $build = fn (): array => $customer
            ? $this->checkout->customerOrder($cart, $customer, $address, $method)['data']
            : $this->checkout->guestOrder($cart, $address, $input['email'] ?? null, $method);
        $couponProblem = null;
        try {
            $data = $build();
        } catch (HttpException $e) {
            if (! $cart->coupon_code || $e->getStatusCode() !== 422) {
                throw $e;
            }
            $cart->coupon_code = null;
            $data = $build();
            $couponProblem = $e->getMessage();
        }
        if ($this->checkout->discountEnded($cart, $data)) {
            $cart->coupon_code = null;
            $couponProblem = __('The discount has ended.');
        }

        return [$data, $customer, $couponProblem];
    }
}
