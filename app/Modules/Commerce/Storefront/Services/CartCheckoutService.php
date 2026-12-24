<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Services\UnifiedOrderService;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\Coupon;
use App\Modules\Commerce\Storefront\Models\CouponUsage;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Workspaces\Models\Workspace;

/**
 * Turns a cart into an order. Used by the shopper's own checkout and by staff ordering for them, so both get
 * the same prices, discounts and rules.
 */
class CartCheckoutService
{
    public function __construct(protected CartService $carts, protected UnifiedOrderService $orders, protected ReferralService $referrals, protected CountryPricingService $pricing) {}

    /**
     * Order data for a customer's cart, with badge, coupon and referral welcome discounts.
     *
     * @param  array<string, mixed>  $address
     * @return array{data: array<string, mixed>, payable: int, summary: array<string, mixed>}
     */
    public function customerOrder(Cart $cart, Customer $customer, array $address, mixed $shippingMethodId): array
    {
        // The delivery country sets the prices, not the country the customer browsed from.
        $this->pricing->useCountry($address['country'] ?? null);
        $s = $this->cartSummary($cart);
        $data = ['source' => 'storefront_checkout', 'draft' => false, 'contact_id' => $customer->contact_id, 'customer_reference' => 'storefront:'.$customer->id, 'shipping_address' => $address, 'shipping_method_id' => $shippingMethodId, 'groups' => $this->carts->checkoutGroups($cart)];
        $data['adjustments'] = [...$this->badgeAdjustments($s), ...$this->couponAdjustments($s)];
        $payable = OrderMoney::minor($s['total'], $s['precision']);
        $welcome = $this->referrals->welcomeDiscount($customer, $payable, $s['precision']);
        if ($welcome > 0) {
            $data['adjustments'][] = ['type' => 'referral_welcome', 'amount' => OrderMoney::decimal($welcome, $s['precision']), 'currency' => $s['currency'], 'reference' => 'referral'];
            $payable -= $welcome;
        }

        return ['data' => $data, 'payable' => $payable, 'summary' => $s];
    }

    /**
     * Guest orders carry the typed name, phone and address; the order service finds or creates the contact by phone.
     *
     * @param  array<string, mixed>  $address
     * @return array<string, mixed>
     */
    public function guestOrder(Cart $cart, array $address, ?string $email, mixed $shippingMethodId): array
    {
        $this->pricing->useCountry($address['country']);
        $s = $this->cartSummary($cart);
        $blocked = Contact::query()->where('workspace_id', $cart->workspace_id)->where('phone', $address['phone'])->whereNotNull('blocked_at')->exists();
        abort_if($blocked, 403, 'This phone number cannot place orders.');
        if ($cart->coupon_code) {
            $coupon = Coupon::query()->where('workspace_id', $cart->workspace_id)->where('code', $cart->coupon_code)->first();
            abort_if($coupon?->per_customer_limit !== null, 422, 'Sign in to use this coupon.');
        }

        return ['source' => 'storefront_checkout', 'draft' => false, 'customer' => ['name' => $address['name'], 'phone' => $address['phone'], 'email' => $email], 'customer_reference' => 'storefront:guest', 'shipping_address' => $address, 'shipping_method_id' => $shippingMethodId, 'groups' => $this->carts->checkoutGroups($cart), 'adjustments' => $this->couponAdjustments($s)];
    }

    /**
     * True when the cart holds a coupon that the order data no longer counts, such as an ended Live Chat discount.
     *
     * @param  array<string, mixed>  $data
     */
    public function discountEnded(Cart $cart, array $data): bool
    {
        return $cart->coupon_code !== null && ! in_array('coupon', array_column($data['adjustments'] ?? [], 'type'), true);
    }

    /**
     * Creates the order, records the coupon use and referral, and closes the cart. Call inside a transaction
     * with the workspace and cart rows locked.
     *
     * @param  array<string, mixed>  $data
     */
    public function place(Workspace $workspace, Cart $cart, array $data, ?Customer $customer, ?string $paymentMethodId): Order
    {
        $preview = $this->orders->preview($workspace, $data);
        abort_if($preview['shipping_quote_required'], 422, 'No shipping rate covers this address.');
        $order = $this->orders->create($workspace, $data);
        if ($paymentMethodId !== null) {
            $order->update(['provider_payload' => array_merge($order->provider_payload ?? [], ['manual_payment_method_id' => $paymentMethodId])]);
        }
        if ($cart->coupon_code) {
            $coupon = Coupon::query()->where('workspace_id', $workspace->id)->where('code', $cart->coupon_code)->firstOrFail();
            CouponUsage::query()->create(['workspace_id' => $workspace->id, 'coupon_id' => $coupon->id, 'customer_id' => $customer?->id, 'order_id' => $order->id]);
        }
        if ($customer) {
            $this->referrals->orderPlaced($order, $customer);
        }
        $cart->update(['completed_at' => now()]);
        app(LiveSalesProposalService::class)->orderPlaced($cart, $order);

        return $order;
    }

    /**
     * @return array<string, mixed>
     */
    private function cartSummary(Cart $cart): array
    {
        $s = $this->carts->summary($cart);
        abort_unless(count($s['items']) > 0 && ! $s['warnings'], 422, 'Review unavailable items in your cart.');

        return $s;
    }

    /**
     * The customer's badge discount, and a zero-amount marker when their badge waives shipping.
     *
     * @param  array<string, mixed>  $s
     * @return list<array<string, mixed>>
     */
    private function badgeAdjustments(array $s): array
    {
        if (! $s['badge']) {
            return [];
        }
        $adjustments = [];
        if (OrderMoney::minor($s['badge_discount'], $s['precision']) > 0) {
            $adjustments[] = ['type' => 'customer_badge', 'amount' => $s['badge_discount'], 'currency' => $s['currency'], 'reference' => $s['badge']['name']];
        }
        if ($s['free_shipping']) {
            $adjustments[] = ['type' => 'free_shipping', 'amount' => OrderMoney::decimal(0, $s['precision']), 'currency' => $s['currency'], 'reference' => $s['badge']['name']];
        }

        return $adjustments;
    }

    /**
     * @param  array<string, mixed>  $s
     * @return list<array<string, mixed>>
     */
    private function couponAdjustments(array $s): array
    {
        return $s['coupon_code'] ? [['type' => 'coupon', 'amount' => $s['discount'], 'currency' => $s['currency'], 'reference' => $s['coupon_code']]] : [];
    }
}
