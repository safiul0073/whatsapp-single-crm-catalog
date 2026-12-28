<?php

use App\Models\User;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\ProductReview;
use App\Modules\Commerce\Storefront\Services\SmartFitService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use App\Services\Navigation\WorkspaceNavigationRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['commerce.products.view', 'commerce.products.manage'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }
    Queue::fake();
    StoreFeatures::flush();
    $this->merchant = User::factory()->create();
    $this->store = app(WorkspaceResolver::class)->current($this->merchant);
    $this->merchant->givePermissionTo(['commerce.products.view', 'commerce.products.manage']);
    $this->actingAs($this->merchant);
});

function fitAdminProduct(string $name, array $with = [], ?int $store = null): Product
{
    $store ??= test()->store->id;
    $product = Product::query()->create([
        'workspace_id' => $store, 'name' => $name, 'slug' => str($name)->slug(), 'sku' => str($name)->slug(), 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 20, 'wizard_step' => 9,
        'size_chart' => ['unit' => 'inch', 'measured' => 'round', 'columns' => ['Chest'], 'rows' => [['size' => 'M', 'values' => ['42']], ['size' => 'L', 'values' => ['44']], ['size' => 'XL', 'values' => ['46']]]],
        'smart_fit' => ['group' => 'men', 'fit' => 'regular'], ...$with,
    ]);
    $option = $product->options()->create(['workspace_id' => $store, 'name' => 'Size', 'code' => 'size']);
    foreach (['M', 'L', 'XL'] as $i => $size) {
        $option->values()->create(['workspace_id' => $store, 'value' => $size, 'code' => strtolower($size), 'sort_order' => $i]);
    }

    return $product;
}

