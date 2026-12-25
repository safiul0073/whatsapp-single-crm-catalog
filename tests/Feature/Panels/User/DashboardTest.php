<?php

use App\Http\Middleware\EnsureOnboardingComplete;
use App\Http\Middleware\EnsureTwoFactorAuthenticated;
use App\Models\User;
use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderPayment;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\StorefrontPageView;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Currencies\Models\Currency;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(now()->setTime(12, 0));
    $this->owner = User::factory()->create(['name' => 'Jane Doe', 'avatar' => null]);
    $this->workspace = app(WorkspaceResolver::class)->current($this->owner);
    StoreOrderSetting::forWorkspace($this->workspace->id)->update(['currency' => 'USD']);
});

function dashboardOrder(Workspace $workspace, array $attributes = []): Order
{
    $order = Order::query()->create([
        'workspace_id' => $workspace->id,
        'number' => 'ORD-'.Str::random(10),
        'source' => 'storefront_checkout',
        'status' => 'awaiting_payment',
        'payment_state' => 'unpaid',
        'currency' => 'USD',
        'subtotal' => '100.00',
        'total' => '100.00',
        ...$attributes,
    ]);
    if (isset($attributes['created_at'])) {
        $order->forceFill(['created_at' => $attributes['created_at']])->saveQuietly();
    }

    return $order;
}

function dashboardCustomer(Workspace $workspace, string $name, mixed $registeredAt, string $source = 'storefront'): Customer
{
    $contact = Contact::query()->create(['workspace_id' => $workspace->id, 'name' => $name, 'phone' => '+1555'.random_int(1000000, 9999999)]);

    return Customer::query()->create(['workspace_id' => $workspace->id, 'contact_id' => $contact->id, 'verified_phone' => $contact->phone, 'registered_at' => $registeredAt, 'source' => $source]);
}

