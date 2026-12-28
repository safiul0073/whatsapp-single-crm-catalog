<?php

use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\CustomerBodyProfile;
use App\Modules\Commerce\Storefront\Models\ProductReview;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Services\SmartFitService;
use App\Modules\Commerce\Storefront\Services\StaffCustomerLoginService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'storefront.platform_secret' => str_repeat('p', 40), 'cache.default' => 'array']);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    Queue::fake();
    StoreFeatures::flush();
    foreach (['one', 'two'] as $slug) {
        $store = Workspace::query()->create(['name' => $slug, 'slug' => $slug, 'status' => 'active']);
        StoreDomain::query()->create(['workspace_id' => $store->id, 'host' => $slug.'.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
        $this->{$slug} = $store;
    }
    $this->headers = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost'];
    $this->product = Product::query()->create([
        'workspace_id' => $this->one->id, 'name' => 'Tracksuit', 'slug' => 'tracksuit', 'sku' => 'tracksuit', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 20,
        'size_chart' => ['unit' => 'inch', 'measured' => 'round', 'columns' => ['Chest'], 'rows' => [['size' => 'M', 'values' => ['42']], ['size' => 'L', 'values' => ['44']], ['size' => 'XL', 'values' => ['46']]]],
        'smart_fit' => ['group' => 'men', 'fit' => 'regular'],
    ]);
    $option = $this->product->options()->create(['workspace_id' => $this->one->id, 'name' => 'Size', 'code' => 'size']);
    foreach (['M', 'L', 'XL'] as $i => $size) {
        $option->values()->create(['workspace_id' => $this->one->id, 'value' => $size, 'code' => strtolower($size), 'sort_order' => $i]);
        $this->{$size} = ProductVariant::query()->create(['workspace_id' => $this->one->id, 'product_id' => $this->product->id, 'sku' => 't-'.$size, 'meta_retailer_id' => 't-'.$size, 'size' => $size, 'price' => 20, 'stock_quantity' => 9, 'status' => 'active']);
    }
    $contact = Contact::query()->create(['workspace_id' => $this->one->id, 'name' => 'Maya Brooks', 'phone' => '+14155550101']);
    $this->maya = Customer::query()->create(['workspace_id' => $this->one->id, 'contact_id' => $contact->id, 'source' => 'website', 'verified_at' => now(), 'verified_phone' => '+14155550101']);
});

afterEach(function (): void {
    DB::disconnect('sqlite');
});

const FIT_API = '/api/storefront/v1';

const FIT_PROFILE = ['group' => 'men', 'height' => 177.8, 'weight' => 79.8, 'body_type' => 'regular', 'preference' => 'regular', 'usual_size' => 'L', 'chest' => null, 'units' => 'imperial'];

function fitAs(object $test, array $abilities = ['storefront']): array
{
    app('auth')->forgetGuards();

    return [...$test->headers, 'Authorization' => 'Bearer '.$test->maya->createToken('storefront', $abilities, now()->addDay())->plainTextToken];
}

function fitOrder(object $test, ProductVariant $variant, string $status = 'completed'): void
{
    $order = Order::query()->create(['workspace_id' => $test->one->id, 'contact_id' => $test->maya->contact_id, 'number' => 'T-'.Order::query()->count(), 'source' => 'website', 'status' => $status, 'currency' => 'USD', 'total' => 20]);
    $order->items()->create(['workspace_id' => $test->one->id, 'variant_id' => $variant->id, 'retailer_id' => $variant->sku, 'sku' => $variant->sku, 'product_name' => 'Tracksuit', 'quantity' => 1, 'unit_price' => 20, 'line_total' => 20]);
}

it('suggests a size to guests on the website and in the app without keeping anything', function (): void {
    foreach ([FIT_API, '/api/v1/mobile/storefront'] as $api) {
        $this->postJson($api.'/catalog/products/tracksuit/fit', ['height' => 177.8, 'weight' => 79.8], $this->headers)
            ->assertOk()->assertJsonPath('data.status', 'recommended')->assertJsonPath('data.size', 'L');
    }
    $this->postJson(FIT_API.'/catalog/products/tracksuit/fit', [], $this->headers)->assertOk()->assertJsonPath('data.status', 'needs_more');
    $this->postJson(FIT_API.'/catalog/products/tracksuit/fit', ['height' => 1778, 'weight' => 'heavy', 'body_type' => 'x'], $this->headers)
        ->assertJsonValidationErrors(['height', 'weight', 'body_type']);
    expect(CustomerBodyProfile::query()->count())->toBe(0);
});

it('is offered only for ready products of the same store', function (): void {
    $this->getJson(FIT_API.'/catalog/products/tracksuit', $this->headers)->assertJsonPath('data.smart_fit', ['ready' => true, 'group' => 'men', 'buyers_say' => null]);
    $this->getJson(FIT_API.'/catalog/products', $this->headers)->assertJsonPath('data.0.smart_fit', ['ready' => true, 'group' => 'men']);
    $this->postJson(FIT_API.'/catalog/products/tracksuit/fit', [], [...$this->headers, 'X-Store-Host' => 'two.localhost'])->assertNotFound();

    $this->product->update(['size_chart' => null]);
    $this->getJson(FIT_API.'/catalog/products/tracksuit', $this->headers)->assertJsonPath('data.smart_fit.ready', false);
    $this->postJson(FIT_API.'/catalog/products/tracksuit/fit', ['height' => 177.8, 'weight' => 79.8], $this->headers)->assertNotFound();
});

