<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderItem;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\ProductService;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Storefront\Http\Resources\ProductResource;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\ReferralSetting;
use App\Modules\Commerce\Storefront\Models\ReferralTransaction;
use App\Modules\Commerce\Storefront\Services\ReferralService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->owner = User::factory()->create();
    $this->workspace = app(WorkspaceResolver::class)->current($this->owner);
    $this->workspace->update(['settings' => [...(array) $this->workspace->settings, 'business_type' => 'referral']]);
    StoreFeatures::flush();
    StoreOrderSetting::forWorkspace($this->workspace->id);
    $this->referrer = commissionCustomer($this->workspace->id, '+8801700000001');
    $this->friend = commissionCustomer($this->workspace->id, '+8801700000002');
});

function commissionCustomer(int $workspaceId, string $phone): Customer
{
    $contact = Contact::withoutEvents(fn () => Contact::query()->create(['workspace_id' => $workspaceId, 'name' => 'Customer '.$phone, 'phone' => $phone, 'source' => 'website', 'opt_in_status' => 'unknown']));

    return Customer::query()->create(['workspace_id' => $workspaceId, 'contact_id' => $contact->id, 'verified_phone' => $phone, 'verified_at' => now(), 'registered_at' => now()]);
}

function commissionProduct(int $workspaceId, string $sku, float $price, ?string $type = null, ?float $value = null): Product
{
    $product = app(ProductService::class)->create($workspaceId, [
        'name' => 'Product '.$sku,
        'brand' => 'Demo',
        'description' => 'Demo product',
        'condition' => 'new',
        'audience' => 'adult',
        'country_of_origin' => 'BD',
        'status' => 'active',
        'options' => [['name' => 'Size', 'code' => 'size', 'values' => ['M']]],
        'variants' => [['sku' => $sku, 'meta_retailer_id' => 'meta-'.strtolower($sku), 'attributes' => ['size' => 'M'], 'price' => $price, 'stock_quantity' => 50, 'status' => 'active']],
    ]);
    $product->update(['referral_commission_type' => $type, 'referral_commission_value' => $value]);

    return $product->fresh('variants');
}

/**
 * @param  list<array{0: Product, 1: int}>  $lines
 */
function commissionOrder(Customer $customer, array $lines): Order
{
    $subtotal = collect($lines)->sum(fn (array $line): float => (float) $line[0]->variants->first()->price * $line[1]);
    $order = Order::query()->create([
        'workspace_id' => $customer->workspace_id,
        'contact_id' => $customer->contact_id,
        'number' => 'ORD-'.Str::upper(Str::random(6)),
        'provider_message_id' => (string) Str::uuid(),
        'status' => 'requested',
        'currency' => 'USD',
        'subtotal' => $subtotal,
        'total' => $subtotal,
    ]);
    foreach ($lines as [$product, $quantity]) {
        $variant = $product->variants->first();
        OrderItem::query()->create([
            'workspace_id' => $customer->workspace_id,
            'order_id' => $order->id,
            'variant_id' => $variant->id,
            'retailer_id' => $variant->meta_retailer_id,
            'sku' => $variant->sku,
            'product_name' => $product->name,
            'quantity' => $quantity,
            'unit_price' => $variant->price,
            'line_total' => (float) $variant->price * $quantity,
        ]);
    }

    return $order;
}

function referTheFriend($test, array $settings): void
{
    ReferralSetting::query()->create(['workspace_id' => $test->workspace->id, 'enabled' => true, 'reward_trigger' => 'delivered_order', 'reward_scope' => 'every_order', 'max_redeem_percent' => 100, ...$settings]);
    $code = app(ReferralService::class)->codeFor($test->referrer)->code;
    expect(app(ReferralService::class)->attach($test->friend, $code))->not->toBeNull();
}

it('pays product commissions per item and the store default on the rest of the order', function (): void {
    referTheFriend($this, ['reward_type' => 'percent', 'reward_value' => 5]);
    $fixed = commissionProduct($this->workspace->id, 'FIX-1', 20, 'fixed', 3);
    $percent = commissionProduct($this->workspace->id, 'PCT-1', 50, 'percent', 10);
    $plain = commissionProduct($this->workspace->id, 'DEF-1', 40);

    $order = commissionOrder($this->friend, [[$fixed, 2], [$percent, 1], [$plain, 1]]);
    $transaction = app(ReferralService::class)->orderPlaced($order, $this->friend);

    // 2 × $3 fixed + 10% of $50 + 5% store default of the remaining $40.
    expect($transaction->reward_minor)->toBe(600 + 500 + 200)
        ->and($transaction->order_amount_minor)->toBe(13000)
        ->and($transaction->breakdown['lines'])->toHaveCount(2)
        ->and($transaction->breakdown['lines'][0])->toMatchArray(['sku' => 'FIX-1', 'quantity' => 2, 'type' => 'fixed', 'commission_minor' => 600])
        ->and($transaction->breakdown['lines'][1])->toMatchArray(['sku' => 'PCT-1', 'type' => 'percent', 'commission_minor' => 500])
        ->and($transaction->breakdown['default'])->toMatchArray(['source' => 'store', 'type' => 'percent', 'base_minor' => 4000, 'commission_minor' => 200]);
});