function dashboardStaff(Workspace $workspace, array $permissions): User
{
    $role = WorkspaceRole::query()->create(['workspace_id' => $workspace->id, 'name' => 'Limited', 'is_system' => false]);
    foreach (['workspace.view', ...$permissions] as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => $workspace->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $staff = User::factory()->create();
    $workspace->members()->attach($staff, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);

    return $staff;
}

function openDashboard(User $user, Workspace $workspace, mixed $range = null): TestResponse
{
    return test()->withoutMiddleware([EnsureOnboardingComplete::class, EnsureTwoFactorAuthenticated::class])
        ->actingAs($user)
        ->withSession(['active_workspace_id' => $workspace->id])
        ->get(route('user.dashboard', array_filter(['range' => $range])))
        ->assertOk();
}

/** @return array<string, array<string, mixed>> */
function dashboardStats(TestResponse $response): array
{
    return collect($response->viewData('stats'))->keyBy('label')->all();
}

it('redirects guests to login', function (): void {
    $this->get(route('user.dashboard'))->assertRedirect(route('login'));
});

it('counts every placed order as sales and compares with the previous period', function (): void {
    dashboardOrder($this->workspace, ['total' => '100.00']);
    dashboardOrder($this->workspace, ['total' => '200.50', 'status' => 'paid', 'payment_state' => 'paid', 'source' => 'pos']);
    dashboardOrder($this->workspace, ['total' => '900.00', 'status' => 'draft']);
    dashboardOrder($this->workspace, ['total' => '900.00', 'status' => 'cancelled']);
    dashboardOrder($this->workspace, ['total' => '150.25', 'created_at' => now()->subDays(35)]);
    dashboardOrder($this->workspace, ['total' => '700.00', 'created_at' => now()->subDays(70)]);
    dashboardOrder(app(WorkspaceResolver::class)->current(User::factory()->create()), ['total' => '5000.00']);

    $response = openDashboard($this->owner, $this->workspace);

    expect($response->viewData('orders')['count'])->toBe(2)
        ->and(array_sum($response->viewData('orders')['series']['sales']))->toBe(300.5)
        ->and(array_sum($response->viewData('orders')['series']['previous']))->toBe(150.25)
        ->and($response->viewData('orders')['series']['labels'])->toHaveCount(30)
        ->and($response->viewData('orders')['sources']->pluck('value', 'label')->all())->toBe(['POS' => 'USD 200.50', 'Online store' => 'USD 100.00']);
});

it('shows customer cards instead of sales and order progress cards', function (): void {
    $loyal = dashboardCustomer($this->workspace, 'Loyal Lee', now()->subDays(100));
    $fresh = dashboardCustomer($this->workspace, 'Fresh Fay', now()->subDays(2));
    dashboardCustomer($this->workspace, 'Quiet Quinn', now()->subDays(40));
    dashboardOrder($this->workspace, ['contact_id' => $loyal->contact_id, 'created_at' => now()->subDays(35)]);
    dashboardOrder($this->workspace, ['contact_id' => $loyal->contact_id, 'total' => '500.00']);
    dashboardOrder($this->workspace, ['contact_id' => $fresh->contact_id]);
    dashboardOrder($this->workspace, ['contact_id' => $fresh->contact_id]);
    dashboardOrder($this->workspace, ['contact_id' => $fresh->contact_id, 'total' => '900.00', 'status' => 'cancelled']);
    dashboardOrder($this->workspace, ['total' => '900.00']);

    $stats = array_map(fn (array $stat): array => [$stat['value'], $stat['trend']['text']], dashboardStats(openDashboard($this->owner, $this->workspace)));

    expect($stats)->toBe([
        'Total customers' => ['3', 'registered'],
        'New customers' => ['1', 'No change'],
        'Active buyers' => ['2', '↑ 100.0%'],
        'First-time buyers' => ['1', '50% of buyers'],
        'Returning buyers' => ['1', '50% of buyers'],
        'Never ordered' => ['1', 'registered'],
        'Open carts' => ['0', 'signed in'],
        'Store visitors' => ['0', 'No change'],
        'Cancelled orders' => ['1', '20% of orders'],
        'Pieces sold' => ['0', 'No change'],
    ]);
});

it('compares today with yesterday up to the same time', function (): void {
    $buyer = dashboardCustomer($this->workspace, 'Loyal Lee', now()->subDays(100));
    dashboardOrder($this->workspace, ['contact_id' => $buyer->contact_id, 'created_at' => now()->subHour()]);
    dashboardOrder($this->workspace, ['contact_id' => $buyer->contact_id, 'created_at' => now()->subDay()->subHour()]);
    dashboardOrder($this->workspace, ['contact_id' => $buyer->contact_id, 'created_at' => now()->subDay()->addHours(3)]);

    $response = openDashboard($this->owner, $this->workspace, 'today');

    expect($response->viewData('orders')['count'])->toBe(1)
        ->and(dashboardStats($response)['Active buyers'])->toMatchArray(['value' => '1', 'trend' => ['text' => 'No change', 'tone' => 'neutral']])
        ->and($response->viewData('orders')['series']['labels'])->toHaveCount(13)
        ->and($response->viewData('orders')['series']['orders'][11])->toBe(1);
});

it('converts other currencies and reports orders without an exchange rate', function (): void {
    Currency::query()->updateOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'exchange_rate' => 1, 'is_active' => true]);
    Currency::query()->updateOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'symbol' => '€', 'exchange_rate' => 0.5, 'is_active' => true]);
    $buyer = dashboardCustomer($this->workspace, 'Loyal Lee', now());
    $other = dashboardCustomer($this->workspace, 'Fresh Fay', now());
    dashboardOrder($this->workspace, ['contact_id' => $buyer->contact_id, 'total' => '10.00']);
    dashboardOrder($this->workspace, ['contact_id' => $buyer->contact_id, 'total' => '10.00', 'currency' => 'EUR']);
    dashboardOrder($this->workspace, ['contact_id' => $other->contact_id, 'total' => '999.00', 'currency' => 'XXX']);

    $response = openDashboard($this->owner, $this->workspace)->assertSee('1 order has no exchange rate');

    expect(array_sum($response->viewData('orders')['series']['sales']))->toBe(30.0)
        ->and($response->viewData('orders')['count'])->toBe(3);
});