function fitAdminMember(array $permissions): User
{
    $role = WorkspaceRole::query()->create(['workspace_id' => test()->store->id, 'name' => 'Role '.uniqid(), 'is_system' => false]);
    foreach (['workspace.view', ...$permissions] as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => test()->store->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $member = User::factory()->create();
    test()->store->members()->attach($member, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);

    return $member;
}

function fitAdminUrl(string $tab = 'products', array $query = []): string
{
    return route('user.commerce.smart-fit.index', ['tab' => $tab, ...$query]);
}

it('is listed in the sidebar for people who may see products', function (): void {
    $labels = fn (User $user): array => collect(app(WorkspaceNavigationRegistry::class)->forUser($user)['modules'])->pluck('groups')->flatten()->all();

    expect($labels($this->merchant))->toContain('Smart Fit');
    $member = fitAdminMember(['commerce.orders.view']);
    $this->actingAs($member);
    expect($labels($member))->not->toContain('Smart Fit');
});

it('sorts products by what they need', function (): void {
    fitAdminProduct('Ready hoodie');
    fitAdminProduct('Old hoodie', ['smart_fit' => null]);
    fitAdminProduct('Bare hoodie', ['size_chart' => null]);
    fitAdminProduct('Hidden hoodie', ['smart_fit' => ['enabled' => false]]);
    fitAdminProduct('Foreign hoodie', [], Workspace::query()->create(['name' => 'Two', 'slug' => 'two-'.uniqid(), 'status' => 'active'])->id);

    $this->get(fitAdminUrl())->assertOk()->assertSee('Old hoodie')->assertSee('Choose who the product is for.')->assertDontSee('Ready hoodie');
    foreach (['missing' => 'Bare hoodie', 'off' => 'Hidden hoodie', 'ready' => 'Ready hoodie'] as $list => $name) {
        $this->get(fitAdminUrl('products', ['list' => $list]))->assertOk()->assertSee($name)->assertDontSee('Old hoodie')->assertDontSee('Foreign hoodie');
    }
});

it('saves and resets the rules and refuses rules that make no sense', function (): void {
    $service = app(SmartFitService::class);
    $rules = $service->defaults();
    $this->get(fitAdminUrl('rules'))->assertOk()->assertSee('Save rules');

    $bad = $rules;
    $bad['rules']['men']['chest']['slim'] = 30;
    $bad['stretch']['low'] = 50;
    $this->put(route('user.commerce.smart-fit.rules'), $bad)->assertSessionHasErrors(['rules.men.chest', 'stretch']);
    unset($bad['feedback']);
    $this->put(route('user.commerce.smart-fit.rules'), $bad)->assertSessionHasErrors('feedback.min_replies');
    expect($service->settings($this->store->id))->toBe($rules);

    $rules['rules']['women']['chest']['regular'] = 9.5;
    $this->put(route('user.commerce.smart-fit.rules'), $rules)->assertSessionHasNoErrors()->assertRedirect();
    $this->put(route('user.commerce.smart-fit.settings'), ['enabled' => 0])->assertSessionHasNoErrors();
    expect($service->settings($this->store->id)['rules']['women']['chest']['regular'])->toBe(9.5)->and(StoreFeatures::smartFitEnabled($this->store->id))->toBeFalse();

    $this->delete(route('user.commerce.smart-fit.rules.reset'))->assertRedirect();
    expect($service->settings($this->store->id))->toBe($service->defaults())->and(StoreFeatures::smartFitEnabled($this->store->id))->toBeFalse();
});

it('tries the rules on a made-up body', function (): void {
    $product = fitAdminProduct('Ready hoodie');
    $this->from(fitAdminUrl('rules'))->followingRedirects()->post(route('user.commerce.smart-fit.test'), ['product_id' => $product->id, 'group' => 'men', 'height' => 177.8, 'weight' => 79.8, 'body_type' => 'regular', 'preference' => 'regular'])
        ->assertOk()->assertSeeInOrder(['Suggested size', 'L', 'Chest, estimated']);
    $this->from(fitAdminUrl('rules'))->followingRedirects()->post(route('user.commerce.smart-fit.test'), ['product_id' => $product->id])->assertSee('More is needed: Height, Weight.');
    $this->post(route('user.commerce.smart-fit.test'), ['product_id' => fitAdminProduct('Bare', ['size_chart' => null])->id])->assertSessionHasErrors('product_id');
});

it('shows buyer feedback and applies a suggestion when asked', function (): void {
    $product = fitAdminProduct('Ready hoodie');
    foreach (range(1, 10) as $n) {
        $contact = Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Buyer '.$n, 'phone' => '+1415555010'.$n]);
        $customer = Customer::query()->create(['workspace_id' => $this->store->id, 'contact_id' => $contact->id, 'source' => 'website', 'verified_at' => now(), 'verified_phone' => '+1415555010'.$n]);
        ProductReview::query()->create(['workspace_id' => $this->store->id, 'customer_id' => $customer->id, 'product_id' => $product->id, 'rating' => 4, 'body' => 'ok', 'status' => 'approved', 'fit_feedback' => $n < 8 ? 'too_small' : 'true_to_size', 'fit_size' => 'L', 'fit_feedback_at' => now()]);
    }
    $this->get(fitAdminUrl('feedback'))->assertOk()->assertSee('70% of the last 10 answers')->assertSee('+0.5 size bigger')->assertDontSee('Buyer 1');

    $this->post(route('user.commerce.smart-fit.adjust', $product))->assertSessionHas('success');
    expect($product->fresh()->smart_fit)->toMatchArray(['shift' => 0.5, 'group' => 'men']);
    $this->post(route('user.commerce.smart-fit.adjust', $product))->assertSessionHas('error');
    $this->get(fitAdminUrl('feedback'))->assertDontSee('70% of the last');
});

it('keeps viewers from changing anything and other stores out', function (): void {
    $foreign = fitAdminProduct('Foreign', [], Workspace::query()->create(['name' => 'Two', 'slug' => 'two-'.uniqid(), 'status' => 'active'])->id);
    $this->post(route('user.commerce.smart-fit.adjust', $foreign))->assertNotFound();
    $this->post(route('user.commerce.smart-fit.test'), ['product_id' => $foreign->id])->assertNotFound();

    $this->actingAs(fitAdminMember(['commerce.products.view']));
    $this->get(fitAdminUrl('rules'))->assertOk()->assertDontSee('Save rules');
    $this->put(route('user.commerce.smart-fit.settings'), ['enabled' => 0])->assertForbidden();
    $this->actingAs(fitAdminMember([]))->get(fitAdminUrl())->assertForbidden();
});

it('saves the Smart Fit answers with the size chart', function (): void {
    $product = fitAdminProduct("Women's hoodie", ['smart_fit' => null]);
    $edit = route('user.commerce.products.edit', ['product' => $product, 'step' => 3]);
    $this->get($edit)->assertOk()->assertSee('How was this chart measured?')->assertSee('Choose who the product is for.')->assertSee('<option value="women" selected>', false);

    $payload = [
        'next_step' => 4,
        'options' => [['code' => 'size', 'name' => 'Size', 'values' => array_map(fn (string $s): array => ['value' => $s, 'weight' => '', 'weight_unit' => 'kg'], ['M', 'L', 'XL'])]],
        'size_chart' => ['unit' => 'inch', 'measured' => 'flat', 'columns' => ['Chest'], 'rows' => [['size' => 'M', 'values' => ['21']], ['size' => 'L', 'values' => ['22']], ['size' => 'XL', 'values' => ['23']]]],
        'smart_fit' => ['enabled' => '1', 'group' => 'women', 'fit' => 'relaxed', 'stretch' => 'low', 'elastic_waist' => '0', 'shift' => '0.5'],
    ];
    $url = route('user.commerce.products.options.update', $product);
    $this->put($url, [...$payload, 'smart_fit' => [...$payload['smart_fit'], 'shift' => '0.3', 'fit' => 'tight']])->assertSessionHasErrors(['smart_fit.shift', 'smart_fit.fit']);
    $this->put($url, $payload)->assertSessionHasNoErrors();
    $saved = $product->fresh();
    expect($saved->size_chart['measured'])->toBe('flat')
        ->and($saved->smart_fit)->toMatchArray(['enabled' => true, 'group' => 'women', 'fit' => 'relaxed', 'stretch' => 'low', 'elastic_waist' => false, 'shift' => 0.5])
        ->and($saved->smart_fit['adjusted_at'])->not->toBeNull()
        ->and(app(SmartFitService::class)->ready($saved))->toBeTrue();
    $this->get($edit)->assertSee('This chart is ready.');

    // Sizes can still be saved without a chart.
    unset($payload['size_chart'], $payload['smart_fit']);
    $this->put($url, $payload)->assertSessionHasNoErrors();
    expect($product->fresh()->smart_fit['group'])->toBe('women');
});
