<?php

use App\Models\User;
use App\Modules\Commerce\Jobs\NotifyOrderEvent;
use App\Modules\Commerce\Jobs\SendOrderReviewRequest;
use App\Modules\Commerce\Models\CommerceMessageAttempt;
use App\Modules\Commerce\Models\InventoryMovement;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderInventoryService;
use App\Modules\Commerce\Services\OrderOwnerWhatsAppNotificationService;
use App\Modules\Commerce\Services\OrderPackingService;
use App\Modules\Commerce\Services\OrderReceiptReplyService;
use App\Modules\Commerce\Services\OrderWhatsAppNotificationService;
use App\Modules\Commerce\Services\OrderWorkflowService;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Services\UnifiedOrderService;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Inbox\Models\Conversation;
use App\Modules\Inbox\Models\Message;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MarketingChannels\Services\ChannelManager;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use App\Modules\MessageTemplates\Models\MessageTemplateSubmission;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingZone;
use App\Modules\SystemNotifications\Models\SystemNotification;
use App\Modules\SystemNotifications\Services\SystemNotificationService;
use App\Modules\WhatsAppCloud\Services\WhatsAppCloudDriver;
use App\Modules\WhatsAppCloud\Services\WhatsAppMessagePayloadBuilder;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use App\Modules\Workspaces\Services\TeamManagementService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

function unifiedContext(): array
{
    $user = User::factory()->create();
    $workspace = app(WorkspaceResolver::class)->current($user);
    $settings = StoreOrderSetting::forWorkspace($workspace->id);
    $settings->update(['payment_instructions' => 'Bank transfer']);
    config(['commerce.store_workspace_id' => config('commerce.store_workspace_id') ?? $workspace->id]);
    $product = Product::query()->create(['workspace_id' => $workspace->id, 'name' => 'Cotton shirt', 'slug' => 'shirt-'.$workspace->id, 'sku' => 'shirt-'.$workspace->id, 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => '10.00', 'wholesale_price' => '6.00', 'ws_enabled' => true, 'ws_main_moq' => 12, 'ws_color_moq' => 6, 'ws_min_sizes' => 3, 'ws_ratio_multiplier' => 1]);
    $color = $product->colors()->create(['workspace_id' => $workspace->id, 'name' => 'Red', 'hex_code' => '#ff0000']);
    $product->update(['ws_size_ratios' => [$color->id => ['S' => 2, 'M' => 3, 'L' => 1]]]);
    $variants = collect(['S', 'M', 'L'])->map(fn ($size) => $product->variants()->create(['workspace_id' => $workspace->id, 'color_id' => $color->id, 'sku' => $workspace->id.'-'.$size, 'meta_retailer_id' => $workspace->id.'-'.$size, 'size' => $size, 'price' => 10, 'stock_quantity' => 100, 'status' => 'active']));
    $data = ['submission_reference' => (string) Str::uuid(), 'source' => 'manual', 'customer' => ['name' => 'Buyer', 'phone' => '+15555550100', 'email' => 'buyer@example.test'], 'shipping_address' => ['name' => 'Buyer', 'phone' => '+15555550100', 'line1' => '1 Main Street', 'city' => 'Boston', 'country' => 'US'], 'groups' => [['product_id' => $product->id, 'mode' => 'wholesale', 'color_id' => $color->id, 'box_count' => 3]]];

    return compact('user', 'workspace', 'settings', 'product', 'color', 'variants', 'data');
}

/** Adds one retail piece: wholesale prices include shipping, so only retail lines need a shipping quote. */
function withRetailLine(array $c): array
{
    $c['data']['groups'][] = ['product_id' => $c['product']->id, 'mode' => 'retail', 'variant_id' => $c['variants'][0]->id, 'quantity' => 1];

    return $c;
}

beforeEach(function () {
    Queue::fake([NotifyOrderEvent::class, RevalidateStorefront::class, SendOrderReviewRequest::class]);
});

it('snapshots three ratio boxes and reserves their exact variant pieces', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    expect($order->boxes)->toHaveCount(3)->and($order->items->sum('quantity'))->toBe(18)
        ->and($order->subtotal)->toBe('108.0000')->and($order->shipping_quote_required)->toBeFalse()
        ->and($order->shipping_amount)->toBe('0.0000')->and($order->total)->toBe('108.0000')->and($order->reservations()->sum('quantity'))->toBe('18');
    foreach ($order->boxes as $box) {
        expect($box->contents->sum('quantity'))->toBe(6);
    }
    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(100);
    $c['product']->update(['ws_size_ratios' => [$c['color']->id => ['S' => 100]]]);
    expect($order->groups->first()->ratio)->toEqual(['S' => 2, 'M' => 3, 'L' => 1]);
});

it('creates retail and mixed orders with server prices', function () {
    $c = unifiedContext();
    $c['data']['groups'][] = ['product_id' => $c['product']->id, 'mode' => 'retail', 'variant_id' => $c['variants'][0]->id, 'quantity' => 2, 'price' => '0.01'];
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    expect($order->items->sum('quantity'))->toBe(20)->and($order->subtotal)->toBe('128.0000');
});

it('rejects retail groups and keeps wholesale boxes when the owner switches retail off', function () {
    $c = unifiedContext();
    StorefrontSetting::query()->updateOrCreate(['workspace_id' => $c['workspace']->id], ['config' => ['retail_enabled' => false]]);
    StoreFeatures::flush();

    expect(fn () => app(UnifiedOrderService::class)->create($c['workspace'], withRetailLine($c)['data']))->toThrow(ValidationException::class);
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    expect($order->boxes)->toHaveCount(3);
});

it('rejects duplicate payload changes but returns an identical submission', function () {
    $c = unifiedContext();
    $service = app(UnifiedOrderService::class);
    $order = $service->create($c['workspace'], $c['data']);
    expect($service->create($c['workspace'], $c['data'])->id)->toBe($order->id)->and(Order::count())->toBe(1);
    $c['data']['groups'][0]['box_count'] = 4;
    try {
        $service->create($c['workspace'], $c['data']);
        $this->fail('Expected conflict');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(409);
    }
});

it('enforces minimum quantities and owner ratios', function () {
    $c = unifiedContext();
    $c['data']['groups'][0]['box_count'] = 1;
    expect(fn () => app(UnifiedOrderService::class)->create($c['workspace'], $c['data']))->toThrow(ValidationException::class);
    $c['data']['groups'][0]['box_count'] = 3;
    $c['data']['groups'][0]['ratio'] = ['S' => 1];
    expect(fn () => app(UnifiedOrderService::class)->create($c['workspace'], $c['data']))->toThrow(ValidationException::class);
    expect(Order::count())->toBe(0);
});

it('does not oversell stock already reserved by another order', function () {
    $c = unifiedContext();
    $c['variants'][0]->update(['stock_quantity' => 6]);
    app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $c['data']['submission_reference'] = (string) Str::uuid();
    expect(fn () => app(UnifiedOrderService::class)->create($c['workspace'], $c['data']))->toThrow(ValidationException::class);
    expect(Order::count())->toBe(1);
});

it('keeps drafts unreserved and submits them through the workflow', function () {
    $c = withRetailLine(unifiedContext());
    $c['data']['draft'] = true;
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    expect($order->status)->toBe('draft')->and($order->reservations()->count())->toBe(0);
    app(OrderWorkflowService::class)->transition($order, 'requested');
    expect($order->fresh()->status)->toBe('requested')->and($order->reservations()->sum('quantity'))->toBe('19');
});

it('deducts once after payment, packs every box and creates one shipment', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $workflow = app(OrderWorkflowService::class);
    $workflow->quote($order, ['shipping_address' => $c['data']['shipping_address'], 'shipping_amount' => 5, 'payment_url' => 'https://payment.example.test']);
    $paid = $workflow->transition($order->fresh(), 'paid');
    $workflow->transition($paid, 'paid');
    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(94);
    foreach ($order->boxes as $box) {
        app(OrderPackingService::class)->markPacked($order, $box->id);
    }
    expect($order->fresh()->status)->toBe('packed');
    $shipped = $workflow->transition($order->fresh(), 'shipped', ['tracking_number' => 'CARRIER-1', 'carrier' => 'Carrier']);
    $workflow->transition($shipped, 'shipped', ['tracking_number' => 'CARRIER-2']);
    $workflow->transition($shipped, 'completed');
    expect($order->shipment()->count())->toBe(1)->and($order->fresh()->delivered_at)->not->toBeNull();
});

it('lets the owner mark a bank-declined payment and recover or cancel the order', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $workflow = app(OrderWorkflowService::class);
    $workflow->quote($order, ['shipping_address' => $c['data']['shipping_address'], 'shipping_amount' => 5, 'payment_url' => 'https://payment.example.test']);
    $paid = $workflow->transition($order->fresh(), 'paid');
    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(94);

    $declined = $workflow->transition($paid, 'payment_declined');
    expect($declined->status)->toBe('payment_declined')
        ->and($declined->payment_state)->toBe('declined')
        ->and($declined->paid_at)->toBeNull()
        ->and($order->events()->where('key', 'payment_declined')->exists())->toBeTrue()
        ->and(fn () => $workflow->transition($declined, 'shipped', ['tracking_number' => 'X']))->toThrow(ValidationException::class);

    $reopened = $workflow->transition($declined, 'awaiting_payment');
    expect($reopened->payment_state)->toBe('unpaid');
    $repaid = $workflow->transition($reopened, 'paid');
    expect($repaid->payment_state)->toBe('paid')->and($c['variants'][0]->fresh()->stock_quantity)->toBe(94);

    $workflow->transition($workflow->transition($repaid, 'payment_declined'), 'cancelled');
    expect($order->fresh()->status)->toBe('cancelled')->and($c['variants'][0]->fresh()->stock_quantity)->toBe(100);
});

it('marks a declined payment from the owner order page', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    app(OrderWorkflowService::class)->quote($order, ['shipping_address' => $c['data']['shipping_address'], 'shipping_amount' => 5, 'payment_url' => 'https://payment.example.test']);

    $this->actingAs($c['user'])->put(route('user.commerce.orders.transition', $order), ['status' => 'payment_declined'])->assertRedirect();
    expect($order->fresh()->status)->toBe('payment_declined');
    $this->actingAs($c['user'])->get(route('user.commerce.orders.show', $order))->assertOk()->assertSee('The bank declined this payment.');
});

it('releases cancellation and expiry reservations safely', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $this->travel(25)->hours();
    app(OrderInventoryService::class)->expire();
    app(OrderInventoryService::class)->expire();
    expect($order->fresh()->status)->toBe('cancelled')
        ->and($order->reservations()->where('state', 'released')->count())->toBe(3)
        ->and($order->events()->where('key', 'hold_expired')->exists())->toBeTrue();
    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(100);
});

it('ignores customer-selected workspaces on the store API', function () {
    $c = unifiedContext();
    unset($c['data']['source']);
    $c['data']['workspace_id'] = 9999;
    $zone = ShippingZone::create(['workspace_id' => $c['workspace']->id, 'name' => 'US', 'code' => 'US', 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $c['workspace']->id, 'country_code' => 'US']);
    $method = ShippingMethod::create(['workspace_id' => $c['workspace']->id, 'name' => 'Air', 'code' => 'AIR', 'type' => 'air', 'is_active' => true]);
    $zone->rates()->create(['workspace_id' => $c['workspace']->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'price' => 5, 'price_per_kg' => 0, 'currency' => 'USD', 'is_active' => true]);
    $response = $this->postJson('/api/commerce/store/orders', $c['data'])->assertCreated();
    expect(Order::find($response->json('data.id'))->workspace_id)->toBe($c['workspace']->id);
    $this->getJson('/api/commerce/track/'.$response->json('data.tracking_code'))->assertOk()->assertDontSee('1 Main Street');
});

