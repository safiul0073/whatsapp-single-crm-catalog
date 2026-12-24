<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Commerce\Services\MetaConversionsService;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Services\UnifiedOrderService;
use App\Modules\Commerce\Storefront\Http\Requests\CheckoutRequest;
use App\Modules\Commerce\Storefront\Http\Requests\GuestCheckoutRequest;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\CheckoutSubmission;
use App\Modules\Commerce\Storefront\Models\Coupon;
use App\Modules\Commerce\Storefront\Models\CouponUsage;
use App\Modules\Commerce\Storefront\Models\CustomerAddress;
use App\Modules\Commerce\Storefront\Services\CartService;
use App\Modules\Commerce\Storefront\Services\LiveSalesProposalService;
use App\Modules\Commerce\Storefront\Services\ReferralService;
use App\Modules\Commerce\Storefront\Services\RewardWalletService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CheckoutController extends Controller
{
    public function __construct(private CartService $carts, private UnifiedOrderService $orders, private ReferralService $referrals, private RewardWalletService $wallet, private MetaConversionsService $conversions, private CountryPricingService $pricing) {}

    public function methods(Request $r): JsonResponse
    {
        return response()->json(['data' => StoreOrderSetting::paymentMethods($r->attributes->get('store_workspace')->id, true)]);
    }

    private function data(CheckoutRequest $r): array
    {
        $c = $r->attributes->get('store_customer');
        $cart = $this->carts->resolve($r, true);
        abort_unless($cart->customer_id === $c->id, 422, 'Merge your cart before checkout.');
        $a = CustomerAddress::query()->where('workspace_id', $c->workspace_id)->where('customer_id', $c->id)->findOrFail($r->integer('address_id'));
        // The delivery country sets the prices, not the country the customer browsed from.
        $this->pricing->useCountry($a->address['country'] ?? null);
        $s = $this->cartSummary($cart);
        $data = ['source' => 'storefront_checkout', 'draft' => false, 'contact_id' => $c->contact_id, 'customer_reference' => 'storefront:'.$c->id, 'shipping_address' => $a->address, 'shipping_method_id' => $r->input('shipping_method_id'), 'groups' => $this->carts->checkoutGroups($cart)];
        $data['adjustments'] = [...$this->badgeAdjustments($s), ...$this->couponAdjustments($cart, $s)];
        $payable = OrderMoney::minor($s['total'], $s['precision']);
        $welcome = $this->referrals->welcomeDiscount($c, $payable, $s['precision']);
        if ($welcome > 0) {
            $data['adjustments'][] = ['type' => 'referral_welcome', 'amount' => OrderMoney::decimal($welcome, $s['precision']), 'currency' => $s['currency'], 'reference' => 'referral'];
            $payable -= $welcome;
        }
        $available = $this->wallet->redeemable($c->workspace_id, $c->id, $payable, $s['precision']);
        $rewards = ['balance' => OrderMoney::decimal($this->wallet->balance($c->workspace_id, $c->id), $s['precision']), 'available' => OrderMoney::decimal($available, $s['precision']), 'max_percent' => $this->referrals->settings($c->workspace_id)->max_redeem_percent, 'applied' => '0', 'applied_minor' => 0];
        if ($r->boolean('use_rewards') && $available > 0) {
            $data['adjustments'][] = ['type' => 'reward_wallet', 'amount' => OrderMoney::decimal($available, $s['precision']), 'currency' => $s['currency'], 'reference' => 'wallet'];
            $rewards = [...$rewards, 'applied' => OrderMoney::decimal($available, $s['precision']), 'applied_minor' => $available];
        }
        if ($data['adjustments'] === []) {
            unset($data['adjustments']);
        }

        return [$cart, $data, $rewards];
    }

    /**
     * Guest orders carry the typed name, phone and address; the order service finds or creates the contact by phone.
     *
     * @return array{0: Cart, 1: array<string, mixed>}
     */
    private function guestData(GuestCheckoutRequest $r): array
    {
        $workspace = $r->attributes->get('store_workspace')->id;
        $cart = $this->carts->resolve($r, true);
        abort_unless($cart->customer_id === null, 422, 'Sign in to check out this cart.');
        $address = $r->validated('shipping_address');
        $this->pricing->useCountry($address['country']);
        $s = $this->cartSummary($cart);
        $blocked = Contact::query()->where('workspace_id', $workspace)->where('phone', $address['phone'])->whereNotNull('blocked_at')->exists();
        abort_if($blocked, 403, 'This phone number cannot place orders.');
        if ($cart->coupon_code) {
            $coupon = Coupon::query()->where('workspace_id', $workspace)->where('code', $cart->coupon_code)->first();
            abort_if($coupon?->per_customer_limit !== null, 422, 'Sign in to use this coupon.');
        }
        $data = ['source' => 'storefront_checkout', 'draft' => false, 'customer' => ['name' => $address['name'], 'phone' => $address['phone'], 'email' => $r->validated('email')], 'customer_reference' => 'storefront:guest', 'shipping_address' => $address, 'shipping_method_id' => $r->input('shipping_method_id'), 'groups' => $this->carts->checkoutGroups($cart), 'adjustments' => $this->couponAdjustments($cart, $s)];
        if ($data['adjustments'] === []) {
            unset($data['adjustments']);
        }

        return [$cart, $data];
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
     * The signed-in customer's badge discount, and a zero-amount marker when their badge waives shipping.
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
    private function couponAdjustments(Cart $cart, array $s): array
    {
        return $cart->coupon_code ? [['type' => 'coupon', 'amount' => $s['discount'], 'currency' => $s['currency'], 'reference' => $cart->coupon_code]] : [];
    }

    public function preview(CheckoutRequest $r): JsonResponse
    {
        return DB::transaction(function () use ($r): JsonResponse {
            [, $data, $rewards] = $this->data($r);
            unset($rewards['applied_minor']);

            $workspace = $r->attributes->get('store_workspace');

            return response()->json(['data' => [...$this->orders->preview($workspace, $data), 'rewards' => $rewards, 'hold_hours' => (int) StoreOrderSetting::forWorkspace($workspace->id)->reservation_hours]]);
        });
    }

    public function shippingMethods(CheckoutRequest $r): JsonResponse
    {
        [, $data] = $this->data($r);
        $preview = $this->orders->preview($r->attributes->get('store_workspace'), $data);

        return response()->json(['data' => $preview['shipping_options']]);
    }

    public function store(CheckoutRequest $r): JsonResponse
    {
        $key = (string) $r->header('Idempotency-Key');
        abort_unless(Str::isUuid($key), 422, 'Idempotency-Key must be a UUID.');

        return DB::transaction(function () use ($r, $key): JsonResponse {
            $w = $r->attributes->get('store_workspace');
            $c = $r->attributes->get('store_customer');
            Workspace::query()->lockForUpdate()->findOrFail($w->id);
            $hash = hash('sha256', json_encode([$r->validated(), hash('sha256', (string) $r->header('X-Cart-Token'))], JSON_THROW_ON_ERROR));
            $submission = CheckoutSubmission::query()->where('workspace_id', $w->id)->where('customer_id', $c->id)->where('key', $key)->first();
            if ($submission) {
                abort_unless(hash_equals($submission->request_hash, $hash), 409, 'This idempotency key has different contents.');

                return response()->json(['data' => $this->orders->payload(Order::query()->where('workspace_id', $w->id)->findOrFail($submission->order_id))]);
            }
            $method = $r->filled('payment_method_id') ? collect(StoreOrderSetting::paymentMethods($w->id, true))->firstWhere('id', $r->input('payment_method_id')) : null;
            abort_unless($method || $r->boolean('hold'), 422, 'Choose an available manual payment method.');
            [$cart, $data, $rewards] = $this->data($r);
            $data['submission_reference'] = $key;
            $preview = $this->orders->preview($w, $data);
            abort_if($preview['shipping_quote_required'], 422, 'No shipping rate covers this address.');
            $order = $this->orders->create($w, $data);
            if ($method) {
                $order->update(['provider_payload' => array_merge($order->provider_payload ?? [], ['manual_payment_method_id' => $method['id']])]);
            }
            CheckoutSubmission::query()->create(['workspace_id' => $w->id, 'customer_id' => $c->id, 'key' => $key, 'request_hash' => $hash, 'payload' => $data, 'order_id' => $order->id]);
            if ($cart->coupon_code) {
                $coupon = Coupon::query()->where('workspace_id', $w->id)->where('code', $cart->coupon_code)->firstOrFail();
                CouponUsage::query()->create(['workspace_id' => $w->id, 'coupon_id' => $coupon->id, 'customer_id' => $c->id, 'order_id' => $order->id]);
            }
            if ($rewards['applied_minor'] > 0) {
                $this->wallet->post($w->id, $c->id, -$rewards['applied_minor'], 'redeem', 'redeem:order:'.$order->id, $order, 'Used on order '.$order->number);
            }
            $this->referrals->orderPlaced($order, $c);
            $cart->update(['completed_at' => now()]);
            app(LiveSalesProposalService::class)->orderPlaced($cart, $order);
            $client = $this->conversions->clientContext($r);
            DB::afterCommit(fn () => rescue(fn () => MetaConversionsService::rememberClient($order, $client), report: true));

            return response()->json(['data' => $this->orders->payload($order)], 201);
        }, 3);
    }

    public function guestPreview(GuestCheckoutRequest $r): JsonResponse
    {
        return DB::transaction(function () use ($r): JsonResponse {
            [, $data] = $this->guestData($r);
            $workspace = $r->attributes->get('store_workspace');

            return response()->json(['data' => [...$this->orders->preview($workspace, $data), 'hold_hours' => (int) StoreOrderSetting::forWorkspace($workspace->id)->reservation_hours]]);
        });
    }

    public function guestShippingMethods(GuestCheckoutRequest $r): JsonResponse
    {
        [, $data] = $this->guestData($r);

        return response()->json(['data' => $this->orders->preview($r->attributes->get('store_workspace'), $data)['shipping_options']]);
    }

    public function guestStore(GuestCheckoutRequest $r): JsonResponse
    {
        $key = (string) $r->header('Idempotency-Key');
        abort_unless(Str::isUuid($key), 422, 'Idempotency-Key must be a UUID.');

        return DB::transaction(function () use ($r, $key): JsonResponse {
            $w = $r->attributes->get('store_workspace');
            Workspace::query()->lockForUpdate()->findOrFail($w->id);
            $hash = hash('sha256', json_encode([$r->validated(), hash('sha256', (string) $r->header('X-Cart-Token'))], JSON_THROW_ON_ERROR));
            $submission = CheckoutSubmission::query()->where('workspace_id', $w->id)->whereNull('customer_id')->where('key', $key)->first();
            if ($submission) {
                abort_unless(hash_equals($submission->request_hash, $hash), 409, 'This idempotency key has different contents.');

                return response()->json(['data' => $this->orders->payload(Order::query()->where('workspace_id', $w->id)->findOrFail($submission->order_id))]);
            }
            $method = $r->filled('payment_method_id') ? collect(StoreOrderSetting::paymentMethods($w->id, true))->firstWhere('id', $r->input('payment_method_id')) : null;
            abort_unless($method || $r->boolean('hold'), 422, 'Choose an available manual payment method.');
            [$cart, $data] = $this->guestData($r);
            $data['submission_reference'] = $key;
            $preview = $this->orders->preview($w, $data);
            abort_if($preview['shipping_quote_required'], 422, 'No shipping rate covers this address.');
            $order = $this->orders->create($w, $data);
            if ($method) {
                $order->update(['provider_payload' => array_merge($order->provider_payload ?? [], ['manual_payment_method_id' => $method['id']])]);
            }
            CheckoutSubmission::query()->create(['workspace_id' => $w->id, 'customer_id' => null, 'key' => $key, 'request_hash' => $hash, 'payload' => $data, 'order_id' => $order->id]);
            if ($cart->coupon_code) {
                $coupon = Coupon::query()->where('workspace_id', $w->id)->where('code', $cart->coupon_code)->firstOrFail();
                CouponUsage::query()->create(['workspace_id' => $w->id, 'coupon_id' => $coupon->id, 'customer_id' => null, 'order_id' => $order->id]);
            }
            $cart->update(['completed_at' => now()]);
            app(LiveSalesProposalService::class)->orderPlaced($cart, $order);
            $client = $this->conversions->clientContext($r);
            DB::afterCommit(fn () => rescue(fn () => MetaConversionsService::rememberClient($order, $client), report: true));

            return response()->json(['data' => $this->orders->payload($order)], 201);
        }, 3);
    }
}