it('keeps the store rules out of the public settings', function (): void {
    app(SmartFitService::class)->saveSettings($this->one->id, ['enabled' => true, 'rules' => app(SmartFitService::class)->defaults()['rules']]);

    expect($this->getJson(FIT_API.'/cms/settings', $this->headers)->assertOk()->json('data.smart_fit'))->toBe(['enabled' => true]);
    app(SmartFitService::class)->saveSettings($this->one->id, ['enabled' => false]);
    expect($this->getJson(FIT_API.'/cms/settings', $this->headers)->json('data.smart_fit'))->toBe(['enabled' => false]);
});

it('saves a body profile only with consent, encrypted, and lets the customer delete it', function (): void {
    $url = FIT_API.'/me/body-profile';
    $this->getJson($url, $this->headers)->assertUnauthorized();
    $auth = fitAs($this);
    $this->getJson($url, $auth)->assertOk()->assertJsonPath('data', null);
    $this->putJson($url, FIT_PROFILE, $auth)->assertJsonValidationErrors('consent');
    $this->putJson($url, [...FIT_PROFILE, 'consent' => true], $auth)->assertOk()->assertJsonPath('data.height', 177.8)->assertJsonMissingPath('data.chest')->assertJsonMissingPath('data.consent');

    $row = DB::table('commerce_customer_body_profiles')->sole();
    expect($row->measurements)->not->toContain('177.8')->and($row->consented_at)->not->toBeNull()->and($row->workspace_id)->toBe($this->one->id);
    $this->putJson($url, ['height' => 180, 'weight' => 82, 'consent' => true], $auth)->assertOk();
    expect($this->getJson($url, $auth)->json('data'))->toHaveKeys(['height', 'weight', 'updated_at'])->not->toHaveKey('usual_size')
        ->and($this->getJson(FIT_API.'/me', $auth)->getContent())->not->toContain('measurements');

    $this->deleteJson($url, [], $auth)->assertOk()->assertJsonPath('data', null);
    expect(CustomerBodyProfile::query()->count())->toBe(0);
});

it('hides the body profile from staff and removes it with the account', function (): void {
    $this->putJson(FIT_API.'/me/body-profile', [...FIT_PROFILE, 'consent' => true], fitAs($this))->assertOk();
    $staff = fitAs($this, ['storefront', StaffCustomerLoginService::ABILITY]);
    $this->getJson(FIT_API.'/me/body-profile', $staff)->assertForbidden();
    $this->putJson(FIT_API.'/me/body-profile', [...FIT_PROFILE, 'consent' => true], $staff)->assertForbidden();
    $this->deleteJson(FIT_API.'/me/body-profile', [], $staff)->assertForbidden();

    $this->deleteJson(FIT_API.'/me', [], fitAs($this))->assertOk();
    expect(CustomerBodyProfile::query()->count())->toBe(0);
});

it('takes a fit answer with a review and older apps do not erase it', function (): void {
    fitOrder($this, $this->L);
    fitOrder($this, $this->XL);
    fitOrder($this, $this->M, 'cancelled');
    $auth = fitAs($this);
    $url = FIT_API.'/catalog/products/tracksuit';
    $this->getJson($url.'/review-eligibility', $auth)->assertJsonPath('data.can_review', true)->assertJsonPath('data.sizes', ['L', 'XL']);

    $this->postJson($url.'/reviews', ['rating' => 5, 'body' => 'Nice', 'fit_feedback' => 'huge'], $auth)->assertJsonValidationErrors('fit_feedback');
    $this->postJson($url.'/reviews', ['rating' => 5, 'body' => 'Nice', 'fit_feedback' => 'too_small', 'fit_size' => 'L'], $auth)
        ->assertCreated()->assertJsonPath('data.fit_feedback', 'too_small')->assertJsonPath('data.fit_size', 'L');
    $answered = ProductReview::query()->sole()->fit_feedback_at;

    $this->travel(2)->hours();
    $this->postJson($url.'/reviews', ['rating' => 4, 'body' => 'Still nice'], $auth)->assertCreated()->assertJsonPath('data.fit_feedback', 'too_small');
    $this->postJson($url.'/reviews', ['rating' => 4, 'body' => 'Same fit', 'fit_feedback' => 'too_small', 'fit_size' => 'L'], $auth)->assertCreated();
    expect(ProductReview::query()->sole()->fit_feedback_at->equalTo($answered))->toBeTrue();
    // A size that was never bought is not believed.
    $this->postJson($url.'/reviews', ['rating' => 4, 'body' => 'x', 'fit_feedback' => 'too_large', 'fit_size' => 'M'], $auth)->assertJsonPath('data.fit_size', null);

    ProductReview::query()->sole()->update(['status' => 'approved']);
    $this->getJson($url.'/reviews', $this->headers)->assertJsonPath('data.data.0.fit_feedback', 'too_large');
    $this->getJson($url.'/review-eligibility', $auth)->assertJsonPath('data.review.fit_feedback', 'too_large');
    $this->postJson($url.'/reviews', ['rating' => 4, 'body' => 'x', 'fit_feedback' => null], $auth)->assertJsonPath('data.fit_feedback', null);
});