it('lists the work waiting for the owner', function (): void {
    dashboardOrder($this->workspace, ['payment_state' => 'submitted']);
    $partial = dashboardOrder($this->workspace, ['payment_state' => 'partially_paid', 'created_at' => now()->subDays(200)]);
    OrderPayment::factory()->forOrder($partial, $this->owner)->create(['amount' => '30.00']);
    dashboardOrder($this->workspace, ['status' => 'packed', 'payment_state' => 'paid']);
    dashboardOrder($this->workspace, ['status' => 'shipped', 'payment_state' => 'paid', 'shipped_at' => now()]);
    dashboardOrder($this->workspace, ['status' => 'cancelled', 'payment_state' => 'submitted']);

    $response = openDashboard($this->owner, $this->workspace);
    $attention = collect($response->viewData('attention'))->keyBy('label');

    expect($attention->map->count->all())->toBe(['Payments to verify' => 1, 'Awaiting payment' => 1, 'Ready to ship' => 1])
        ->and($attention['Awaiting payment']['detail'])->toBe('USD 70.00 due')
        ->and($attention['Awaiting payment']['url'])->toBe(route('user.commerce.orders.index', ['payment_state' => 'partially_paid']));
});

it('groups low stock by product and tells retail from wholesale', function (): void {
    foreach (['retail' => [0, 0, 2], 'wholesale' => [1, 50]] as $mode => $levels) {
        $product = Product::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Plain Tee', 'slug' => "plain-tee-{$mode}", 'selling_mode' => $mode, 'status' => 'active']);
        foreach ($levels as $index => $stock) {
            $product->variants()->create(['workspace_id' => $this->workspace->id, 'sku' => "{$mode}-{$index}", 'meta_retailer_id' => "{$mode}-{$index}", 'price' => 10, 'stock_quantity' => $stock, 'status' => 'active']);
        }
    }

    $low = openDashboard($this->owner, $this->workspace)->viewData('products')['low'];

    expect($low->map(fn (array $row): array => [$row['kind'], $row['out'], $row['low']])->all())->toBe([['Retail', 2, 1], ['Wholesale', 0, 1]]);
});

it('summarises new, active, returning and inactive customers', function (): void {
    $loyal = dashboardCustomer($this->workspace, 'Loyal Lee', now()->subDays(100));
    $fresh = dashboardCustomer($this->workspace, 'Fresh Fay', now()->subDays(2), 'mobile_app');
    dashboardCustomer($this->workspace, 'Quiet Quinn', now()->subDays(40), 'admin');
    dashboardOrder($this->workspace, ['contact_id' => $loyal->contact_id, 'created_at' => now()->subDays(90)]);
    dashboardOrder($this->workspace, ['contact_id' => $loyal->contact_id, 'total' => '500.00']);
    dashboardOrder($this->workspace, ['contact_id' => $fresh->contact_id]);
    dashboardOrder($this->workspace, ['contact_id' => $fresh->contact_id]);
    dashboardCustomer(app(WorkspaceResolver::class)->current(User::factory()->create()), 'Other Store', now());

    $customers = openDashboard($this->owner, $this->workspace)->assertSee('Customer overview')->assertDontSee('Other Store')->viewData('customers');

    expect($customers)->toMatchArray(['total' => 3, 'new' => 1, 'buyers' => 2, 'returning' => 1, 'returning_rate' => 50.0, 'never_ordered' => 1, 'open_carts' => 0])
        ->and($customers['new_trend']['text'])->toBe('No change')
        ->and(array_sum($customers['growth']['customers']))->toBe(1)
        ->and($customers['top']->pluck('sales', 'name')->all())->toBe(['Loyal Lee' => 'USD 500.00', 'Fresh Fay' => 'USD 200.00'])
        ->and($customers['newest']->pluck('orders', 'name')->all())->toBe(['Fresh Fay' => 2, 'Quiet Quinn' => 0, 'Loyal Lee' => 2])
        ->and($customers['channels']->pluck('value', 'label')->sortKeys()->all())->toBe(['Added by staff' => '1', 'Mobile App' => '1', 'Storefront' => '1']);
});