it('renders manual order management with appropriate permissions', function () {
    $c = unifiedContext();
    $outsider = User::factory()->create();
    $c['workspace']->members()->attach($outsider, ['status' => 'active']);
    $this->withSession(['active_workspace_id' => $c['workspace']->id]);
    $this->actingAs($outsider)->get(route('user.commerce.orders.create'))->assertForbidden();
    $role = Role::findOrCreate('Order manager', 'web');
    $role->givePermissionTo(Permission::findOrCreate('commerce.manage', 'web'));
    $c['user']->assignRole($role);
    $this->actingAs($c['user'])->get(route('user.commerce.orders.create'))->assertOk()->assertSee('Create Order')
        ->assertSee('Recipient same as customer')
        ->assertSee('Restored your unfinished order from')
        ->assertSee('Clear form')
        ->assertSee('restoreDraft(draft)', false)
        ->assertDontSee('resumeDraft()', false)
        ->assertSee('order-draft:'.$c['workspace']->id.':new', false)
        ->assertViewHas('products', fn ($products): bool => $products->every(fn (array $product): bool => $product['variants']->every(fn (array $variant): bool => array_key_exists('price', $variant) && array_key_exists('sku', $variant))));
});

it('picks colours from swatch chips that show only the colour name', function () {
    $c = unifiedContext();
    $role = Role::findOrCreate('Order picker', 'web');
    $role->givePermissionTo(Permission::findOrCreate('commerce.manage', 'web'));
    $c['user']->assignRole($role);
    $this->withSession(['active_workspace_id' => $c['workspace']->id]);

    $this->actingAs($c['user'])->get(route('user.commerce.orders.create'))
        ->assertOk()
        ->assertSee('order-chip-swatch', false)
        ->assertSee('Choose a colour first')
        ->assertDontSee('in stock')
        ->assertDontSee('Select colour / size')
        ->assertViewHas('products', fn ($products): bool => $products->every(fn (array $product): bool => $product['colors']->every(fn (array $color): bool => array_key_exists('hex_code', $color) && array_key_exists('swatch_image_url', $color))
            && $product['variants']->every(fn (array $variant): bool => array_key_exists('color_id', $variant) && array_key_exists('size', $variant))));
});

function workspaceMemberWith(array $context, array $permissions): User
{
    $role = WorkspaceRole::query()->create(['workspace_id' => $context['workspace']->id, 'name' => 'Role '.Str::random(6), 'is_system' => false]);
    foreach (['workspace.view', ...$permissions] as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => $context['workspace']->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $member = User::factory()->create();
    $context['workspace']->members()->attach($member, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);

    return $member;
}

it('gates order summary customer and payment cards by their own permissions', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $this->withSession(['active_workspace_id' => $c['workspace']->id]);
    $show = route('user.commerce.orders.show', $order);

    $this->actingAs($c['user'])->get($show)
        ->assertOk()->assertSee('Order summary')->assertSee('Edit Customer Contact')->assertSee('No payment proof submitted yet.');

    $this->actingAs(workspaceMemberWith($c, ['commerce.orders.view']))->get($show)
        ->assertOk()->assertDontSee('Order summary')->assertDontSee('Edit Customer Contact')->assertDontSee('No payment proof submitted yet.')->assertDontSee('Buyer');

    $this->actingAs(workspaceMemberWith($c, ['commerce.orders.view', 'commerce.orders.summary.view']))->get($show)
        ->assertOk()->assertSee('Order summary')->assertDontSee('Edit Customer Contact')->assertDontSee('No payment proof submitted yet.');

    $this->actingAs(workspaceMemberWith($c, ['commerce.orders.view', 'commerce.orders.customer.view', 'commerce.orders.customer.edit']))->get($show)
        ->assertOk()->assertDontSee('Order summary')->assertSee('Edit Customer Contact')->assertSee('Buyer');

    $this->actingAs(workspaceMemberWith($c, ['commerce.orders.view', 'commerce.orders.payments.view']))->get($show)
        ->assertOk()->assertDontSee('Order summary')->assertSee('No payment proof submitted yet.');
});

it('limits commerce areas to the permissions granted to a role', function () {
    $c = unifiedContext();
    $this->withSession(['active_workspace_id' => $c['workspace']->id]);
    $ordersOnly = workspaceMemberWith($c, ['commerce.orders.view']);

    $this->actingAs($ordersOnly)->get(route('user.commerce.orders.index'))->assertOk();
    $this->actingAs($ordersOnly)->get(route('user.commerce.products.index'))->assertForbidden();
    $this->actingAs($ordersOnly)->get(route('user.commerce.storefront.index'))->assertForbidden();
    $this->actingAs($ordersOnly)->get(route('user.commerce.referrals.index'))->assertForbidden();
    $this->actingAs($ordersOnly)->get(route('user.commerce.orders.create'))->assertForbidden();
    $this->actingAs($ordersOnly)->get(route('user.commerce.orders.settings'))->assertForbidden();

    $storefront = workspaceMemberWith($c, ['commerce.storefront.pages']);
    $this->actingAs($storefront)->get(route('user.commerce.storefront.index'))->assertOk();
    $this->actingAs($storefront)->get(route('user.commerce.orders.index'))->assertForbidden();
});

it('lists the granular commerce permissions and no legacy ones in the role catalog', function () {
    $names = collect(app(TeamManagementService::class)->rolePermissionDetails(
        WorkspaceRole::query()->create(['workspace_id' => unifiedContext()['workspace']->id, 'name' => 'Probe', 'is_system' => false])
    )['groups'])->pluck('permissions')->flatten(1)->pluck('name');

    expect($names)->toContain('commerce.orders.summary.view', 'commerce.orders.payments.view', 'commerce.storefront.domains', 'commerce.referrals.manage')
        ->not->toContain('commerce.view', 'commerce.manage');
});

it('aggregates wholesale tiers across colors without changing each box ratio', function () {
    $c = unifiedContext();
    $second = $c['product']->colors()->create(['workspace_id' => $c['workspace']->id, 'name' => 'Blue', 'hex_code' => '#0000ff']);
    $c['product']->update(['ws_size_ratios' => [$c['color']->id => ['S' => 2, 'M' => 3, 'L' => 1], $second->id => ['S' => 2, 'M' => 3, 'L' => 1]]]);
    foreach (['S', 'M', 'L'] as $size) {
        $c['product']->variants()->create(['workspace_id' => $c['workspace']->id, 'color_id' => $second->id, 'sku' => 'blue-'.$size, 'meta_retailer_id' => 'blue-'.$size, 'size' => $size, 'price' => 10, 'stock_quantity' => 100, 'status' => 'active']);
    }
    $c['product']->tierPrices()->create(['min_quantity' => 24, 'unit_price' => 4, 'workspace_id' => $c['workspace']->id]);
    $c['data']['groups'][] = ['product_id' => $c['product']->id, 'mode' => 'wholesale', 'color_id' => $second->id, 'box_count' => 3];
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    expect($order->subtotal)->toBe('144.0000')->and($order->boxes()->count())->toBe(6)->and($order->items->sum('quantity'))->toBe(36);
});

it('cannot reopen an expired order once another order holds its stock', function () {
    $c = unifiedContext();
    $c['variants'][0]->update(['stock_quantity' => 6]);
    $service = app(UnifiedOrderService::class);
    $order = $service->create($c['workspace'], $c['data']);
    $this->travel(25)->hours();
    app(OrderInventoryService::class)->expire();
    $c['data']['submission_reference'] = (string) Str::uuid();
    $service->create($c['workspace'], $c['data']);
    $workflow = app(OrderWorkflowService::class);
    expect($order->fresh()->status)->toBe('cancelled');
    expect(fn () => $workflow->transition($order->fresh(), 'awaiting_payment'))->toThrow(ValidationException::class);
    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(6)->and($order->fresh()->status)->toBe('cancelled');
});

it('blocks over-allocation and dispatch until every retail piece is packed', function () {
    $c = unifiedContext();
    $c['data']['groups'] = [['product_id' => $c['product']->id, 'mode' => 'retail', 'variant_id' => $c['variants'][0]->id, 'quantity' => 2]];
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $workflow = app(OrderWorkflowService::class);
    $workflow->quote($order, ['shipping_address' => $c['data']['shipping_address'], 'shipping_amount' => 1]);
    $order = $workflow->transition($order->fresh(), 'paid');
    $packing = app(OrderPackingService::class);
    $item = $order->items->first();
    expect(fn () => $packing->addRetailBox($order, [$item->id => 3]))->toThrow(ValidationException::class);
    $box = $packing->addRetailBox($order, [$item->id => 1]);
    $packing->markPacked($order, $box->id);
    expect($packing->complete($order->fresh()))->toBeFalse();
    expect(fn () => $workflow->transition($order->fresh(), 'shipped', ['tracking_number' => 'RETAIL-1']))->toThrow(ValidationException::class);
    $box = $packing->addRetailBox($order, [$item->id => 1]);
    $packing->markPacked($order, $box->id);
    expect($packing->complete($order->fresh()))->toBeTrue()->and($order->fresh()->status)->toBe('packed');
    expect($order->events()->where('key', 'packed')->value('label'))->toBe('Great news! Your order is packed and leaving our warehouse 📦');
});

it('keeps historical currency precision when store currency changes', function () {
    $c = unifiedContext();
    $c['settings']->update(['currency' => 'KWD']);
    $c['product']->update(['single_piece_price' => '1.234']);
    $c['data']['groups'] = [['product_id' => $c['product']->id, 'mode' => 'retail', 'variant_id' => $c['variants'][0]->id, 'quantity' => 2]];
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $c['settings']->update(['currency' => 'JPY']);
    app(OrderWorkflowService::class)->quote($order, ['shipping_address' => $c['data']['shipping_address'], 'shipping_amount' => '0.111']);
    expect($order->fresh()->currency)->toBe('KWD')->and($order->fresh()->total)->toBe('2.5790');
});

it('rejects cross-store products and cross-workspace staff access', function () {
    $c = unifiedContext();
    $other = unifiedContext();
    $c['data']['groups'][0]['product_id'] = $other['product']->id;
    expect(fn () => app(UnifiedOrderService::class)->create($c['workspace'], $c['data']))->toThrow(ModelNotFoundException::class);
    $order = app(UnifiedOrderService::class)->create($other['workspace'], $other['data']);
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id])->get(route('user.commerce.orders.packing-slip', $order))->assertNotFound();
});

it('accepts payment evidence for review without deducting stock', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    app(OrderWorkflowService::class)->quote($order, ['shipping_address' => $c['data']['shipping_address'], 'shipping_amount' => 5]);
    Storage::fake('local');
    $c['workspace']->update(['settings' => ['commerce' => ['payment_methods' => [['id' => 'remitly', 'name' => 'Remitly', 'active' => true, 'recipient_details' => 'Store account', 'instructions' => 'Transfer', 'sort_order' => 0, 'fields' => []]]]]]);
    $proof = ['payment_method_id' => 'remitly', 'transaction_id' => 'ABC', 'receipts' => [UploadedFile::fake()->image('one.png'), UploadedFile::fake()->image('two.jpg')]];
    $this->postJson('/api/commerce/store/orders/'.$order->submission_reference.'/evidence', $proof)->assertOk();
    expect($order->fresh()->payment_evidence['receipts'])->toHaveCount(2);
    foreach ($order->fresh()->payment_evidence['receipts'] as $receipt) {
        Storage::disk('local')->assertExists($receipt['path']);
    }
    $this->postJson('/api/commerce/store/orders/'.$order->submission_reference.'/evidence', $proof)->assertUnprocessable();
    expect($order->fresh()->payment_state)->toBe('submitted')->and($c['variants'][0]->fresh()->stock_quantity)->toBe(100);
    app(OrderWorkflowService::class)->transition($order->fresh(), 'paid');
    $this->postJson('/api/commerce/store/orders/'.$order->submission_reference.'/evidence', ['note' => 'Late receipt'])->assertUnprocessable();
    expect($order->fresh()->payment_state)->toBe('paid');
});

it('renders summaries packing slips and currency settings', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $this->actingAs($c['user'])->get(route('user.commerce.orders.show', $order))->assertOk()->assertDontSee('BOX-1')
        ->assertDontSee('Pack 1 of 3')->assertSee('Red')->assertDontSee('Ordered items')->assertSee('S–L', false);
    $this->get(route('user.commerce.orders.packing-slip', $order))->assertOk()->assertSee('Cotton shirt')
        ->assertSee('packing-tile', false)->assertSee('Red')->assertSee('S–L', false)
        ->assertDontSee('style="', false);
    $this->get(route('user.commerce.orders.settings'))->assertOk()->assertSee('Store order settings');
});

