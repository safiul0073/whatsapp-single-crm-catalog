<?php

use App\Models\User;
use App\Modules\Commerce\Jobs\NotifyOrderEvent;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderItem;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Commerce\Storefront\Services\LiveSalesService;
use App\Modules\Media\Models\Media;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    Queue::fake();
    Event::fake([LiveSalesChatEvent::class]);
    Schema::dropIfExists('users');
    (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
    (require database_path('migrations/2026_02_09_055051_create_permission_tables.php'))->up();
    (require app_path('Modules/Settings/Database/Migrations/2026_02_09_120000_create_settings_table.php'))->up();
    (require app_path('Modules/SystemNotifications/Database/Migrations/2026_03_29_000001_create_system_notifications_table.php'))->up();
    Carbon::setTestNow(Carbon::parse('2026-12-26 10:30:00', 'UTC'));
    $this->owner = User::factory()->create();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'timezone' => 'Asia/Dhaka', 'owner_id' => $this->owner->id]);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active', 'owner_id' => $this->owner->id]);
    WorkspaceMember::query()->create(['workspace_id' => $this->store->id, 'user_id' => $this->owner->id, 'role' => 'owner', 'is_active' => true]);
    $this->base = "/api/v1/mobile/workspaces/{$this->store->id}";
});

afterEach(function (): void {
    Carbon::setTestNow();
    DB::disconnect('sqlite');
});

function homeOrder(Workspace $store, string $status, string $total, ?string $paidAt, string $createdAt = '2026-12-20 09:00:00', string $currency = 'USD'): Order
{
    $order = Order::query()->create(['workspace_id' => $store->id, 'number' => 'ORD-'.Str::random(6), 'status' => $status, 'currency' => $currency, 'subtotal' => $total, 'total' => $total, 'payment_state' => $paidAt ? 'paid' : 'unpaid', 'paid_at' => $paidAt]);
    $order->forceFill(['created_at' => $createdAt])->save();

    return $order;
}

it('sums today\'s paid sales by hour in the store timezone, with unpaid and new orders', function (): void {
    homeOrder($this->store, 'paid', '40.50', '2026-12-26 02:00:00');
    homeOrder($this->store, 'shipped', '10.00', '2026-12-25 19:00:00');
    homeOrder($this->store, 'completed', '20.00', '2026-12-25 17:00:00');
    homeOrder($this->store, 'cancelled', '99.00', '2026-12-26 03:00:00');
    homeOrder($this->store, 'paid', '70.00', '2026-12-26 03:00:00', currency: 'EUR');
    homeOrder($this->store, 'awaiting_payment', '15.25', null, '2026-12-26 09:00:00');
    homeOrder($this->store, 'awaiting_payment', '15.00', null);
    homeOrder($this->other, 'paid', '500.00', '2026-12-26 02:00:00');
    $visitor = StorefrontVisitor::query()->create(['workspace_id' => $this->store->id, 'visitor_key' => (string) Str::uuid(), 'first_seen_at' => now(), 'last_seen_at' => now()]);
    app(LiveSalesService::class)->customerSend($visitor, 'Is this in stock?');
    Sanctum::actingAs($this->owner);

    $summary = $this->getJson("{$this->base}/dashboard/summary")->assertOk()
        ->assertJsonPath('data.currency', 'USD')
        ->assertJsonPath('data.timezone', 'Asia/Dhaka')
        ->assertJsonPath('data.date', '2026-12-26')
        ->assertJsonPath('data.sales.total', '50.50')
        ->assertJsonPath('data.sales.orders', 2)
        ->assertJsonPath('data.sales.yesterday_total', '20.00')
        ->assertJsonPath('data.unpaid', ['total' => '30.25', 'orders' => 2])
        ->assertJsonPath('data.new_orders', ['today' => 1, 'open' => 2])
        ->assertJsonPath('data.live', ['visitors' => 1, 'unread_chats' => 1, 'agents_online' => false])
        ->json('data.sales.hourly');
    expect($summary)->toHaveCount(24)
        ->and($summary[1])->toBe(['hour' => 1, 'total' => '10.00'])
        ->and($summary[8])->toBe(['hour' => 8, 'total' => '40.50'])
        ->and(collect($summary)->where('total', '0.00')->count())->toBe(22);
});

it('shows the summary only to staff who can see orders', function (): void {
    $staff = StorefrontDatabase::salesAgent($this->store);
    Sanctum::actingAs($staff);
    $this->getJson("{$this->base}/dashboard/summary")->assertForbidden();

    WorkspaceRolePermission::query()->update(['permission_name' => 'commerce.orders.view']);
    $this->getJson("{$this->base}/dashboard/summary")->assertOk()->assertJsonPath('data.live', null);
    $this->getJson("/api/v1/mobile/workspaces/{$this->other->id}/dashboard/summary")->assertNotFound();
});

