<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\MetaConversionsService;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Services\UnifiedOrderService;
use App\Modules\Commerce\Storefront\Http\Requests\CheckoutRequest;
use App\Modules\Commerce\Storefront\Http\Requests\GuestCheckoutRequest;
use App\Modules\Commerce\Storefront\Models\Cart;
use App\Modules\Commerce\Storefront\Models\CheckoutSubmission;
use App\Modules\Commerce\Storefront\Models\CustomerAddress;
use App\Modules\Commerce\Storefront\Services\CartCheckoutService;
use App\Modules\Commerce\Storefront\Services\CartService;
use App\Modules\Commerce\Storefront\Services\CustomerService;
use App\Modules\Commerce\Storefront\Services\ReferralService;
use App\Modules\Commerce\Storefront\Services\RewardWalletService;
use App\Modules\Commerce\Storefront\Services\StaffCustomerLoginService;
use App\Modules\Contacts\Services\ContactConsentService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CheckoutController extends Controller
{
    public function __construct(private CartService $carts, private UnifiedOrderService $orders, private CartCheckoutService $checkout, private ReferralService $referrals, private RewardWalletService $wallet, private MetaConversionsService $conversions, private CustomerService $customers) {}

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
        ['data' => $data, 'payable' => $payable, 'summary' => $s] = $this->checkout->customerOrder($cart, $c, $a->address, $r->input('shipping_method_id'));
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
     * @return array{0: Cart, 1: array<string, mixed>}
     */
    private function guestData(GuestCheckoutRequest $r): array
    {
        $cart = $this->carts->resolve($r, true);
        abort_unless($cart->customer_id === null, 422, 'Sign in to check out this cart.');
        $data = $this->checkout->guestOrder($cart, $r->validated('shipping_address'), $r->validated('email'), $r->input('shipping_method_id'));
        if ($data['adjustments'] === []) {
            unset($data['adjustments']);
        }

        return [$cart, $data];
    }

    /**
     * Nobody pays more than the last total they saw: the preview takes an ended discount off the
     * cart, and an order placed before that is refused.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertDiscountOpen(Cart $cart, array $data): void
    {
        abort_if($this->checkout->discountEnded($cart, $data), 422, 'Your discount has ended. Go back and check the new total before you order.');
    }

    public function preview(CheckoutRequest $r): JsonResponse
    {
        return DB::transaction(function () use ($r): JsonResponse {
            [$cart, $data, $rewards] = $this->data($r);
            if ($this->checkout->discountEnded($cart, $data)) {
                $cart->update(['coupon_code' => null]);
            }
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
            $hash = hash('sha256', json_encode([$r->safe()->except('marketing_consent'), hash('sha256', (string) $r->header('X-Cart-Token'))], JSON_THROW_ON_ERROR));
            $submission = CheckoutSubmission::query()->where('workspace_id', $w->id)->where('customer_id', $c->id)->where('key', $key)->first();
            if ($submission) {
                abort_unless(hash_equals($submission->request_hash, $hash), 409, 'This idempotency key has different contents.');

                return response()->json(['data' => $this->orders->payload(Order::query()->where('workspace_id', $w->id)->findOrFail($submission->order_id))]);
            }
            abort_if($this->customers->mustVerifyPhone($c) && ! $c->currentAccessToken()?->can(StaffCustomerLoginService::ABILITY), 403, 'Verify your WhatsApp number before placing an order.');
            $method = $r->filled('payment_method_id') ? collect(StoreOrderSetting::paymentMethods($w->id, true))->firstWhere('id', $r->input('payment_method_id')) : null;
            abort_unless($method || $r->boolean('hold'), 422, 'Choose an available manual payment method.');
            [$cart, $data, $rewards] = $this->data($r);
            $this->assertDiscountOpen($cart, $data);
            $data['submission_reference'] = $key;
            $order = $this->checkout->place($w, $cart, $data, $c, $method['id'] ?? null);
            CheckoutSubmission::query()->create(['workspace_id' => $w->id, 'customer_id' => $c->id, 'key' => $key, 'request_hash' => $hash, 'payload' => $data, 'order_id' => $order->id]);
            if ($rewards['applied_minor'] > 0) {
                $this->wallet->post($w->id, $c->id, -$rewards['applied_minor'], 'redeem', 'redeem:order:'.$order->id, $order, 'Used on order '.$order->number);
            }
            $this->saveConsent($r, $order);
            $client = $this->conversions->clientContext($r);
            DB::afterCommit(fn () => rescue(fn () => MetaConversionsService::rememberClient($order, $client), report: true));

            return response()->json(['data' => $this->orders->payload($order)], 201);
        }, 3);
    }

    /** The box under the order total: ticking it is a yes, leaving it empty changes nothing. */
    private function saveConsent(Request $r, Order $order): void
    {
        if ($r->boolean('marketing_consent') && $order->contact) {
            app(ContactConsentService::class)->grantIfUnset($order->contact, ContactConsentService::BY_CHECKOUT);
        }
    }

    public function guestPreview(GuestCheckoutRequest $r): JsonResponse
    {
        return DB::transaction(function () use ($r): JsonResponse {
            [$cart, $data] = $this->guestData($r);
            if ($this->checkout->discountEnded($cart, $data)) {
                $cart->update(['coupon_code' => null]);
            }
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
            $hash = hash('sha256', json_encode([$r->safe()->except('marketing_consent'), hash('sha256', (string) $r->header('X-Cart-Token'))], JSON_THROW_ON_ERROR));
            $submission = CheckoutSubmission::query()->where('workspace_id', $w->id)->whereNull('customer_id')->where('key', $key)->first();
            if ($submission) {
                abort_unless(hash_equals($submission->request_hash, $hash), 409, 'This idempotency key has different contents.');

                return response()->json(['data' => $this->orders->payload(Order::query()->where('workspace_id', $w->id)->findOrFail($submission->order_id))]);
            }
            $method = $r->filled('payment_method_id') ? collect(StoreOrderSetting::paymentMethods($w->id, true))->firstWhere('id', $r->input('payment_method_id')) : null;
            abort_unless($method || $r->boolean('hold'), 422, 'Choose an available manual payment method.');
            [$cart, $data] = $this->guestData($r);
            $this->assertDiscountOpen($cart, $data);
            $data['submission_reference'] = $key;
            $order = $this->checkout->place($w, $cart, $data, null, $method['id'] ?? null);
            CheckoutSubmission::query()->create(['workspace_id' => $w->id, 'customer_id' => null, 'key' => $key, 'request_hash' => $hash, 'payload' => $data, 'order_id' => $order->id]);
            $this->saveConsent($r, $order);
            $client = $this->conversions->clientContext($r);
            DB::afterCommit(fn () => rescue(fn () => MetaConversionsService::rememberClient($order, $client), report: true));

            return response()->json(['data' => $this->orders->payload($order)], 201);
        }, 3);
    }
}