it('keeps the selected shipping method and calculates its price in store precision', function () {
    $c = withRetailLine(unifiedContext());
    $c['settings']->update(['currency' => 'KWD']);
    $zone = ShippingZone::create(['workspace_id' => $c['workspace']->id, 'name' => 'US', 'code' => 'US', 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $c['workspace']->id, 'country_code' => 'US']);
    $method = ShippingMethod::create(['workspace_id' => $c['workspace']->id, 'name' => 'Air', 'code' => 'AIR', 'type' => 'air', 'is_active' => true]);
    $zone->rates()->create(['workspace_id' => $c['workspace']->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'price' => '1.234', 'price_per_kg' => 0, 'currency' => 'KWD', 'is_active' => true]);
    $c['data']['shipping_method_id'] = $method->id;
    $service = app(UnifiedOrderService::class);
    $order = $service->create($c['workspace'], $c['data']);
    expect($order->shipping_method_id)->toBe($method->id)->and($order->delivery_method)->toBe('Air')->and($order->shipping_amount)->toBe('1.2340')->and($order->total)->toBe('119.2340');
    $c['data']['shipping_method_id'] = $method->id + 100;
    expect(fn () => $service->preview($c['workspace'], $c['data']))->toThrow(ValidationException::class);
});

it('resolves an ambiguous native wholesale request without guessing its initial contents', function () {
    $c = unifiedContext();
    $order = Order::create(['workspace_id' => $c['workspace']->id, 'number' => 'ORD-NATIVE', 'source' => 'native_whatsapp', 'status' => 'needs_details', 'currency' => 'USD', 'subtotal' => 0, 'tracking_code' => 'TRK-NATIVE', 'issues' => ['Confirm catalog selections and delivery details.']]);
    $resolved = app(UnifiedOrderService::class)->completeRequest($order, $c['workspace'], $c['data']);
    expect($resolved->id)->toBe($order->id)->and($resolved->boxes()->count())->toBe(3)->and($resolved->reservations()->sum('quantity'))->toBe('18')->and($resolved->issues)->toBe([]);
    expect(fn () => app(UnifiedOrderService::class)->completeRequest($resolved, $c['workspace'], $c['data']))->toThrow(HttpException::class);
});

it('respects WhatsApp eligibility and sends each order event once', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $event = $order->events()->first();
    $channel = ChannelAccount::create(['workspace_id' => $c['workspace']->id, 'provider' => 'whatsapp', 'name' => 'Sales', 'status' => 'connected', 'provider_account_id' => 'waba-test', 'provider_phone_id' => 'phone-test']);
    $conversation = Conversation::create(['workspace_id' => $c['workspace']->id, 'channel_account_id' => $channel->id, 'provider' => 'whatsapp', 'contact_id' => $order->contact_id, 'session_expires_at' => now()->subHour()]);
    $this->mock(ChannelManager::class)->shouldReceive('sendMessage')->once()->andReturn(['ok' => true, 'provider_message_id' => 'outbound-event-1']);
    $service = app(OrderWhatsAppNotificationService::class);
    $service->send($order, $event);
    expect(CommerceMessageAttempt::count())->toBe(0);
    $c['settings']->update(['whatsapp_notifications' => true, 'whatsapp_channel_id' => $channel->id]);
    $service->send($order, $event);
    $service->send($order, $event);
    expect(CommerceMessageAttempt::count())->toBe(1)->and(CommerceMessageAttempt::first()->status)->toBe('completed');
    $order->contact->update(['opt_out_at' => now()]);
    $next = $order->events()->create(['key' => 'test-opt-out', 'label' => 'Update', 'occurred_at' => now()]);
    $service->send($order->fresh('contact'), $next);
    expect(CommerceMessageAttempt::count())->toBe(1);
});

it('stores a local customer phone in E.164 so the order joins the existing WhatsApp contact', function () {
    $c = unifiedContext();
    $existing = Contact::create(['workspace_id' => $c['workspace']->id, 'phone' => '+15555550100', 'name' => 'Buyer']);
    $c['data']['customer']['phone'] = '(555) 555-0100';

    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);

    expect($order->contact_id)->toBe($existing->id)->and($order->customer_snapshot['phone'])->toBe('+15555550100')
        ->and(Contact::where('workspace_id', $c['workspace']->id)->count())->toBe(1);
});

function orderFallbackSetup(array $c): array
{
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $channel = ChannelAccount::create(['workspace_id' => $c['workspace']->id, 'provider' => 'whatsapp', 'name' => 'Sales', 'status' => 'connected', 'provider_account_id' => 'waba-test', 'provider_phone_id' => 'phone-test']);
    $template = MessageTemplate::query()->create(['workspace_id' => $c['workspace']->id, 'provider' => 'whatsapp', 'name' => 'order_update', 'language' => 'en_US', 'category' => 'utility', 'status' => 'approved', 'components' => [['type' => 'BODY', 'text' => 'Update: {{1}}. Reply for help.']]]);
    MessageTemplateSubmission::query()->create(['workspace_id' => $c['workspace']->id, 'message_template_id' => $template->id, 'channel_account_id' => $channel->id, 'provider' => 'whatsapp', 'provider_account_id' => 'waba-test', 'whatsapp_template_id' => 'meta-order-update', 'status' => 'approved', 'submission_payload' => [], 'meta_response' => [], 'synced_at' => now()]);
    $c['settings']->update(['whatsapp_notifications' => true, 'whatsapp_channel_id' => $channel->id, 'whatsapp_template_id' => $template->id]);

    return [$order, $channel];
}

function failedStatusWebhook(string $messageId, int $code): array
{
    return ['entry' => [['changes' => [['value' => ['statuses' => [['id' => $messageId, 'status' => 'failed', 'errors' => [['code' => $code, 'title' => 'Re-engagement message']]]]]]]]]];
}

it('sends a free text first to a first-time buyer and resends it as the template when WhatsApp reports the window is closed', function () {
    $c = unifiedContext();
    [$order, $channel] = orderFallbackSetup($c);
    expect($order->contact->opt_in_status->value)->toBe('unknown');
    $sent = [];
    $this->mock(ChannelManager::class)->shouldReceive('sendMessage')->twice()
        ->andReturnUsing(function ($account, $recipient, $payload) use (&$sent): array {
            $sent[] = $recipient['to'].' '.$payload['type'];

            return ['ok' => true, 'provider_message_id' => 'wamid.'.count($sent)];
        });

    expect(app(OrderWhatsAppNotificationService::class)->send($order, $order->events()->first()))->toBeTrue();
    expect($sent)->toBe(['+15555550100 text'])
        ->and(Conversation::where('contact_id', $order->contact_id)->where('channel_account_id', $channel->id)->count())->toBe(1);

    app(WhatsAppCloudDriver::class)->processWebhook($channel, failedStatusWebhook('wamid.1', 131047));
    app(WhatsAppCloudDriver::class)->processWebhook($channel, failedStatusWebhook('wamid.1', 131047));

    $template = Message::where('type', 'template')->sole();
    expect($sent)->toBe(['+15555550100 text', '+15555550100 template'])
        ->and($template->payload['order_event_id'])->toBe($order->events()->first()->id)
        ->and($template->payload['request']['template_name'])->toBe('order_update')
        ->and($template->payload['request']['components'][0]['parameters'][0]['text'])->toContain($order->number)
        ->and(Message::where('provider_message_id', 'wamid.1')->sole()->payload['fallback_message_id'])->toBe($template->id);
});

it('resends as the template right away when WhatsApp rejects the free text for the closed window', function () {
    $c = unifiedContext();
    [$order] = orderFallbackSetup($c);
    $types = [];
    $this->mock(ChannelManager::class)->shouldReceive('sendMessage')->twice()
        ->andReturnUsing(function ($account, $recipient, $payload) use (&$types): array {
            $types[] = $payload['type'];

            return $payload['type'] === 'text'
                ? ['ok' => false, 'error_code' => '131047', 'error' => 'The 24-hour reply window has closed']
                : ['ok' => true, 'provider_message_id' => 'wamid.template'];
        });

    (new NotifyOrderEvent($order->events()->first()->id))->handle(app(SystemNotificationService::class));

    expect($types)->toBe(['text', 'template'])
        ->and($order->events()->first()->whatsapp_notified_at)->not->toBeNull();
});

it('sends a friendly shipped message with the carrier tracking number, link and a received button', function () {
    $c = unifiedContext();
    [$order] = orderFallbackSetup($c);
    $sent = [];
    $this->mock(ChannelManager::class)->shouldReceive('sendMessage')->twice()
        ->andReturnUsing(function ($account, $recipient, $payload) use (&$sent): array {
            $sent[] = $payload;

            return ['ok' => true, 'provider_message_id' => 'wamid.'.count($sent)];
        });
    $service = app(OrderWhatsAppNotificationService::class);

    $service->send($order, $order->events()->first());
    expect($sent[0]['type'])->toBe('text')->and($sent[0]['body'])->not->toContain('TRK-')->not->toContain('Tracking');

    $order->update(['tracking_number' => '1Z999AA10123456784', 'tracking_url' => 'https://www.ups.com/track?tracknum=1Z999AA10123456784']);
    $order->shipment()->create(['carrier' => 'UPS', 'tracking_number' => '1Z999AA10123456784', 'tracking_url' => 'https://www.ups.com/track?tracknum=1Z999AA10123456784', 'shipped_at' => now()]);
    $shipped = $order->events()->create(['key' => 'shipped', 'label' => 'Shipped / in transit', 'occurred_at' => now()]);
    $service->send($order->fresh(), $shipped);

    expect($sent[1]['type'])->toBe('interactive_buttons')
        ->and($sent[1]['buttons'][0]['id'])->toBe('order_received:'.$order->id)
        ->and($sent[1]['body'])->toContain('✈️')->toContain('Carrier: UPS')->toContain('Tracking no: 1Z999AA10123456784')
        ->toContain('https://www.ups.com/track?tracknum=1Z999AA10123456784')->not->toContain('TRK-')
        ->and(app(WhatsAppMessagePayloadBuilder::class)->build('+15555550100', $sent[1])['interactive']['action']['buttons'][0]['reply']['title'])->toBe('✅ I received it');
});

it('completes the shipped order and sends the rating request when the customer replies received', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $order->forceFill(['status' => 'shipped'])->save();
    $conversation = Conversation::create(['workspace_id' => $c['workspace']->id, 'provider' => 'whatsapp', 'contact_id' => $order->contact_id]);
    $service = app(OrderReceiptReplyService::class);
    $reply = fn (string $body, array $payload = []) => Message::create(['workspace_id' => $c['workspace']->id, 'conversation_id' => $conversation->id, 'contact_id' => $order->contact_id, 'provider' => 'whatsapp', 'direction' => 'inbound', 'type' => 'text', 'body' => $body, 'payload' => $payload, 'status' => 'received']);

    expect($service->handle($conversation, $reply('Where is my order?')))->toBeFalse()
        ->and($order->fresh()->status)->toBe('shipped');

    expect($service->handle($conversation, $reply('Received ✅')))->toBeTrue()
        ->and($order->fresh()->status)->toBe('completed');
    Queue::assertPushed(SendOrderReviewRequest::class, fn ($job) => $job->orderId === $order->id);

    expect($service->handle($conversation, $reply('received')))->toBeFalse();
});

