<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductColor;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Events\LiveSalesRingEvent;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Commerce\Storefront\Services\ProductFunnelService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'storefront.platform_secret' => str_repeat('p', 40), 'cache.default' => 'array']);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    Queue::fake();
    Event::fake([LiveSalesChatEvent::class, LiveSalesRingEvent::class]);
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active']);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active']);
    foreach ([$this->store, $this->other] as $w) {
        StoreDomain::query()->create(['workspace_id' => $w->id, 'host' => $w->slug.'.localhost', 'is_primary' => true, 'status' => 'active', 'verification_token' => 'test', 'type' => 'system']);
    }
    $this->headers = ['X-Storefront-Secret' => str_repeat('p', 40), 'X-Store-Host' => 'one.localhost'];
    $this->product = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Shirt', 'slug' => 'shirt', 'sku' => 'shirt', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 20]);
    $this->m = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $this->product->id, 'sku' => 'shirt-m', 'meta_retailer_id' => 'shirt-m', 'size' => 'M', 'price' => 20, 'stock_quantity' => 9, 'status' => 'active']);
    $this->black = ProductColor::query()->create(['workspace_id' => $this->store->id, 'product_id' => $this->product->id, 'name' => 'Black', 'slug' => 'black']);
    $this->visitor = StorefrontVisitor::query()->create(['workspace_id' => $this->store->id, 'visitor_key' => (string) Str::uuid(), 'first_seen_at' => now(), 'last_seen_at' => now()]);

    Schema::dropIfExists('users');
    (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
    (require database_path('migrations/2026_02_09_055051_create_permission_tables.php'))->up();
    (require app_path('Modules/Settings/Database/Migrations/2026_02_09_120000_create_settings_table.php'))->up();
    (require app_path('Modules/SystemNotifications/Database/Migrations/2026_03_29_000001_create_system_notifications_table.php'))->up();
    Gate::before(fn ($user, $ability) => true);
    $this->agent = User::factory()->create();
    $this->store->update(['owner_id' => $this->agent->id]);
    WorkspaceMember::query()->create(['workspace_id' => $this->store->id, 'user_id' => $this->agent->id, 'role' => 'owner', 'is_active' => true]);
    $this->actingAs($this->agent);
    $this->owner = "/dashboard/commerce/visitors/{$this->visitor->id}";
    $this->shop = '/api/storefront/v1/live-sales';
    $this->key = ['visitor_key' => $this->visitor->visitor_key];
});

afterEach(function (): void {
    DB::disconnect('sqlite');
});

/** An order for one line of the shirt. */
function shirtOrder(object $test, string $source, string $status = 'paid', string $color = 'Black', int $quantity = 6): void
{
    $order = Order::query()->create(['workspace_id' => $test->store->id, 'number' => 'ORD-'.Str::random(8), 'source' => $source, 'status' => $status, 'currency' => 'USD', 'total' => 20]);
    $order->items()->create(['workspace_id' => $test->store->id, 'variant_id' => $test->m->id, 'retailer_id' => 'shirt-m', 'product_name' => 'Shirt', 'attributes' => ['color' => $color], 'quantity' => $quantity, 'unit_price' => 20, 'line_total' => 20]);
}

it('counts each step once per visitor and day, and ignores other stores and bots', function (): void {
    $foreign = Product::query()->create(['workspace_id' => $this->other->id, 'name' => 'Cap', 'slug' => 'cap', 'sku' => 'cap', 'status' => 'active', 'visibility' => 'published']);
    $shown = fn (string $key) => $this->postJson('/api/storefront/v1/track/impressions', ['visitor_key' => $key, 'product_ids' => [$this->product->id, $foreign->id]], $this->headers)->assertNoContent();
    $shown($this->visitor->visitor_key);
    $shown($this->visitor->visitor_key);
    $shown((string) Str::uuid());
    $bot = StorefrontVisitor::query()->create(['workspace_id' => $this->store->id, 'visitor_key' => (string) Str::uuid(), 'device' => 'bot', 'first_seen_at' => now(), 'last_seen_at' => now()]);
    $shown($bot->visitor_key);

    $token = $this->postJson('/api/storefront/v1/cart', [], $this->headers)->json('data.cart_token');
    $this->postJson('/api/storefront/v1/cart/items', ['variant_id' => $this->m->id, 'quantity' => 2], [...$this->headers, 'X-Cart-Token' => $token])->assertOk();
    foreach (['/products/shirt', '/en/products/shirt?color=black', '/checkout', '/checkout'] as $path) {
        $this->postJson('/api/storefront/v1/track/page-view', [...$this->key, 'path' => $path], [...$this->headers, 'X-Cart-Token' => $token])->assertNoContent();
    }
    shirtOrder($this, 'storefront_checkout');
    shirtOrder($this, 'storefront_checkout', 'cancelled');
    shirtOrder($this, 'pos');

    $report = app(ProductFunnelService::class)->report($this->store->id, today()->startOfDay(), today()->endOfDay());
    expect($report['rows']->sole())->toMatchArray(['shown' => 1, 'views' => 2, 'viewers' => 1, 'carts' => 1, 'checkouts' => 1, 'orders' => 1, 'pieces' => 6, 'conversion' => 100.0, 'color' => 'Black', 'not_selling' => false])
        ->and($report['totals'])->toMatchArray(['shown' => 1, 'viewers' => 1, 'carts' => 1, 'checkouts' => 1, 'orders' => 1]);
});

it('finds products people open but do not order, and ranks the colors they do', function (): void {
    foreach (range(1, ProductFunnelService::NOT_SELLING_VIEWERS) as $i) {
        $this->postJson('/api/storefront/v1/track/page-view', ['visitor_key' => (string) Str::uuid(), 'path' => '/products/shirt'], $this->headers)->assertNoContent();
    }
    $this->get('/dashboard/commerce/visitors/products?show=not_selling')->assertOk()->assertSee('Viewed, not selling (1)')->assertSee('Shirt');

    shirtOrder($this, 'storefront_checkout', color: 'Navy', quantity: 12);
    shirtOrder($this, 'storefront_checkout', color: 'Black', quantity: 6);
    $this->get('/dashboard/commerce/visitors/products?show=not_selling')->assertOk()->assertSee('Viewed, not selling (0)')->assertSeeInOrder(['Navy', '12 pieces', 'Black', '6 pieces']);
});