it('hides blocks staff may not see', function (array $permissions, array $visible, array $hidden): void {
    $customer = dashboardCustomer($this->workspace, 'Private Pat', now());
    dashboardOrder($this->workspace, ['contact_id' => $customer->contact_id, 'total' => '123.45']);

    $response = openDashboard(dashboardStaff($this->workspace, $permissions), $this->workspace);

    foreach ($visible as $text) {
        $response->assertSee($text);
    }
    foreach ($hidden as $text) {
        $response->assertDontSee($text);
    }
})->with([
    'no store access' => [[], ['Your role does not include store reports'], ['Store overview', 'Private Pat', '123.45']],
    'orders without prices or names' => [['commerce.orders.view'], ['Recent orders', 'Orders by status'], ['123.45', 'Private Pat', 'Customer overview', 'Low and out of stock']],
    'customers without prices' => [['commerce.customers.view'], ['Customer overview', 'Private Pat'], ['123.45', 'Recent orders']],
    'products only' => [['commerce.products.view'], ['Low and out of stock'], ['Top products', 'Recent orders', 'Customer overview']],
]);

it('renders an empty store without the old marketing cards', function (): void {
    openDashboard($this->owner, $this->workspace)
        ->assertViewIs('panels.user.dashboard')
        ->assertSee('All caught up')
        ->assertSee('No orders yet.')
        ->assertSee('No customers yet.')
        ->assertDontSee('Messages sent')
        ->assertDontSee('AI tokens')
        ->assertDontSee('Recent conversations');
});

it('breaks sales down by payment, country, category, size and color', function (): void {
    $category = Category::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Tees', 'slug' => 'tees']);
    $product = Product::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Plain Tee', 'slug' => 'plain-tee', 'selling_mode' => 'retail', 'category_id' => $category->id, 'status' => 'active']);
    $variant = $product->variants()->create(['workspace_id' => $this->workspace->id, 'sku' => 'TEE-M', 'meta_retailer_id' => 'TEE-M', 'price' => 10, 'stock_quantity' => 90, 'status' => 'active']);
    $us = dashboardOrder($this->workspace, ['total' => '75.00', 'shipping_address' => ['country' => 'US'], 'payment_state' => 'paid']);
    dashboardOrder($this->workspace, ['total' => '25.00', 'shipping_address' => ['country' => 'BD']]);
    $draft = dashboardOrder($this->workspace, ['status' => 'draft', 'shipping_address' => ['country' => 'FR']]);
    foreach ([[$us, 3, ['size' => 'M', 'color' => 'Black']], [$us, 1, ['size' => 'm', 'color' => 'Red']], [$draft, 50, ['size' => 'XL', 'color' => 'Blue']]] as [$order, $quantity, $attributes]) {
        $order->items()->create(['workspace_id' => $this->workspace->id, 'variant_id' => $variant->id, 'retailer_id' => 'TEE-M', 'product_name' => 'Plain Tee', 'attributes' => $attributes, 'quantity' => $quantity, 'unit_price' => '10.00', 'line_total' => 10 * $quantity]);
    }

    $response = openDashboard($this->owner, $this->workspace)->assertDontSee('Feature status');
    $orders = $response->viewData('orders');
    $products = $response->viewData('products');
    $values = fn ($rows): array => $rows->pluck('value', 'label')->all();

    expect($values($orders['payments']))->toBe(['Paid' => 'USD 75.00', 'Unpaid' => 'USD 25.00'])
        ->and($values($orders['countries']))->toBe(['United States' => 'USD 75.00', 'Bangladesh' => 'USD 25.00'])
        ->and($orders['hours']['orders'][12])->toBe(2)
        ->and(array_sum($orders['weekdays']['orders']))->toBe(2)
        ->and($values($products['categories']))->toBe(['Tees' => 'USD 40.00'])
        ->and($values($products['modes']))->toBe(['Retail' => 'USD 40.00'])
        ->and($values($products['sizes']))->toBe(['M' => '4'])
        ->and($values($products['colors']))->toBe(['Black' => '3', 'Red' => '1']);
});