it('asks the customer to confirm the delivery when staff complete the order, then sends the rating request', function () {
    $c = unifiedContext();
    [$order, $channel] = orderFallbackSetup($c);
    $order->forceFill(['status' => 'completed', 'delivered_at' => now()])->save();
    $completed = $order->events()->create(['key' => 'completed', 'label' => 'Delivered', 'occurred_at' => now()]);
    $sent = [];
    $this->mock(ChannelManager::class)->shouldReceive('sendMessage')->once()
        ->andReturnUsing(function ($account, $recipient, $payload) use (&$sent): array {
            $sent[] = $payload;

            return ['ok' => true, 'provider_message_id' => 'wamid.check'];
        });

    app(OrderWhatsAppNotificationService::class)->send($order, $completed);

    expect($sent[0]['type'])->toBe('interactive_buttons')
        ->and($sent[0]['buttons'][0]['id'])->toBe('order_received:'.$order->id)
        ->and($sent[0]['body'])->toContain($order->number.' arrived?')->toContain('RECEIVED '.$order->number)->not->toContain('Delivered');

    $conversation = Conversation::query()->where('contact_id', $order->contact_id)->where('channel_account_id', $channel->id)->firstOrFail();
    $reply = fn (string $body) => app(OrderReceiptReplyService::class)->handle($conversation, Message::create(['workspace_id' => $c['workspace']->id, 'conversation_id' => $conversation->id, 'contact_id' => $order->contact_id, 'provider' => 'whatsapp', 'direction' => 'inbound', 'type' => 'text', 'body' => $body, 'status' => 'received']));

    expect($reply("I haven't received any of my shipments yet"))->toBeFalse()
        ->and($reply('Delivered?'))->toBeFalse()
        ->and($order->deliveryConfirmed())->toBeFalse();
    Queue::assertNotPushed(SendOrderReviewRequest::class);

    expect($reply('Received'))->toBeTrue()
        ->and($order->deliveryConfirmed())->toBeTrue()
        ->and($reply('Received'))->toBeFalse();
    Queue::assertPushed(SendOrderReviewRequest::class, 1);
});

it('ignores a received reply for a completed order the customer was never asked about', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $order->forceFill(['status' => 'completed', 'delivered_at' => now()])->save();
    $conversation = Conversation::create(['workspace_id' => $c['workspace']->id, 'provider' => 'whatsapp', 'contact_id' => $order->contact_id]);
    $message = Message::create(['workspace_id' => $c['workspace']->id, 'conversation_id' => $conversation->id, 'contact_id' => $order->contact_id, 'provider' => 'whatsapp', 'direction' => 'inbound', 'type' => 'text', 'body' => 'got it', 'status' => 'received']);

    expect(app(OrderReceiptReplyService::class)->handle($conversation, $message))->toBeFalse()
        ->and($order->deliveryConfirmed())->toBeFalse();
});

it('needs the order number when several orders of the customer are on the way', function () {
    $c = unifiedContext();
    $first = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $first->forceFill(['status' => 'shipped', 'number' => 'ORD-0266'])->save();
    $second = $first->replicate(['provider_message_id', 'submission_reference', 'tracking_code', 'invoice_number', 'invoice_token'])->forceFill(['number' => 'ORD-0267', 'submission_reference' => (string) Str::uuid(), 'tracking_code' => 'TRK-SECOND']);
    $second->save();
    $conversation = Conversation::create(['workspace_id' => $c['workspace']->id, 'provider' => 'whatsapp', 'contact_id' => $first->contact_id]);
    $reply = fn (string $body) => app(OrderReceiptReplyService::class)->handle($conversation, Message::create(['workspace_id' => $c['workspace']->id, 'conversation_id' => $conversation->id, 'contact_id' => $first->contact_id, 'provider' => 'whatsapp', 'direction' => 'inbound', 'type' => 'text', 'body' => $body, 'status' => 'received']));

    expect($reply('Received'))->toBeFalse()
        ->and($reply('Received ORD-0266'))->toBeTrue()
        ->and($first->fresh()->status)->toBe('completed')
        ->and($second->fresh()->status)->toBe('shipped');
});

it('completes only the order named by the received button for this customer', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $order->forceFill(['status' => 'shipped'])->save();
    $stranger = Contact::create(['workspace_id' => $c['workspace']->id, 'phone' => '+15555550199', 'name' => 'Other']);
    $foreign = Conversation::create(['workspace_id' => $c['workspace']->id, 'provider' => 'whatsapp', 'contact_id' => $stranger->id]);
    $own = Conversation::create(['workspace_id' => $c['workspace']->id, 'provider' => 'whatsapp', 'contact_id' => $order->contact_id]);
    $button = ['interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'order_received:'.$order->id, 'title' => '✅ I received it']]];
    $service = app(OrderReceiptReplyService::class);

    expect($service->handle($foreign, Message::create(['workspace_id' => $c['workspace']->id, 'conversation_id' => $foreign->id, 'contact_id' => $stranger->id, 'provider' => 'whatsapp', 'direction' => 'inbound', 'type' => 'interactive', 'body' => '✅ I received it', 'payload' => $button, 'status' => 'received'])))->toBeFalse()
        ->and($order->fresh()->status)->toBe('shipped');
    expect($service->handle($own, Message::create(['workspace_id' => $c['workspace']->id, 'conversation_id' => $own->id, 'contact_id' => $order->contact_id, 'provider' => 'whatsapp', 'direction' => 'inbound', 'type' => 'interactive', 'body' => '✅ I received it', 'payload' => $button, 'status' => 'received'])))->toBeTrue()
        ->and($order->fresh()->status)->toBe('completed');
});

it('does not resend as a template for failures that are not about the 24-hour window', function () {
    $c = unifiedContext();
    [$order, $channel] = orderFallbackSetup($c);
    $this->mock(ChannelManager::class)->shouldReceive('sendMessage')->once()->andReturn(['ok' => true, 'provider_message_id' => 'wamid.only']);

    app(OrderWhatsAppNotificationService::class)->send($order, $order->events()->first());
    app(WhatsAppCloudDriver::class)->processWebhook($channel, failedStatusWebhook('wamid.only', 131026));

    expect(Message::where('type', 'template')->count())->toBe(0);
});

it('keeps the WhatsApp update open for a retry when the store has no channel or template yet', function () {
    $c = unifiedContext();
    $c['data']['customer']['email'] = null;
    $c['settings']->update(['whatsapp_notifications' => true]);
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $event = $order->events()->first();
    $this->mock(ChannelManager::class)->shouldNotReceive('sendMessage');

    (new NotifyOrderEvent($event->id))->handle(app(SystemNotificationService::class));
    expect($event->fresh()->whatsapp_notified_at)->toBeNull()->and(Conversation::count())->toBe(0);

    $channel = ChannelAccount::create(['workspace_id' => $c['workspace']->id, 'provider' => 'whatsapp', 'name' => 'Sales', 'status' => 'connected', 'provider_account_id' => 'waba-test', 'provider_phone_id' => 'phone-test']);
    $c['settings']->update(['whatsapp_channel_id' => $channel->id]);
    $this->mock(ChannelManager::class)->shouldReceive('sendMessage')->once()
        ->withArgs(fn ($account, $recipient, $payload) => $payload['type'] === 'text')
        ->andReturn(['ok' => false, 'error_code' => '131047', 'error' => 'The 24-hour reply window has closed']);
    (new NotifyOrderEvent($event->id))->handle(app(SystemNotificationService::class));
    expect($event->fresh()->whatsapp_notified_at)->toBeNull()->and(Message::where('type', 'template')->count())->toBe(0);
});

it('rejects browser-provided order prices through the integration API', function () {
    $c = unifiedContext();
    $c['data']['groups'][0]['price'] = '0.01';
    $this->postJson('/api/commerce/store/orders', $c['data'])->assertUnprocessable()->assertJsonValidationErrors('groups.0.price');
    expect(Order::count())->toBe(0);
});

it('retries durable order events without repeating completed notification channels', function () {
    $c = unifiedContext();
    $c['data']['customer']['email'] = null;
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $event = $order->events()->first();
    $job = new NotifyOrderEvent($event->id);
    $notifications = app(SystemNotificationService::class);
    $job->handle($notifications);
    $job->handle($notifications);
    expect($event->fresh()->notification_attempts)->toBe(1)
        ->and($event->fresh()->customer_notified_at)->not->toBeNull()
        ->and(SystemNotification::where('type', 'commerce')->count())->toBe(1);
    $event->update(['notification_attempts' => 10, 'whatsapp_notified_at' => null]);
    $job->handle($notifications);
    expect($event->fresh()->notification_attempts)->toBe(10);
});

it('lists only enabled configured methods and saves methods in workspace settings', function () {
    $c = unifiedContext();
    expect(array_column(StoreOrderSetting::paymentMethods($c['workspace']->id), 'name'))->toBe(['Remitly', 'Taptap Send', 'MoneyGram']);
    $this->getJson('/api/commerce/store/settings')->assertOk()->assertJsonPath('payment_methods', []);
    $methods = [['id' => 'remitly', 'name' => 'Remitly', 'active' => '1', 'recipient_details' => 'Recipient details', 'instructions' => 'Transfer instructions', 'sort_order' => 0, 'fields' => [['name' => 'sender', 'label' => 'Sender name', 'required' => '1']]]];
    $this->actingAs($c['user'])->put(route('user.commerce.orders.settings.update'), ['currency' => 'USD', 'reservation_hours' => 24, 'payment_methods' => $methods])->assertSessionHasNoErrors();
    $this->getJson('/api/commerce/store/settings')->assertJsonPath('payment_methods.0.name', 'Remitly');
    $methods[0]['recipient_details'] = '';
    $this->put(route('user.commerce.orders.settings.update'), ['currency' => 'USD', 'reservation_hours' => 24, 'payment_methods' => $methods])->assertSessionHasNoErrors();
    $this->getJson('/api/commerce/store/settings')->assertJsonPath('payment_methods.0.name', 'Remitly')->assertJsonPath('payment_methods.0.recipient_details', null);
});