it('keeps the old whole-order reward when no product has its own commission', function (): void {
    referTheFriend($this, ['reward_type' => 'fixed', 'reward_value' => 10]);
    $plain = commissionProduct($this->workspace->id, 'DEF-1', 40);

    $transaction = app(ReferralService::class)->orderPlaced(commissionOrder($this->friend, [[$plain, 3]]), $this->friend);

    expect($transaction->reward_minor)->toBe(1000)
        ->and($transaction->breakdown['lines'])->toBe([])
        ->and($transaction->breakdown['default'])->toMatchArray(['type' => 'fixed', 'base_minor' => 12000, 'commission_minor' => 1000]);
});

it('applies the percent cap only to the default part and skips it when every item has its own commission', function (): void {
    referTheFriend($this, ['reward_type' => 'percent_capped', 'reward_value' => 50, 'reward_cap' => 4]);
    $fixed = commissionProduct($this->workspace->id, 'FIX-1', 20, 'fixed', 15);
    $plain = commissionProduct($this->workspace->id, 'DEF-1', 40);

    $mixed = app(ReferralService::class)->orderPlaced(commissionOrder($this->friend, [[$fixed, 1], [$plain, 1]]), $this->friend);
    expect($mixed->reward_minor)->toBe(1500 + 400);

    $onlyProducts = app(ReferralService::class)->orderPlaced(commissionOrder($this->friend, [[$fixed, 2]]), $this->friend);
    expect($onlyProducts->reward_minor)->toBe(3000)
        ->and($onlyProducts->breakdown['default'])->toBeNull()
        ->and(ReferralTransaction::query()->count())->toBe(2);
});

it('shows each product commission in the storefront product data for referral stores only', function (): void {
    referTheFriend($this, ['reward_type' => 'percent', 'reward_value' => 5]);
    $fixed = commissionProduct($this->workspace->id, 'FIX-1', 20, 'fixed', 3);
    $plain = commissionProduct($this->workspace->id, 'DEF-1', 40);
    $request = Request::create('/');

    expect((new ProductResource($fixed))->toArray($request)['referral_commission'])->toMatchArray(['source' => 'product', 'type' => 'fixed', 'amount' => '3.00'])
        ->and((new ProductResource($plain))->toArray($request)['referral_commission'])->toMatchArray(['source' => 'store', 'type' => 'percent', 'amount' => '2.00']);

    ReferralSetting::query()->where('workspace_id', $this->workspace->id)->update(['reward_type' => 'fixed', 'reward_value' => 10]);
    $other = User::factory()->create();
    $traditional = app(WorkspaceResolver::class)->current($other);
    $traditionalProduct = commissionProduct($traditional->id, 'TRD-1', 20, 'fixed', 3);

    StoreFeatures::flush();

    // A fixed store default is paid per order, so a product without its own commission shows no per-item amount.
    expect((new ProductResource($plain->fresh('variants')))->toArray($request)['referral_commission'])->toBeNull()
        ->and((new ProductResource($traditionalProduct))->toArray($request)['referral_commission'])->toBeNull();
});

it('lets a referral store owner set a product commission and hides the field for other stores', function (): void {
    $product = commissionProduct($this->workspace->id, 'FORM-1', 20);
    $edit = route('user.commerce.products.edit', ['product' => $product, 'step' => 1]);

    $this->actingAs($this->owner)->get($edit)->assertOk()->assertSee('data-referral-commission', false);

    $other = User::factory()->create();
    $traditional = app(WorkspaceResolver::class)->current($other);
    $otherProduct = commissionProduct($traditional->id, 'FORM-2', 20);
    $this->actingAs($other)->get(route('user.commerce.products.edit', ['product' => $otherProduct, 'step' => 1]))
        ->assertOk()->assertDontSee('data-referral-commission', false);
});

it('saves and validates a product commission from the product details form', function (): void {
    Permission::findOrCreate('commerce.manage', 'web');
    Permission::findOrCreate('commerce.view', 'web');
    $this->owner->givePermissionTo(['commerce.manage', 'commerce.view']);
    $product = commissionProduct($this->workspace->id, 'SAVE-1', 20);
    $save = fn (array $fields) => $this->actingAs($this->owner)->put(route('user.commerce.products.details.update', $product), ['name' => 'Saved product', 'default_stock' => 10, 'moq' => 1, ...$fields]);

    $save(['referral_commission_type' => 'percent', 'referral_commission_value' => 150])->assertSessionHasErrors('referral_commission_value');
    $save(['referral_commission_type' => 'bonus', 'referral_commission_value' => 5])->assertSessionHasErrors('referral_commission_type');
    $save(['referral_commission_type' => 'fixed', 'referral_commission_value' => ''])->assertSessionHasErrors('referral_commission_value');

    $save(['referral_commission_type' => 'percent', 'referral_commission_value' => 12.5])->assertSessionHasNoErrors();
    expect($product->fresh()->only(['referral_commission_type', 'referral_commission_value']))->toBe(['referral_commission_type' => 'percent', 'referral_commission_value' => '12.5000']);

    $save(['referral_commission_type' => '', 'referral_commission_value' => '7'])->assertSessionHasNoErrors();
    expect($product->fresh()->only(['referral_commission_type', 'referral_commission_value']))->toBe(['referral_commission_type' => null, 'referral_commission_value' => null]);
});