it('gives the order screen its status history, first item picture and packing photos', function (): void {
    Storage::fake('public');
    $media = Media::query()->create(['name' => 'shirt', 'file_name' => 'shirt.jpg', 'original_name' => 'shirt.jpg', 'mime_type' => 'image/jpeg', 'extension' => 'jpg', 'type' => 'image', 'size' => 10, 'disk' => 'public', 'path' => 'media/shirt.jpg', 'uploaded_by' => $this->owner->id]);
    $product = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Shirt', 'slug' => 'shirt', 'sku' => 'shirt', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'retail', 'single_piece_price' => 20, 'primary_media_id' => $media->id]);
    $variant = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $product->id, 'sku' => 'shirt-m', 'meta_retailer_id' => 'shirt-m', 'size' => 'M', 'price' => 20, 'stock_quantity' => 5, 'status' => 'active']);
    $order = homeOrder($this->store, 'processing', '20.00', '2026-12-26 02:00:00');
    OrderItem::query()->create(['workspace_id' => $this->store->id, 'order_id' => $order->id, 'variant_id' => $variant->id, 'retailer_id' => 'shirt-m', 'sku' => 'shirt-m', 'product_name' => 'Shirt', 'quantity' => 1, 'unit_price' => 20, 'line_total' => 20]);
    $order->events()->create(['key' => 'paid', 'label' => 'Payment verified', 'occurred_at' => '2026-12-26 02:00:00']);
    $order->events()->create(['key' => 'processing', 'label' => 'Picking', 'occurred_at' => '2026-12-26 03:00:00']);
    Sanctum::actingAs($this->owner);

    $this->getJson("{$this->base}/orders/{$order->id}")->assertOk()
        ->assertJsonPath('data.status_history.0.key', 'paid')
        ->assertJsonPath('data.status_history.0.at', '2026-12-26T02:00:00+00:00')
        ->assertJsonPath('data.status_history.1.label', 'Picking')
        ->assertJsonPath('data.first_item_image', $media->url)
        ->assertJsonPath('data.packing_photos', []);

    $this->post("{$this->base}/orders/{$order->id}/packing-photo", ['photo' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertUnprocessable();
    $photos = $this->post("{$this->base}/orders/{$order->id}/packing-photo", ['photo' => UploadedFile::fake()->image('box.jpg'), 'note' => 'Two boxes'], ['Accept' => 'application/json'])->assertCreated()
        ->assertJsonPath('data.status_history.2.key', 'packing_photo')
        ->assertJsonPath('data.packing_photos.0.note', 'Two boxes')
        ->json('data.packing_photos');
    $path = $order->events()->where('key', 'packing_photo')->value('attachment');
    Storage::disk('public')->assertExists($path);
    expect($photos[0]['url'])->toBe(Storage::disk('public')->url($path))
        ->and($path)->toStartWith("commerce/orders/{$order->id}/packing/");
    Queue::assertNotPushed(NotifyOrderEvent::class);

    $theirs = homeOrder($this->other, 'processing', '20.00', null);
    $this->post("{$this->base}/orders/{$theirs->id}/packing-photo", ['photo' => UploadedFile::fake()->image('box.jpg')], ['Accept' => 'application/json'])->assertNotFound();
});

it('gives each order in the list its first item picture, pieces and city', function (): void {
    Storage::fake('public');
    $media = Media::query()->create(['name' => 'hoodie', 'file_name' => 'hoodie.jpg', 'original_name' => 'hoodie.jpg', 'mime_type' => 'image/jpeg', 'extension' => 'jpg', 'type' => 'image', 'size' => 10, 'disk' => 'public', 'path' => 'media/hoodie.jpg', 'uploaded_by' => $this->owner->id]);
    $product = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Hoodie', 'slug' => 'hoodie', 'sku' => 'hoodie', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'retail', 'single_piece_price' => 20, 'primary_media_id' => $media->id]);
    $variant = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $product->id, 'sku' => 'hoodie-m', 'meta_retailer_id' => 'hoodie-m', 'size' => 'M', 'price' => 20, 'stock_quantity' => 50, 'status' => 'active']);
    $order = homeOrder($this->store, 'processing', '600.00', '2026-12-26 02:00:00');
    $order->forceFill(['shipping_address' => ['city' => 'Chattogram', 'line1' => 'Road 1']])->save();
    foreach ([18, 12] as $quantity) {
        OrderItem::query()->create(['workspace_id' => $this->store->id, 'order_id' => $order->id, 'variant_id' => $variant->id, 'retailer_id' => 'hoodie-m', 'sku' => 'hoodie-m', 'product_name' => 'Hoodie', 'quantity' => $quantity, 'unit_price' => 20, 'line_total' => 20 * $quantity]);
    }
    homeOrder($this->store, 'requested', '10.00', null);
    Sanctum::actingAs($this->owner);

    $rows = collect($this->getJson("{$this->base}/orders")->assertOk()->json('data'))->keyBy('id');

    expect($rows[$order->id])->toMatchArray(['first_item_image' => $media->url, 'first_item_name' => 'Hoodie', 'item_count' => 2, 'pieces' => 30, 'city' => 'Chattogram'])
        ->and($rows[$order->id])->not->toHaveKey('items')
        ->and($rows->firstWhere('id', '!=', $order->id))->toMatchArray(['first_item_image' => null, 'item_count' => 0, 'pieces' => 0, 'city' => null]);
});