it('saves payment help links and exposes a safe video embed url', function () {
    $c = unifiedContext();
    $methods = [['id' => 'remitly', 'name' => 'Remitly', 'active' => '1', 'recipient_details' => 'Recipient details', 'instructions' => '1. Open Remitly', 'sort_order' => 0, 'video_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'help_url' => 'https://fashionfiest.com/pages/how-to-pay-with-remitly']];
    $this->actingAs($c['user'])->put(route('user.commerce.payment-services.update'), ['payment_methods' => $methods])->assertSessionHasNoErrors();

    $saved = StoreOrderSetting::paymentMethods($c['workspace']->id, true)[0];
    expect($saved['video_url'])->toBe('https://www.youtube.com/watch?v=dQw4w9WgXcQ')
        ->and($saved['video_embed_url'])->toBe('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ')
        ->and($saved['help_url'])->toBe('https://fashionfiest.com/pages/how-to-pay-with-remitly');

    $methods[0]['video_url'] = 'https://evil.example/video';
    $this->put(route('user.commerce.payment-services.update'), ['payment_methods' => $methods])->assertSessionHasErrors('payment_methods.0.video_url');
    $methods[0]['video_url'] = '';
    $methods[0]['help_url'] = 'http://insecure.example/guide';
    $this->put(route('user.commerce.payment-services.update'), ['payment_methods' => $methods])->assertSessionHasErrors('payment_methods.0.help_url');
});

it('converts supported video urls to embed urls only', function () {
    expect(StoreOrderSetting::videoEmbedUrl('https://youtu.be/dQw4w9WgXcQ'))->toBe('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ')
        ->and(StoreOrderSetting::videoEmbedUrl('https://vimeo.com/123456'))->toBe('https://player.vimeo.com/video/123456')
        ->and(StoreOrderSetting::videoEmbedUrl('https://evil.example/watch?v=dQw4w9WgXcQ'))->toBeNull()
        ->and(StoreOrderSetting::videoEmbedUrl(null))->toBeNull();
});

it('rejects invalid manual proof and protects private receipts', function () {
    $c = unifiedContext();
    $c['workspace']->update(['settings' => ['commerce' => ['payment_methods' => [['id' => 'remitly', 'name' => 'Remitly', 'active' => true, 'recipient_details' => 'Account', 'sort_order' => 0, 'fields' => [['name' => 'sender', 'label' => 'Sender', 'required' => true]]]]]]]);
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    app(OrderWorkflowService::class)->quote($order, ['shipping_address' => $c['data']['shipping_address'], 'shipping_amount' => 5]);
    $proof = ['payment_method_id' => 'remitly', 'transaction_id' => 'TX123', 'receipts' => [UploadedFile::fake()->image('proof.png')]];
    $url = '/api/commerce/store/orders/'.$order->submission_reference.'/evidence';
    $this->postJson($url, $proof)->assertJsonValidationErrors('fields.sender');
    $proof['fields'] = ['sender' => 'Buyer'];
    $proof['receipts'] = [UploadedFile::fake()->create('proof.pdf', 1, 'application/pdf')];
    $this->postJson($url, $proof)->assertJsonValidationErrors('receipts.0');
    $proof['receipts'] = array_fill(0, 6, UploadedFile::fake()->image('proof.png'));
    $this->postJson($url, $proof)->assertJsonValidationErrors('receipts');
    $proof['receipts'] = [UploadedFile::fake()->image('proof.png')->size(4097)];
    $this->postJson($url, $proof)->assertJsonValidationErrors('receipts.0');
    $proof['receipts'] = [UploadedFile::fake()->image('proof.png')];
    $proof['payment_method_id'] = 'disabled';
    $this->postJson($url, $proof)->assertJsonValidationErrors('payment_method_id');
    Storage::fake('local');
    Storage::disk('local')->put('commerce-receipts/legacy.png', 'receipt');
    $order->update(['payment_evidence' => ['receipt_path' => 'commerce-receipts/legacy.png']]);
    $this->actingAs($c['user'])->get(route('user.commerce.orders.receipt', $order))->assertOk();
    $this->get(route('user.commerce.orders.receipt', ['order' => $order, 'index' => -1]))->assertNotFound();
    $outsider = User::factory()->create();
    app(WorkspaceResolver::class)->current($outsider);
    $this->actingAs($outsider)->get(route('user.commerce.orders.receipt', $order))->assertNotFound();
});

it('blocks storefront creation without shipping while keeping staff quote workflow', function () {
    $c = withRetailLine(unifiedContext());
    $this->postJson('/api/commerce/store/orders', $c['data'])->assertUnprocessable();
    expect(Order::count())->toBe(0);
    expect(app(UnifiedOrderService::class)->create($c['workspace'], $c['data'])->shipping_quote_required)->toBeTrue();
});

it('quotes variant physical weight and shipping cost in the store currency', function () {
    $c = unifiedContext();
    $c['variants'][0]->update(['weight_kg' => 0.5]);
    $c['data']['groups'] = [['product_id' => $c['product']->id, 'mode' => 'retail', 'variant_id' => $c['variants'][0]->id, 'quantity' => 3]];
    $zone = ShippingZone::create(['workspace_id' => $c['workspace']->id, 'name' => 'US', 'code' => 'US', 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $c['workspace']->id, 'country_code' => 'US']);
    $method = ShippingMethod::create(['workspace_id' => $c['workspace']->id, 'name' => 'Air', 'code' => 'AIR', 'type' => 'air', 'is_active' => true]);
    $zone->rates()->create(['workspace_id' => $c['workspace']->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'max_weight_kg' => 2, 'price' => 5, 'price_per_kg' => 2, 'currency' => 'USD', 'is_active' => true]);
    $quote = app(UnifiedOrderService::class)->preview($c['workspace'], $c['data']);
    expect($quote['chargeable_weight_kg'])->toBe(1.5)->and($quote['shipping_amount'])->toBe('8.00')->and($quote['total'])->toBe('38.00');
    $c['data']['shipping_address']['country'] = 'BD';
    expect(app(UnifiedOrderService::class)->preview($c['workspace'], $c['data'])['shipping_quote_required'])->toBeTrue();
});

it('allows destination-only storefront quotes while orders require full contact details', function () {
    $c = unifiedContext();
    $data = $c['data'];
    $data['source'] = 'storefront_checkout';
    $data['customer'] = [];
    $data['shipping_address'] = ['country' => 'US'];
    $this->postJson('/api/commerce/store/orders/preview', $data)->assertOk();
    $this->postJson('/api/commerce/store/orders', $data)->assertJsonValidationErrors(['customer.name', 'customer.phone', 'shipping_address.line1', 'shipping_address.city']);
});

it('creates edits and deletes payment services with workspace scoped icon uploads', function () {
    Storage::fake('public');
    $c = unifiedContext();
    $url = route('user.commerce.orders.settings.update');
    $method = ['id' => 'custom-transfer', 'name' => 'Custom transfer', 'active' => '1', 'recipient_details' => 'Store recipient', 'instructions' => 'Send then upload proof', 'sort_order' => 1, 'fields' => [['name' => 'sender_name', 'label' => 'Sender name', 'required' => '1']]];
    $data = ['currency' => 'USD', 'reservation_hours' => 24, 'payment_methods' => [$method], 'payment_icons' => ['custom-transfer' => UploadedFile::fake()->image('icon.png')]];
    $this->actingAs($c['user'])->put($url, $data)->assertSessionHasNoErrors();
    $saved = StoreOrderSetting::paymentMethods($c['workspace']->id)[0];
    Storage::disk('public')->assertExists($saved['icon_path']);
    expect($saved['icon_path'])->toStartWith('payment-icons/'.$c['workspace']->id.'/');
    $this->getJson('/api/commerce/store/settings')->assertJsonPath('payment_methods.0.icon_url', Storage::disk('public')->url($saved['icon_path']));
    unset($data['payment_icons']);
    $data['payment_methods'][0]['name'] = 'Updated service';
    $this->put($url, $data)->assertSessionHasNoErrors();
    expect(StoreOrderSetting::paymentMethods($c['workspace']->id)[0]['icon_path'])->toBe($saved['icon_path']);
    $data['payment_icons'] = ['custom-transfer' => UploadedFile::fake()->image('replacement.jpg')];
    $this->put($url, $data)->assertSessionHasNoErrors();
    Storage::disk('public')->assertMissing($saved['icon_path']);
    $replacement = StoreOrderSetting::paymentMethods($c['workspace']->id)[0]['icon_path'];
    unset($data['payment_icons']);
    $data['payment_methods'][0]['remove_icon'] = '1';
    $this->put($url, $data)->assertSessionHasNoErrors();
    Storage::disk('public')->assertMissing($replacement);
    expect(StoreOrderSetting::paymentMethods($c['workspace']->id)[0]['icon_url'])->toEndWith('manual.svg');
    $data['payment_methods'] = [];
    $this->put($url, $data)->assertSessionHasNoErrors();
    expect(StoreOrderSetting::paymentMethods($c['workspace']->id))->toBe([]);
});

it('rejects unsafe or oversized icons and protects payment configuration from other users', function () {
    Storage::fake('public');
    $c = unifiedContext();
    $data = ['currency' => 'USD', 'reservation_hours' => 24, 'payment_methods' => StoreOrderSetting::defaultPaymentMethods(), 'payment_icons' => ['remitly' => UploadedFile::fake()->create('icon.svg', 1, 'image/svg+xml')]];
    $url = route('user.commerce.orders.settings.update');
    $this->actingAs($c['user'])->put($url, $data)->assertSessionHasErrors('payment_icons.remitly');
    $data['payment_icons']['remitly'] = UploadedFile::fake()->image('icon.png')->size(2049);
    $this->put($url, $data)->assertSessionHasErrors('payment_icons.remitly');
    unset($data['payment_icons']);
    $data['payment_methods'][0]['icon_path'] = 'payment-icons/another-workspace/icon.png';
    $this->put($url, $data)->assertSessionHasErrors('payment_methods.0.icon_path');
    $outsider = User::factory()->create();
    $c['workspace']->members()->attach($outsider, ['status' => 'active']);
    $this->withSession(['active_workspace_id' => $c['workspace']->id])->actingAs($outsider)->put($url, $data)->assertForbidden();
});

it('stores an optional workspace scoped payment qr code and exposes it to customers', function () {
    Storage::fake('public');
    $c = unifiedContext();
    $url = route('user.commerce.payment-services.update');
    $method = ['id' => 'bkash', 'name' => 'bKash', 'active' => '1', 'recipient_details' => 'Number: 017', 'instructions' => 'Scan and pay', 'sort_order' => 0];
    $data = ['payment_methods' => [$method]];
    $this->actingAs($c['user'])->put($url, $data)->assertSessionHasNoErrors();
    expect(StoreOrderSetting::paymentMethods($c['workspace']->id)[0]['qr_url'])->toBeNull();

    $data['payment_qr_codes'] = ['bkash' => UploadedFile::fake()->image('qr.png')];
    $this->put($url, $data)->assertSessionHasNoErrors();
    $saved = StoreOrderSetting::paymentMethods($c['workspace']->id)[0];
    expect($saved['qr_path'])->toStartWith('payment-qr/'.$c['workspace']->id.'/');
    Storage::disk('public')->assertExists($saved['qr_path']);
    $this->getJson('/api/commerce/store/settings')->assertJsonPath('payment_methods.0.qr_url', Storage::disk('public')->url($saved['qr_path']));

    unset($data['payment_qr_codes']);
    $this->put($url, $data)->assertSessionHasNoErrors();
    expect(StoreOrderSetting::paymentMethods($c['workspace']->id)[0]['qr_path'])->toBe($saved['qr_path']);

    $data['payment_qr_codes'] = ['bkash' => UploadedFile::fake()->image('qr2.jpg')];
    $this->put($url, $data)->assertSessionHasNoErrors();
    Storage::disk('public')->assertMissing($saved['qr_path']);
    $replacement = StoreOrderSetting::paymentMethods($c['workspace']->id)[0]['qr_path'];

    unset($data['payment_qr_codes']);
    $data['payment_methods'][0]['remove_qr'] = '1';
    $this->put($url, $data)->assertSessionHasNoErrors();
    Storage::disk('public')->assertMissing($replacement);
    expect(StoreOrderSetting::paymentMethods($c['workspace']->id)[0]['qr_url'])->toBeNull();

    unset($data['payment_methods'][0]['remove_qr']);
    $data['payment_qr_codes'] = ['bkash' => UploadedFile::fake()->image('qr3.png')];
    $this->put($url, $data)->assertSessionHasNoErrors();
    $last = StoreOrderSetting::paymentMethods($c['workspace']->id)[0]['qr_path'];
    $this->put($url, ['payment_methods' => [array_replace($method, ['id' => 'nagad', 'name' => 'Nagad'])]])->assertSessionHasNoErrors();
    Storage::disk('public')->assertMissing($last);
});

it('rejects unsafe or oversized payment qr codes and forged qr paths', function () {
    Storage::fake('public');
    $c = unifiedContext();
    $url = route('user.commerce.payment-services.update');
    $data = ['payment_methods' => StoreOrderSetting::defaultPaymentMethods(), 'payment_qr_codes' => ['remitly' => UploadedFile::fake()->create('qr.svg', 1, 'image/svg+xml')]];
    $this->actingAs($c['user'])->put($url, $data)->assertSessionHasErrors('payment_qr_codes.remitly');
    $data['payment_qr_codes']['remitly'] = UploadedFile::fake()->image('qr.png')->size(2049);
    $this->put($url, $data)->assertSessionHasErrors('payment_qr_codes.remitly');
    unset($data['payment_qr_codes']);
    $data['payment_methods'][0]['qr_path'] = 'payment-qr/another-workspace/qr.png';
    $this->put($url, $data)->assertSessionHasErrors('payment_methods.0.qr_path');
});

it('manages payment services through dedicated payment services page', function () {
    $c = unifiedContext();
    $this->actingAs($c['user'])->get(route('user.commerce.payment-services.index'))
        ->assertOk()
        ->assertSee('Payment Services')
        ->assertSee('Quick Presets');

    $methods = [
        [
            'id' => 'taptap-send',
            'name' => 'Taptap Send',
            'active' => '1',
            'recipient_details' => 'bKash +8801819876543',
            'instructions' => 'Send exact amount',
            'sort_order' => 0,
            'fields' => [['name' => 'sender_name', 'label' => 'Sender Name', 'required' => '1']],
        ],
    ];

    $this->put(route('user.commerce.payment-services.update'), ['payment_methods' => $methods])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(StoreOrderSetting::paymentMethods($c['workspace']->id)[0]['name'])->toBe('Taptap Send');
});

it('posts payment service customer fields as slug names and 1/0 required flags', function () {
    $c = unifiedContext();
    $this->actingAs($c['user'])->get(route('user.commerce.payment-services.index'))
        ->assertOk()
        ->assertDontSee('true-value="1"', false)
        ->assertSee(':value="fieldSlug(field.name || field.label)"', false)
        ->assertSee(':value="fieldRequired(field)"', false);

    $methods = [[
        'id' => 'remitly',
        'name' => 'Remitly',
        'active' => '1',
        'recipient_details' => 'bKash +8801819876543',
        'sort_order' => 0,
        'fields' => [
            ['name' => 'sender_name', 'label' => 'Sender Name', 'required' => '1'],
            ['name' => 'sender_phone', 'label' => 'Sender Phone', 'required' => '0'],
        ],
    ]];

    $this->put(route('user.commerce.payment-services.update'), ['payment_methods' => $methods])
        ->assertSessionHasNoErrors();

    $methods[0]['fields'][0]['required'] = 'true';
    $methods[0]['fields'][1]['name'] = 'Sender Phone';

    $this->put(route('user.commerce.payment-services.update'), ['payment_methods' => $methods])
        ->assertSessionHasErrors(['payment_methods.0.fields.0.required', 'payment_methods.0.fields.1.name']);
});

it('serves the store api without credentials from the oldest active workspace', function () {
    $c = unifiedContext();

    $this->getJson('/api/commerce/store/settings')
        ->assertOk()->assertJsonPath('currency', $c['settings']->fresh()->currency);
});

it('keeps the customer shipping address locked when staff save a quote', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);

    $this->actingAs($c['user'])->get(route('user.commerce.orders.show', $order))
        ->assertOk()->assertDontSee('name="shipping_line1"', false)->assertSee('1 Main Street')->assertDontSee('Order review help');

    $this->put(route('user.commerce.orders.quote', $order), ['shipping_line1' => 'Changed Road', 'shipping_country' => 'BD', 'shipping_amount' => 5])
        ->assertSessionHasNoErrors();

    expect($order->fresh()->shipping_address['line1'])->toBe('1 Main Street')
        ->and($order->fresh()->shipping_address['country'])->toBe('US');
});