it('shows how far store visitors get', function (): void {
    Product::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Plain Tee', 'slug' => 'plain-tee', 'status' => 'active']);
    $other = app(WorkspaceResolver::class)->current(User::factory()->create());
    $visit = function (Workspace $workspace, array $paths, string $device): void {
        $visitor = StorefrontVisitor::query()->create(['workspace_id' => $workspace->id, 'visitor_key' => (string) Str::uuid(), 'first_seen_at' => now(), 'last_seen_at' => now()]);
        foreach ($paths as $path) {
            StorefrontPageView::query()->create(['workspace_id' => $workspace->id, 'visitor_id' => $visitor->id, 'path' => $path, 'device' => $device, 'country_code' => 'US', 'viewed_at' => now()]);
        }
    };
    $visit($this->workspace, ['/', '/products/plain-tee', '/products/plain-tee?color=red', '/cart', '/checkout'], 'mobile');
    $visit($this->workspace, ['/', '/products'], 'desktop');
    $visit($other, ['/', '/checkout'], 'mobile');

    $traffic = openDashboard($this->owner, $this->workspace)->viewData('traffic');

    expect($traffic['funnel']->pluck('value')->all())->toBe(['2', '1', '1'])
        ->and($traffic['funnel']->pluck('share')->all())->toBe([100.0, 50.0, 50.0])
        ->and(array_sum($traffic['series']['visitors']))->toBe(2)
        ->and($traffic['countries']->pluck('value', 'label')->all())->toBe(['United States' => '2'])
        ->and($traffic['viewed']->pluck('value')->all())->toBe(['2']);
});

it('ranks the top five cities by customers and by visitors', function (): void {
    $other = app(WorkspaceResolver::class)->current(User::factory()->create());
    $add = function (Workspace $workspace, ?string $contactCity, ?string $addressCity = null): void {
        $customer = dashboardCustomer($workspace, 'City Customer', now()->subDays(200));
        $customer->contact->update(['city' => $contactCity]);
        if ($addressCity) {
            $customer->addresses()->create(['workspace_id' => $workspace->id, 'address' => ['city' => 'Old Town'], 'is_default' => false]);
            $customer->addresses()->create(['workspace_id' => $workspace->id, 'address' => ['city' => $addressCity], 'is_default' => true]);
        }
    };
    $add($this->workspace, 'Dhaka');
    $add($this->workspace, 'Sylhet', ' dhaka ');
    $add($this->workspace, null, 'Dhaka');
    $add($this->workspace, 'Khulna');
    $add($this->workspace, 'Khulna');
    $add($this->workspace, null);
    foreach (['A', 'B', 'C', 'D'] as $city) {
        $add($this->workspace, $city);
    }
    $add($other, 'Elsewhere');

    foreach ([[$this->workspace, 'Paris', 'FR', 0], [$this->workspace, 'Paris', 'FR', 0], [$this->workspace, 'Paris', 'US', 0], [$this->workspace, null, 'US', 0], [$this->workspace, 'Rome', 'IT', 60], [$other, 'Oslo', 'NO', 0]] as [$workspace, $city, $country, $daysAgo]) {
        $visitor = StorefrontVisitor::query()->create(['workspace_id' => $workspace->id, 'visitor_key' => (string) Str::uuid(), 'first_seen_at' => now(), 'last_seen_at' => now()]);
        foreach (['/', '/products'] as $path) {
            StorefrontPageView::query()->create(['workspace_id' => $workspace->id, 'visitor_id' => $visitor->id, 'path' => $path, 'city' => $city, 'country_code' => $country, 'viewed_at' => now()->subDays($daysAgo)]);
        }
    }

    $cities = openDashboard($this->owner, $this->workspace)->assertSee('Top 5 cities by customers')->assertSee('Top 5 cities by visitors')->viewData('cities');

    expect($cities['customers']->all())->toHaveCount(5)->toMatchArray(['Dhaka' => 3, 'Khulna' => 2])
        ->and($cities['customers']->keys()->first())->toBe('Dhaka')
        ->and($cities['visitors']->all())->toBe(['Paris, FR' => 2, 'Paris, US' => 1]);
});

it('falls back to 30 days for an unknown range', function (mixed $range): void {
    openDashboard($this->owner, $this->workspace, $range)->assertViewHas('range', '30d');
})->with(['unknown' => '365d', 'array' => [['7d']]]);

it('falls back to the user initial in the topbar when no avatar exists', function (): void {
    expect(openDashboard($this->owner, $this->workspace)->getContent())
        ->toMatch('/<span\s+class="[^"]*bg-deep[^"]*">\s*JA\s*<\/span>/');
});