it('deducts storefront order stock only once payment is confirmed and restores it on cancellation', function () {
    $c = unifiedContext();
    $zone = ShippingZone::create(['workspace_id' => $c['workspace']->id, 'name' => 'US', 'code' => 'US', 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $c['workspace']->id, 'country_code' => 'US']);
    $method = ShippingMethod::create(['workspace_id' => $c['workspace']->id, 'name' => 'Air', 'code' => 'AIR', 'type' => 'air', 'is_active' => true]);
    $zone->rates()->create(['workspace_id' => $c['workspace']->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'price' => 5, 'price_per_kg' => 0, 'currency' => 'USD', 'is_active' => true]);
    unset($c['data']['source']);
    $retail = fn (): array => array_merge($c['data'], ['submission_reference' => (string) Str::uuid(), 'groups' => [['product_id' => $c['product']->id, 'mode' => 'retail', 'variant_id' => $c['variants'][0]->id, 'quantity' => 2]]]);

    $placed = Order::findOrFail($this->postJson('/api/commerce/store/orders', $retail())->assertCreated()->json('data.id'));
    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(100)
        ->and((int) $placed->reservations()->where('state', 'reserved')->sum('quantity'))->toBe(2);

    $workflow = app(OrderWorkflowService::class);
    $workflow->transition($placed->fresh(), 'paid');
    $workflow->transition($placed->fresh(), 'paid');
    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(98)
        ->and((int) InventoryMovement::query()->where('order_id', $placed->id)->where('reason', 'order_paid')->sum('quantity_delta'))->toBe(-2);

    $cancelled = Order::findOrFail($this->postJson('/api/commerce/store/orders', $retail())->assertCreated()->json('data.id'));
    $workflow->transition($cancelled->fresh(), 'paid');
    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(96);
    $workflow->transition($cancelled->fresh(), 'cancelled');
    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(98);
});

it('never links a checkout to another contact through a typed email', function () {
    $c = unifiedContext();
    $victim = Contact::query()->create(['workspace_id' => $c['workspace']->id, 'phone' => '+15555550999', 'name' => 'Owner', 'email' => 'buyer@example.test']);

    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);

    expect($order->contact_id)->not->toBe($victim->id)
        ->and($order->contact->phone)->toBe('+15555550100')
        ->and($order->contact->email)->toBeNull()
        ->and($order->customer_snapshot['email'])->toBe('buyer@example.test')
        ->and(Contact::query()->where('workspace_id', $c['workspace']->id)->where('email', 'buyer@example.test')->count())->toBe(1);
});

it('simplifies order details and renders private payment galleries', function (array $evidence, int $count) {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $order->update(['status' => 'paid', 'payment_state' => 'paid', 'payment_evidence' => $evidence, 'delivery_notes' => 'Deliver at reception', 'duties_disclosure' => 'Buyer pays import duties']);
    $response = $this->actingAs($c['user'])->get(route('user.commerce.orders.show', $order));
    $response->assertOk()->assertDontSee('Add retail shipping box')->assertDontSee('Shipping quote and payment link')
        ->assertDontSee('BOX-1')->assertSee('1 Main Street')->assertSee('USD 108.00')
        ->assertSee('Deliver at reception')->assertSee('Buyer pays import duties');
    if ($count === 0) {
        $response->assertDontSee('commercePaymentGallery', false);
    } else {
        $response->assertSee('Payment screenshots ('.$count.')')->assertSee('payment-gallery-title');
        foreach (range(0, $count - 1) as $index) {
            $response->assertSee(route('user.commerce.orders.receipt', ['order' => $order, 'index' => $index, 'preview' => 1]));
        }
    }
})->with([
    'no evidence' => [[], 0],
    'one image' => [['receipts' => [['path' => 'one.png']]], 1],
    'multiple images' => [['receipts' => [['path' => 'one.png'], ['path' => 'two.png']]], 2],
    'legacy image' => [['receipt_path' => 'old.png'], 1],
]);

it('serves inline private previews without changing receipt downloads', function () {
    Storage::fake('local');
    Storage::disk('local')->put('commerce-receipts/proof.png', UploadedFile::fake()->image('proof.png')->get());
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $order->update(['payment_evidence' => ['receipts' => [['path' => 'commerce-receipts/proof.png'], ['path' => 'missing.png']]]]);
    $url = route('user.commerce.orders.receipt', $order);
    $this->actingAs($c['user'])->get($url)->assertOk()->assertHeader('Content-Disposition', 'attachment');
    $this->get($url.'?preview=1')->assertOk()->assertHeader('Content-Disposition', 'inline')->assertHeader('Content-Type', 'image/png');
    $this->get($url.'?preview=1&index=1')->assertNotFound();
    $this->get($url.'?preview=1&index=-1')->assertNotFound();
    $this->actingAs(User::factory()->create())->get($url.'?preview=1')->assertNotFound();
});

function ownerAlertContext(): array
{
    $c = unifiedContext();
    $channel = ChannelAccount::create(['workspace_id' => $c['workspace']->id, 'provider' => 'whatsapp', 'name' => 'Sales', 'status' => 'connected', 'provider_account_id' => 'waba-owner', 'provider_phone_id' => 'phone-owner']);
    $c['settings']->update(['owner_whatsapp_number' => '+8801711223344', 'whatsapp_channel_id' => $channel->id]);
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);

    return $c + ['channel' => $channel, 'order' => $order, 'event' => $order->events()->where('key', 'placed')->firstOrFail()];
}

it('texts the owner once when an order is placed and the service window is open', function () {
    $c = ownerAlertContext();
    $owner = Contact::create(['workspace_id' => $c['workspace']->id, 'phone' => '+8801711223344', 'name' => 'Owner']);
    Conversation::create(['workspace_id' => $c['workspace']->id, 'channel_account_id' => $c['channel']->id, 'provider' => 'whatsapp', 'contact_id' => $owner->id, 'session_expires_at' => now()->addHours(5)]);
    $this->mock(ChannelManager::class)->shouldReceive('sendMessage')->once()->withArgs(fn ($account, $recipient, $payload) => $recipient['to'] === '+8801711223344' && $payload['type'] === 'text' && str_contains($payload['body'], $c['order']->number) && str_contains($payload['body'], 'Buyer'))->andReturn(['ok' => true]);

    $job = new NotifyOrderEvent($c['event']->id);
    $job->handle(app(SystemNotificationService::class));
    $job->handle(app(SystemNotificationService::class));

    expect($c['event']->fresh()->owner_whatsapp_notified_at)->not->toBeNull();
});

it('falls back to the approved template for the owner outside the service window and skips when none exists', function () {
    $c = ownerAlertContext();
    $service = app(OrderOwnerWhatsAppNotificationService::class);
    $this->mock(ChannelManager::class)->shouldNotReceive('sendMessage');

    expect($service->send($c['order'], $c['event']))->toBeTrue();
});

it('does nothing for the owner when no number is set or for events other than placed', function () {
    $c = ownerAlertContext();
    $this->mock(ChannelManager::class)->shouldNotReceive('sendMessage');
    $service = app(OrderOwnerWhatsAppNotificationService::class);
    $other = $c['order']->events()->create(['key' => 'paid', 'label' => 'Paid', 'occurred_at' => now()]);

    expect($service->send($c['order'], $other))->toBeTrue();
    $c['settings']->update(['owner_whatsapp_number' => null]);
    expect($service->send($c['order'], $c['event']))->toBeTrue();
});

it('retries the owner alert when WhatsApp rejects it without failing the other notifications', function () {
    $c = ownerAlertContext();
    $owner = Contact::create(['workspace_id' => $c['workspace']->id, 'phone' => '+8801711223344', 'name' => 'Owner']);
    Conversation::create(['workspace_id' => $c['workspace']->id, 'channel_account_id' => $c['channel']->id, 'provider' => 'whatsapp', 'contact_id' => $owner->id, 'session_expires_at' => now()->addHours(5)]);
    $this->mock(ChannelManager::class)->shouldReceive('sendMessage')->once()->andReturn(['ok' => false, 'error' => 'rate limited']);

    expect(fn () => (new NotifyOrderEvent($c['event']->id))->handle(app(SystemNotificationService::class)))->toThrow(RuntimeException::class);
    expect($c['event']->fresh()->owner_whatsapp_notified_at)->toBeNull()->and($c['event']->fresh()->staff_notified_at)->not->toBeNull();
});

it('validates and normalizes the owner WhatsApp number in order settings', function () {
    $c = unifiedContext();
    Permission::findOrCreate('commerce.manage', 'web');
    $c['user']->givePermissionTo('commerce.manage');
    $payload = ['currency' => 'USD', 'reservation_hours' => 24, 'whatsapp_notifications' => 0];

    $this->actingAs($c['user'])->put(route('user.commerce.orders.settings.update'), $payload + ['owner_whatsapp_number' => '01711'])->assertSessionHasErrors('owner_whatsapp_number');
    $this->actingAs($c['user'])->put(route('user.commerce.orders.settings.update'), $payload + ['owner_whatsapp_number' => '+880 1711-223344'])->assertSessionHasNoErrors();

    expect($c['settings']->fresh()->owner_whatsapp_number)->toBe('+8801711223344');
});

it('saves the product rating request settings', function () {
    $c = unifiedContext();
    Permission::findOrCreate('commerce.manage', 'web');
    $c['user']->givePermissionTo('commerce.manage');
    $payload = ['currency' => 'USD', 'reservation_hours' => 24, 'whatsapp_notifications' => 0];

    $this->actingAs($c['user'])->put(route('user.commerce.orders.settings.update'), $payload + ['review_request_enabled' => 0, 'review_request_delay_hours' => 48])->assertSessionHasNoErrors();
    expect($c['settings']->fresh()->review_request_enabled)->toBeFalse()->and($c['settings']->fresh()->review_request_delay_hours)->toBe(48);

    $this->actingAs($c['user'])->put(route('user.commerce.orders.settings.update'), $payload + ['review_request_delay_hours' => 1000])->assertSessionHasErrors('review_request_delay_hours');
});

it('accepts wholesale packs with fewer sizes than the minimum sizes setting because customers never choose sizes', function () {
    $c = unifiedContext();
    $c['product']->update(['ws_min_sizes' => 5, 'ws_ratio_multiplier' => 1, 'ws_ratio_multiplier' => 1, 'ws_size_ratios' => [$c['color']->id => ['S' => 3, 'M' => 3]]]);

    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);

    expect($order->items->sum('quantity'))->toBe(18);
});

it('rejects a wholesale pack that has no sizes configured at all', function () {
    $c = unifiedContext();
    $c['product']->update(['ws_size_ratios' => [$c['color']->id => []]]);

    expect(fn () => app(UnifiedOrderService::class)->create($c['workspace'], $c['data']))->toThrow(ValidationException::class);
});

it('replaces a payment service icon through the dedicated payment services page', function () {
    Storage::fake('public');
    $c = unifiedContext();
    $url = route('user.commerce.payment-services.update');
    $method = ['id' => 'bank-deposit', 'name' => 'Bank deposit', 'active' => '1', 'recipient_details' => 'Account 123', 'instructions' => 'Upload proof', 'sort_order' => 1];
    $data = ['payment_methods' => [$method], 'payment_icons' => ['bank-deposit' => UploadedFile::fake()->image('first.png')]];
    $this->actingAs($c['user'])->put($url, $data)->assertSessionHasNoErrors();
    $first = StoreOrderSetting::paymentMethods($c['workspace']->id)[0]['icon_path'];
    Storage::disk('public')->assertExists($first);
    $data['payment_icons'] = ['bank-deposit' => UploadedFile::fake()->image('second.jpg')];
    $this->put($url, $data)->assertSessionHasNoErrors();
    $second = StoreOrderSetting::paymentMethods($c['workspace']->id)[0]['icon_path'];
    expect($second)->not->toBe($first);
    Storage::disk('public')->assertMissing($first);
    Storage::disk('public')->assertExists($second);
});

it('includes shipping in wholesale prices and quotes shipping for retail lines only', function () {
    $c = unifiedContext();
    $zone = ShippingZone::create(['workspace_id' => $c['workspace']->id, 'name' => 'US', 'code' => 'US', 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $c['workspace']->id, 'country_code' => 'US']);
    $method = ShippingMethod::create(['workspace_id' => $c['workspace']->id, 'name' => 'Air', 'code' => 'AIR', 'type' => 'air', 'is_active' => true]);
    $zone->rates()->create(['workspace_id' => $c['workspace']->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'price' => '5', 'price_per_kg' => 0, 'currency' => $c['settings']->currency, 'is_active' => true]);
    $service = app(UnifiedOrderService::class);

    $wholesaleOnly = $service->preview($c['workspace'], $c['data']);
    expect($wholesaleOnly['shipping_required'])->toBeFalse()->and($wholesaleOnly['shipping_options'])->toBe([])
        ->and($wholesaleOnly['shipping_amount'])->toBe('0.00')->and($wholesaleOnly['total'])->toBe('108.00');

    $mixed = $service->preview($c['workspace'], withRetailLine($c)['data']);
    expect($mixed['shipping_required'])->toBeTrue()->and($mixed['shipping_amount'])->toBe('5.00')->and($mixed['total'])->toBe('123.00');
});

it('prices pack-mode wholesale from the pack price list with exact line totals', function () {
    $c = unifiedContext();
    $c['product']->update(['ws_moq_unit' => 'packs', 'ws_main_moq' => 1, 'ws_pack_prices' => [['packs' => 2, 'price' => '500'], ['packs' => 3, 'price' => '600']]]);
    $service = app(UnifiedOrderService::class);

    $c['data']['groups'][0]['box_count'] = 2;
    expect($service->preview($c['workspace'], $c['data'])['subtotal'])->toBe('500.00');

    // 4 packs fall back to the 3-pack row's per-pack rate (200 each).
    $c['data']['groups'][0]['box_count'] = 4;
    expect($service->preview($c['workspace'], $c['data'])['subtotal'])->toBe('800.00');

    $c['product']->update(['ws_pack_prices' => [['packs' => 3, 'price' => '1000']]]);
    $c['data']['groups'][0]['box_count'] = 3;
    $three = $service->preview($c['workspace'], $c['data']);
    expect($three['subtotal'])->toBe('1000.00')
        ->and(collect($three['groups'][0]['items'])->sum(fn ($item) => (int) round((float) $item['line_total'] * 100)))->toBe(100000);

    $c['data']['groups'][0]['box_count'] = 2;
    expect(fn () => $service->preview($c['workspace'], $c['data']))->toThrow(ValidationException::class);
});

it('walks an order through every status with a packing checklist that can be ticked and unticked', function () {
    $c = unifiedContext();
    $c['product']->update(['ws_main_moq' => 1]);
    $c['data']['groups'][0]['box_count'] = 3;
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $workflow = app(OrderWorkflowService::class);
    $this->actingAs($c['user']);
    $statusUrl = route('user.commerce.orders.transition', $order);
    $show = route('user.commerce.orders.show', $order);
    $boxes = $order->boxes;
    expect($order->status)->toBe('awaiting_payment')->and($boxes)->toHaveCount(3);

    // The checklist only unlocks once payment is confirmed.
    $this->get($show)->assertOk()->assertDontSee('data-packing-toggle', false)->assertSee('data-packing-progress', false)->assertSee('Not packed yet');
    $this->putJson(route('user.commerce.orders.boxes.packed', [$order, $boxes[0]]), ['packed' => true])->assertUnprocessable();

    $this->put($statusUrl, ['status' => 'paid'])->assertSessionHasNoErrors();
    $this->put($statusUrl, ['status' => 'processing'])->assertSessionHasNoErrors();
    $this->get($show)->assertOk()->assertSee('data-packing-toggle', false);

    // Tick one box, then untick it again.
    $this->putJson(route('user.commerce.orders.boxes.packed', [$order, $boxes[0]]), ['packed' => true])->assertOk()->assertJson(['packed' => 1, 'total' => 3, 'status' => 'processing']);
    $this->putJson(route('user.commerce.orders.boxes.packed', [$order, $boxes[0]]), ['packed' => false])->assertOk()->assertJson(['packed' => 0]);
    expect($boxes[0]->fresh()->packed_at)->toBeNull();

    // Packing cannot be declared complete, or shipped, before every box is ticked.
    $this->put($statusUrl, ['status' => 'packed'])->assertSessionHasErrors('packing');
    $this->putJson(route('user.commerce.orders.boxes.packed', [$order, $boxes[1]]), ['packed' => true])->assertOk();
    $this->putJson(route('user.commerce.orders.boxes.packed-all', $order))->assertOk()->assertJson(['packed' => 3, 'status' => 'packed']);
    expect($order->fresh()->status)->toBe('packed');

    // Unticking a box of a packed order reopens packing; ticking it again completes it.
    $this->putJson(route('user.commerce.orders.boxes.packed', [$order, $boxes[2]]), ['packed' => false])->assertOk()->assertJson(['packed' => 2, 'status' => 'processing']);
    $this->putJson(route('user.commerce.orders.boxes.packed', [$order, $boxes[2]]), ['packed' => true])->assertOk()->assertJson(['status' => 'packed']);

    $this->put($statusUrl, ['status' => 'shipped'])->assertSessionHasErrors('tracking_number');
    $this->put($statusUrl, ['status' => 'shipped', 'tracking_number' => 'TRK-123', 'carrier' => 'DHL'])->assertSessionHasNoErrors();
    expect($order->fresh()->status)->toBe('shipped');

    // After dispatch the checklist is locked.
    $this->putJson(route('user.commerce.orders.boxes.packed', [$order, $boxes[0]]), ['packed' => false])->assertUnprocessable();
    $this->get($show)->assertOk()->assertDontSee('data-packing-toggle', false);

    $this->put($statusUrl, ['status' => 'completed'])->assertSessionHasNoErrors();
    expect($order->fresh()->status)->toBe('completed')->and($order->fresh()->delivered_at)->not->toBeNull();
    $this->get($show)->assertOk();
});

it('lets a member without update permission see but not change the packing checklist', function () {
    $c = unifiedContext();
    $c['data']['groups'][0]['box_count'] = 2;
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $workflow = app(OrderWorkflowService::class);
    $workflow->quote($order, ['shipping_address' => $c['data']['shipping_address'], 'shipping_amount' => 5, 'payment_url' => 'https://payment.example.test']);
    $workflow->transition($order->fresh(), 'paid');
    $viewer = workspaceMemberWith($c, ['commerce.orders.view']);
    $this->actingAs($viewer)->get(route('user.commerce.orders.show', $order))->assertOk()->assertDontSee('data-packing-toggle', false)->assertSee('Not packed yet');
    $this->actingAs($viewer)->putJson(route('user.commerce.orders.boxes.packed', [$order, $order->boxes()->first()]), ['packed' => true])->assertForbidden();
});

it('lets only the workspace owner delete orders, singly or in bulk, and releases held stock', function () {
    $c = unifiedContext();
    $workflow = app(OrderWorkflowService::class);
    $paid = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $workflow->quote($paid, ['shipping_address' => $c['data']['shipping_address'], 'shipping_amount' => 5, 'payment_url' => 'https://payment.example.test']);
    $workflow->transition($paid->fresh(), 'paid');
    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(94);
    $second = app(UnifiedOrderService::class)->create($c['workspace'], [...$c['data'], 'submission_reference' => (string) Str::uuid()]);
    $third = app(UnifiedOrderService::class)->create($c['workspace'], [...$c['data'], 'submission_reference' => (string) Str::uuid()]);
    $this->withSession(['active_workspace_id' => $c['workspace']->id]);

    $member = workspaceMemberWith($c, ['commerce.orders.view', 'commerce.orders.update']);
    $this->actingAs($member)->get(route('user.commerce.orders.index'))->assertOk()->assertSee('Select all orders')->assertDontSee('Danger zone')->assertDontSee('Delete order');
    $this->actingAs($member)->get(route('user.commerce.orders.show', $paid))->assertOk()->assertDontSee('Delete order');
    $this->actingAs($member)->delete(route('user.commerce.orders.destroy', $paid))->assertForbidden();
    $this->actingAs($member)->delete(route('user.commerce.orders.bulk-destroy'), ['ids' => [$paid->id]])->assertForbidden();
    expect(Order::query()->count())->toBe(3);

    $this->actingAs($c['user'])->get(route('user.commerce.orders.index'))->assertOk()->assertSee('Select all orders')->assertSee('Delete order');
    $this->actingAs($c['user'])->get(route('user.commerce.orders.show', $paid))->assertOk()->assertSee('Delete order');
    $this->actingAs($c['user'])->delete(route('user.commerce.orders.destroy', $paid))->assertRedirect(route('user.commerce.orders.index'));
    expect(Order::query()->count())->toBe(2)->and(Order::withTrashed()->count())->toBe(3)->and($c['variants'][0]->fresh()->stock_quantity)->toBe(100);
    expect(Order::withTrashed()->find($paid->id)->events()->where('key', 'deleted')->exists())->toBeTrue();

    $this->actingAs($c['user'])->delete(route('user.commerce.orders.bulk-destroy'), ['ids' => [$second->id, $third->id]])->assertRedirect();
    expect(Order::query()->count())->toBe(0);
    $this->actingAs($c['user'])->get(route('user.commerce.orders.show', $second))->assertNotFound();
});

it('rejects deleting orders from another workspace', function () {
    $c = unifiedContext();
    $other = unifiedContext();
    $foreign = app(UnifiedOrderService::class)->create($other['workspace'], $other['data']);
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id]);

    $this->delete(route('user.commerce.orders.destroy', $foreign))->assertNotFound();
    $this->delete(route('user.commerce.orders.bulk-destroy'), ['ids' => [$foreign->id]])->assertNotFound();
    $this->delete(route('user.commerce.orders.bulk-destroy'), ['ids' => []])->assertSessionHasErrors('ids');
    expect(Order::query()->count())->toBe(1);
});

it('changes the status of several orders at once and skips ones that cannot move', function () {
    $c = unifiedContext();
    $workflow = app(OrderWorkflowService::class);
    $paidOrders = collect(range(1, 2))->map(function () use ($c, $workflow) {
        $order = app(UnifiedOrderService::class)->create($c['workspace'], [...$c['data'], 'submission_reference' => (string) Str::uuid()]);
        $workflow->quote($order, ['shipping_address' => $c['data']['shipping_address'], 'shipping_amount' => 5, 'payment_url' => 'https://payment.example.test']);

        return $workflow->transition($order->fresh(), 'paid');
    });
    $unpaid = app(UnifiedOrderService::class)->create($c['workspace'], [...$c['data'], 'submission_reference' => (string) Str::uuid()]);
    $member = workspaceMemberWith($c, ['commerce.orders.view', 'commerce.orders.update']);

    $this->actingAs($member)->withSession(['active_workspace_id' => $c['workspace']->id])
        ->put(route('user.commerce.orders.bulk-transition'), ['ids' => [...$paidOrders->pluck('id'), $unpaid->id], 'status' => 'processing'])
        ->assertRedirect()->assertSessionHas('success')->assertSessionHas('warning', fn (string $warning): bool => str_contains($warning, $unpaid->number));

    $paidOrders->each(fn (Order $order) => expect($order->fresh()->status)->toBe('processing'));
    expect($unpaid->fresh()->status)->not->toBe('processing');
});

it('guards bulk status changes by permission and workspace', function () {
    $c = unifiedContext();
    $other = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $foreign = app(UnifiedOrderService::class)->create($other['workspace'], $other['data']);
    $viewer = workspaceMemberWith($c, ['commerce.orders.view']);
    $this->withSession(['active_workspace_id' => $c['workspace']->id]);

    $this->actingAs($viewer)->put(route('user.commerce.orders.bulk-transition'), ['ids' => [$order->id], 'status' => 'cancelled'])->assertForbidden();
    $this->actingAs($c['user'])->put(route('user.commerce.orders.bulk-transition'), ['ids' => [$foreign->id], 'status' => 'cancelled'])->assertNotFound();
    $this->actingAs($c['user'])->put(route('user.commerce.orders.bulk-transition'), ['ids' => [$order->id], 'status' => 'bogus'])->assertSessionHasErrors('status');
    expect($foreign->fresh()->status)->not->toBe('cancelled');
});

it('takes stock on payment only for the lines an edited order still contains', function () {
    $c = unifiedContext();
    $zone = ShippingZone::create(['workspace_id' => $c['workspace']->id, 'name' => 'US', 'code' => 'US', 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $c['workspace']->id, 'country_code' => 'US']);
    $method = ShippingMethod::create(['workspace_id' => $c['workspace']->id, 'name' => 'Air', 'code' => 'AIR', 'type' => 'air', 'is_active' => true]);
    $zone->rates()->create(['workspace_id' => $c['workspace']->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'price' => 5, 'price_per_kg' => 0, 'currency' => 'USD', 'is_active' => true]);
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);

    app(UnifiedOrderService::class)->updateOrder($order, $c['workspace'], ['submission_reference' => (string) Str::uuid(), 'groups' => [['product_id' => $c['product']->id, 'mode' => 'retail', 'variant_id' => $c['variants'][0]->id, 'quantity' => 2]]]);
    expect($order->reservations()->where('state', 'released')->count())->toBe(2);
    app(OrderWorkflowService::class)->transition($order->fresh(), 'paid');

    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(98)
        ->and($c['variants'][1]->fresh()->stock_quantity)->toBe(100)
        ->and($c['variants'][2]->fresh()->stock_quantity)->toBe(100);
});

it('keeps holding stock for an order whose payment proof awaits review', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    app(OrderWorkflowService::class)->quote($order, ['shipping_address' => $c['data']['shipping_address'], 'shipping_amount' => 5]);
    Storage::fake('local');
    $c['workspace']->update(['settings' => ['commerce' => ['payment_methods' => [['id' => 'remitly', 'name' => 'Remitly', 'active' => true, 'recipient_details' => 'Store account', 'instructions' => 'Transfer', 'sort_order' => 0, 'fields' => []]]]]]);
    $this->travel(23)->hours();
    $this->postJson('/api/commerce/store/orders/'.$order->submission_reference.'/evidence', ['payment_method_id' => 'remitly', 'transaction_id' => 'ABC', 'receipts' => [UploadedFile::fake()->image('one.png')]])->assertOk();

    $this->travel(2)->hours();
    app(OrderInventoryService::class)->expire();
    expect($order->fresh()->status)->toBe('awaiting_payment')
        ->and($order->reservations()->where('state', 'reserved')->where('expires_at', '>', now())->count())->toBe(3);

    $this->travel(30)->hours();
    app(OrderInventoryService::class)->expire();
    expect($order->fresh()->status)->toBe('awaiting_payment')
        ->and($order->reservations()->where('state', 'reserved')->where('expires_at', '>', now())->count())->toBe(3);

    app(OrderWorkflowService::class)->transition($order->fresh(), 'paid');
    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(94);
});

it('refuses store API cancellation of a paid order and keeps its stock taken', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    app(OrderWorkflowService::class)->quote($order, ['shipping_address' => $c['data']['shipping_address'], 'shipping_amount' => 5]);
    app(OrderWorkflowService::class)->transition($order->fresh(), 'paid');

    $this->postJson('/api/commerce/store/orders/'.$order->submission_reference.'/cancel')->assertUnprocessable();
    expect($order->fresh()->status)->toBe('paid')->and($c['variants'][0]->fresh()->stock_quantity)->toBe(94);

    $unpaid = app(UnifiedOrderService::class)->create($c['workspace'], [...$c['data'], 'submission_reference' => (string) Str::uuid()]);
    $this->postJson('/api/commerce/store/orders/'.$unpaid->submission_reference.'/cancel')->assertOk();
    expect($unpaid->fresh()->status)->toBe('cancelled');
});

it('releases held stock when an unpaid order is deleted and still expires holds of deleted orders', function () {
    $c = unifiedContext();
    $deleted = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    app(OrderWorkflowService::class)->delete($deleted);
    expect($deleted->reservations()->where('state', 'reserved')->count())->toBe(0);

    $legacyDeleted = app(UnifiedOrderService::class)->create($c['workspace'], [...$c['data'], 'submission_reference' => (string) Str::uuid()]);
    $legacyDeleted->delete();
    $live = app(UnifiedOrderService::class)->create($c['workspace'], [...$c['data'], 'submission_reference' => (string) Str::uuid()]);
    $this->travel(25)->hours();
    app(OrderInventoryService::class)->expire();

    expect($legacyDeleted->reservations()->where('state', 'reserved')->count())->toBe(0)
        ->and($live->fresh()->status)->toBe('cancelled');
});

it('filters the order list by created date range', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $order->forceFill(['created_at' => now()->subDays(20)])->save();
    $this->withSession(['active_workspace_id' => $c['workspace']->id]);
    $index = fn (int $fromDaysAgo, int $toDaysAgo) => route('user.commerce.orders.index', ['from' => now()->subDays($fromDaysAgo)->toDateString(), 'to' => now()->subDays($toDaysAgo)->toDateString()]);

    $this->actingAs($c['user'])->get($index(25, 15))->assertOk()->assertSee($order->number);
    $this->actingAs($c['user'])->get($index(3, 0))->assertOk()->assertDontSee($order->number.'<', false)->assertSee('No orders matched');
});

it('filters the customer list by registered date range for page and ajax requests', function () {
    $c = unifiedContext();
    $make = fn (string $name, $registeredAt) => Customer::query()->create([
        'workspace_id' => $c['workspace']->id,
        'contact_id' => Contact::query()->create(['workspace_id' => $c['workspace']->id, 'name' => $name, 'phone' => '+8801'.random_int(100000000, 999999999)])->id,
        'registered_at' => $registeredAt,
    ]);
    $make('Recent Buyer Zeta', now()->subDay());
    $make('Old Buyer Omega', now()->subDays(40));
    $this->withSession(['active_workspace_id' => $c['workspace']->id]);
    $url = route('user.commerce.customers.index', ['from' => now()->subDays(7)->toDateString()]);

    $this->actingAs($c['user'])->get($url)->assertOk()->assertSee('Recent Buyer Zeta')->assertDontSee('Old Buyer Omega');
    $this->actingAs($c['user'])->getJson($url)->assertOk()->assertJsonPath('total', 1);
});

it('shows a WhatsApp inbox chat button for each order with a contact', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $this->withSession(['active_workspace_id' => $c['workspace']->id]);

    $this->actingAs($c['user'])->get(route('user.commerce.orders.index'))
        ->assertOk()
        ->assertSee(route('user.inbox.contacts.conversation', $order->contact_id), false);

    $this->actingAs(workspaceMemberWith($c, ['commerce.orders.view']))->get(route('user.commerce.orders.index'))
        ->assertOk()
        ->assertDontSee(route('user.inbox.contacts.conversation', $order->contact_id), false);
});

it('refreshes the storefront when an order holds, consumes or releases stock', function () {
    $c = unifiedContext();
    $workspaceId = $c['workspace']->id;
    $forWorkspace = fn (RevalidateStorefront $job): bool => $job->workspace === $workspaceId && $job->tags === ['all'];

    Queue::fake([NotifyOrderEvent::class, RevalidateStorefront::class, SendOrderReviewRequest::class]);
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    Queue::assertPushed(RevalidateStorefront::class, $forWorkspace);

    Queue::fake([NotifyOrderEvent::class, RevalidateStorefront::class, SendOrderReviewRequest::class]);
    $this->travel(25)->hours();
    app(OrderInventoryService::class)->expire();
    Queue::assertPushed(RevalidateStorefront::class, $forWorkspace);
    expect($order->reservations()->where('state', 'reserved')->exists())->toBeFalse();
});

it('refreshes the storefront when a paid order takes stock off the shelf', function () {
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);

    Queue::fake([NotifyOrderEvent::class, RevalidateStorefront::class, SendOrderReviewRequest::class]);
    app(OrderWorkflowService::class)->transition($order->fresh(), 'paid');

    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(94);
    Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->workspace === $c['workspace']->id);
});

it('shows reserved pieces in the stock matrix and marks fully reserved variants', function () {
    $c = unifiedContext();
    $product = $c['product'];
    foreach ([['Color', 'color', ['Red']], ['Size', 'size', ['S', 'M', 'L']]] as $position => [$name, $code, $values]) {
        $option = $product->options()->create(['workspace_id' => $product->workspace_id, 'name' => $name, 'code' => $code, 'position' => $position]);
        foreach ($values as $valuePosition => $value) {
            $option->values()->create(['workspace_id' => $product->workspace_id, 'value' => $value, 'position' => $valuePosition]);
        }
    }
    foreach ($c['variants'] as $variant) {
        $variant->update(['attributes' => ['color' => 'Red', 'size' => $variant->size]]);
    }
    $c['variants'][2]->update(['stock_quantity' => 3]);
    app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $this->actingAs($c['user']);

    $this->get(route('user.commerce.products.edit', ['product' => $product, 'step' => 5]))
        ->assertSuccessful()
        ->assertSeeText('9 reserved')
        ->assertSeeText('3 reserved')
        ->assertSeeText('Some pieces are reserved by unpaid orders.');

    $this->get(route('user.commerce.inventory.index'))
        ->assertSuccessful()
        ->assertSeeText('Fully reserved');
});

it('sends the cancellation reason and proof image on WhatsApp', function () {
    Storage::fake('public');
    $c = unifiedContext();
    $order = app(UnifiedOrderService::class)->create($c['workspace'], $c['data']);
    $channel = ChannelAccount::create(['workspace_id' => $c['workspace']->id, 'provider' => 'whatsapp', 'name' => 'Sales', 'status' => 'connected', 'provider_account_id' => 'waba-test', 'provider_phone_id' => 'phone-test']);
    $c['settings']->update(['whatsapp_notifications' => true, 'whatsapp_channel_id' => $channel->id]);
    $event = $order->events()->create(['key' => 'cancelled', 'label' => 'Order cancelled – payment not received', 'note' => 'Payment not found.', 'attachment' => 'commerce/orders/1/cancellations/proof.jpg', 'occurred_at' => now()]);

    $this->mock(ChannelManager::class)->shouldReceive('sendMessage')->once()
        ->withArgs(fn ($account, $to, array $payload): bool => $payload['type'] === 'image' && str_contains($payload['caption'], 'Reason: Payment not found.') && str_contains($payload['url'], 'proof.jpg'))
        ->andReturn(['ok' => true, 'provider_message_id' => 'cancel-1']);

    app(OrderWhatsAppNotificationService::class)->send($order->fresh('contact'), $event);
});
