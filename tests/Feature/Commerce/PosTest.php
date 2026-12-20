<?php

use App\Models\User;
use App\Modules\Commerce\Database\Seeders\PosDemoSeeder;
use App\Modules\Commerce\Jobs\NotifyOrderEvent;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderPayment;
use App\Modules\Commerce\Models\OrderReservation;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderInventoryService;
use App\Modules\Commerce\Services\OrderPackingService;
use App\Modules\Commerce\Services\OrderWorkflowService;
use App\Modules\Commerce\Services\PosService;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\CustomerAddress;
use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use App\Modules\Contacts\Models\Contact;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Media\Models\Media;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake([NotifyOrderEvent::class]);
});

function posContext(): array
{
    $user = User::factory()->create();
    $workspace = app(WorkspaceResolver::class)->current($user);
    $settings = StoreOrderSetting::forWorkspace($workspace->id);
    $product = Product::query()->create(['workspace_id' => $workspace->id, 'name' => 'POS shirt', 'slug' => 'pos-shirt-'.$workspace->id, 'sku' => 'POS-'.$workspace->id, 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 10, 'wholesale_price' => 6, 'ws_enabled' => true, 'ws_main_moq' => 12, 'ws_color_moq' => 6, 'ws_min_sizes' => 3, 'ws_ratio_multiplier' => 1]);
    $color = $product->colors()->create(['workspace_id' => $workspace->id, 'name' => 'Red', 'hex_code' => '#FF0000']);
    $product->update(['ws_size_ratios' => [$color->id => ['S' => 2, 'M' => 3, 'L' => 1]]]);
    $variants = collect(['S', 'M', 'L'])->map(fn ($size) => $product->variants()->create(['workspace_id' => $workspace->id, 'color_id' => $color->id, 'sku' => 'POS-'.$workspace->id.'-'.$size, 'meta_retailer_id' => 'POS-'.$workspace->id.'-'.$size, 'size' => $size, 'price' => 10, 'stock_quantity' => 100, 'status' => 'active']));
    $data = ['submission_reference' => (string) Str::uuid(), 'fulfillment_type' => 'pickup', 'walk_in' => false, 'handover' => false, 'customer' => ['name' => 'POS buyer', 'phone' => '+15555550123'], 'groups' => [['product_id' => $product->id, 'mode' => 'retail', 'variant_id' => $variants[0]->id, 'quantity' => 2]]];

    return compact('user', 'workspace', 'settings', 'product', 'color', 'variants', 'data');
}

function posPayment(string $amount = '5.00', string $currency = 'USD'): array
{
    return OrderPayment::factory()->make(['amount' => $amount, 'currency' => $currency])->only(['submission_reference', 'amount', 'currency', 'method']);
}

function posManager(User $user): void
{
    $role = Role::findOrCreate('POS manager', 'web');
    $role->givePermissionTo([Permission::findOrCreate('commerce.manage', 'web'), Permission::findOrCreate('commerce.view', 'web')]);
    $user->assignRole($role);
}

it('prices mixed pickup carts with tier prices and snapshots configured packs', function () {
    $c = posContext();
    $c['product']->tierPrices()->create(['workspace_id' => $c['workspace']->id, 'min_quantity' => 12, 'unit_price' => 5]);
    $c['data']['groups'][] = ['product_id' => $c['product']->id, 'mode' => 'wholesale', 'color_id' => $c['color']->id, 'box_count' => 2];
    $order = app(PosService::class)->checkout($c['workspace'], $c['data'], $c['user']);
    expect($order->source)->toBe('pos')->and($order->fulfillment_type)->toBe('pickup')->and($order->shipping_address)->toBe([])
        ->and($order->shipping_amount)->toBe('0.0000')->and($order->total)->toBe('80.0000')->and($order->items->sum('quantity'))->toBe(14)
        ->and($order->boxes)->toHaveCount(2)->and($order->status)->toBe('processing')->and($order->payment_state)->toBe('unpaid');
    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(100);
    $c['product']->update(['ws_size_ratios' => []]);
    expect($order->groups->where('mode', 'wholesale')->first()->ratio)->toEqual(['S' => 2, 'M' => 3, 'L' => 1]);
});

it('records deposits and later payments independently from fulfillment', function () {
    $c = posContext();
    $c['data']['payment'] = posPayment();
    $c['data']['handover'] = true;
    $service = app(PosService::class);
    $order = $service->checkout($c['workspace'], $c['data'], $c['user']);
    expect($order->status)->toBe('completed')->and($order->payment_state)->toBe('partially_paid')->and($order->paidAmount())->toBe('5.00')->and($order->balanceDue())->toBe('15.00');
    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(98);
    $service->recordPayment($order, posPayment('15.00'), $c['user']);
    expect($order->fresh()->payment_state)->toBe('paid')->and($order->fresh()->balanceDue())->toBe('0.00')->and($order->fresh()->status)->toBe('completed');
    $service->pickup($order);
    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(98);
    expect($service->customerBalances($order->contact))->toEqual([['currency' => 'USD', 'amount' => '0.00']]);
});

it('allows named customers to collect goods without an initial payment', function () {
    $c = posContext();
    $c['data']['handover'] = true;
    $order = app(PosService::class)->checkout($c['workspace'], $c['data'], $c['user']);
    expect($order->payment_state)->toBe('unpaid')->and($order->balanceDue())->toBe('20.00')->and($order->status)->toBe('completed');
});

it('completes fully paid walk-in sales and records cash change separately', function () {
    $c = posContext();
    unset($c['data']['customer']);
    $c['data']['walk_in'] = true;
    $c['data']['handover'] = true;
    $c['data']['payment'] = array_merge(posPayment('20'), ['tendered_amount' => '50']);
    $order = app(PosService::class)->checkout($c['workspace'], $c['data'], $c['user']);
    expect($order->contact_id)->toBeNull()->and($order->status)->toBe('completed')->and($order->paidAmount())->toBe('20.00')
        ->and($order->payments[0]->change_amount)->toBe('30.0000')->and($order->payments[0]->staff_id)->toBe($c['user']->id);
});

it('rolls back walk-in credit sales and uncollected walk-in sales', function (bool $handover, string $amount) {
    $c = posContext();
    unset($c['data']['customer']);
    $c['data']['walk_in'] = true;
    $c['data']['handover'] = $handover;
    $c['data']['payment'] = posPayment($amount);
    expect(fn () => app(PosService::class)->checkout($c['workspace'], $c['data'], $c['user']))->toThrow(ValidationException::class);
    expect(Order::count())->toBe(0)->and(OrderPayment::count())->toBe(0)->and($c['variants'][0]->fresh()->stock_quantity)->toBe(100);
})->with([[true, '5'], [false, '20']]);

it('makes checkout and payment retries idempotent and rejects changed submissions', function () {
    $c = posContext();
    $c['data']['handover'] = true;
    $c['data']['payment'] = posPayment('5');
    $service = app(PosService::class);
    $order = $service->checkout($c['workspace'], $c['data'], $c['user']);
    expect($service->checkout($c['workspace'], $c['data'], $c['user'])->id)->toBe($order->id);
    $service->recordPayment($order, $c['data']['payment'], $c['user']);
    expect(Order::count())->toBe(1)->and(OrderPayment::count())->toBe(1)->and($c['variants'][0]->fresh()->stock_quantity)->toBe(98);
    $changed = array_replace($c['data']['payment'], ['amount' => '6']);
    try {
        $service->recordPayment($order, $changed, $c['user']);
        $this->fail('Expected payment conflict.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(409);
    }
    $c['data']['handover'] = false;
    try {
        $service->checkout($c['workspace'], $c['data'], $c['user']);
        $this->fail('Expected checkout conflict.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(409);
    }
});

it('rejects overpayments wrong currencies inactive methods and insufficient cash', function (array $overrides) {
    $c = posContext();
    $service = app(PosService::class);
    $order = $service->checkout($c['workspace'], $c['data'], $c['user']);
    expect(fn () => $service->recordPayment($order, array_replace(posPayment(), $overrides), $c['user']))->toThrow(ValidationException::class);
    expect(OrderPayment::count())->toBe(0)->and($order->fresh()->payment_state)->toBe('unpaid');
})->with([[['amount' => '21']], [['currency' => 'BDT']], [['method' => 'inactive']], [['tendered_amount' => '1']], [['amount' => '0.001']], [['amount' => '20.001']], [['tendered_amount' => '10.001']]]);

it('allows active configured manual methods and keeps customer currencies separate', function () {
    $c = posContext();
    $c['workspace']->update(['settings' => ['commerce' => ['payment_methods' => [['id' => 'bank', 'name' => 'Bank transfer', 'active' => true, 'recipient_details' => 'Local bank']]]]]);
    $service = app(PosService::class);
    $c['data']['payment'] = array_replace(posPayment(), ['method' => 'bank', 'reference' => 'BANK-1']);
    $first = $service->checkout($c['workspace'], $c['data'], $c['user']);
    $c['settings']->update(['currency' => 'BDT']);
    $c['data']['submission_reference'] = (string) Str::uuid();
    unset($c['data']['payment']);
    $second = $service->checkout($c['workspace'], $c['data'], $c['user']);
    expect($service->customerBalances($first->contact))->toEqual([['currency' => 'BDT', 'amount' => '20.00'], ['currency' => 'USD', 'amount' => '15.00']]);
    expect($second->contact_id)->toBe($first->contact_id);
});

it('blocks payment and handover until a delivery shipping quote exists', function () {
    $c = posContext();
    $c['data']['fulfillment_type'] = 'delivery';
    $c['data']['shipping_address'] = ['name' => 'Buyer', 'phone' => '+15555550123', 'line1' => 'Main Street', 'city' => 'Boston', 'country' => 'US'];
    $c['data']['payment'] = posPayment();
    $service = app(PosService::class);
    expect(fn () => $service->checkout($c['workspace'], $c['data'], $c['user']))->toThrow(ValidationException::class);
    expect(Order::count())->toBe(0);
    unset($c['data']['payment']);
    $order = $service->checkout($c['workspace'], $c['data'], $c['user']);
    expect($order->status)->toBe('requested')->and($order->total)->toBeNull();
    expect(fn () => $service->recordPayment($order, posPayment(), $c['user']))->toThrow(ValidationException::class);
    app(OrderWorkflowService::class)->quote($order, ['shipping_address' => $c['data']['shipping_address'], 'shipping_amount' => '5']);
    expect($order->fresh()->status)->toBe('processing')->and($order->fresh()->total)->toBe('25.0000');
    $service->recordPayment($order->fresh(), posPayment(), $c['user']);
    expect(fn () => app(OrderWorkflowService::class)->quote($order->fresh(), ['shipping_address' => $c['data']['shipping_address'], 'shipping_amount' => '6']))->toThrow(ValidationException::class);
    $box = app(OrderPackingService::class)->addRetailBox($order->fresh(), [$order->items[0]->id => 2]);
    app(OrderPackingService::class)->markPacked($order->fresh(), $box->id);
    $shipped = app(OrderWorkflowService::class)->transition($order->fresh(), 'shipped', ['tracking_number' => 'POS-TRACK']);
    expect($shipped->payment_state)->toBe('partially_paid')->and($c['variants'][0]->fresh()->stock_quantity)->toBe(98);
    app(OrderWorkflowService::class)->transition($shipped, 'shipped', ['tracking_number' => 'RETRY']);
    expect($shipped->shipment()->count())->toBe(1)->and($c['variants'][0]->fresh()->stock_quantity)->toBe(98);
});

it('prevents cancelling confirmed payments or handed-over sales and releases unpaid reservations', function () {
    $c = posContext();
    $service = app(PosService::class);
    $order = $service->checkout($c['workspace'], $c['data'], $c['user']);
    $service->recordPayment($order, posPayment(), $c['user']);
    expect(fn () => app(OrderWorkflowService::class)->transition($order->fresh(), 'cancelled'))->toThrow(ValidationException::class);
    expect(fn () => app(OrderWorkflowService::class)->transition($order->fresh(), 'paid'))->toThrow(ValidationException::class);
    $c['data']['submission_reference'] = (string) Str::uuid();
    $unpaid = $service->checkout($c['workspace'], $c['data'], $c['user']);
    app(OrderWorkflowService::class)->transition($unpaid, 'cancelled');
    expect($unpaid->reservations()->where('state', 'released')->sum('quantity'))->toBe('2');
    expect(fn () => $service->recordPayment($unpaid->fresh(), posPayment(), $c['user']))->toThrow(ValidationException::class);
    $service->pickup($order->fresh());
    expect(fn () => app(OrderWorkflowService::class)->transition($order->fresh(), 'cancelled'))->toThrow(ValidationException::class);
});

it('rechecks expired reservations and never oversells at pickup', function () {
    $c = posContext();
    $c['variants'][0]->update(['stock_quantity' => 2]);
    $service = app(PosService::class);
    $first = $service->checkout($c['workspace'], $c['data'], $c['user']);
    $this->travel(25)->hours();
    app(OrderInventoryService::class)->expire();
    $c['data']['submission_reference'] = (string) Str::uuid();
    $second = $service->checkout($c['workspace'], $c['data'], $c['user']);
    expect(fn () => $service->pickup($first))->toThrow(ValidationException::class);
    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(2);
    $service->pickup($second);
    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(0);
});

it('renders POS screens filters receipts and validates tampered prices', function () {
    $c = posContext();
    posManager($c['user']);
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id]);
    $this->get(route('user.commerce.pos.index'))->assertOk()->assertSee('Point of sale');
    $this->getJson(route('user.commerce.pos.products', ['search' => $c['variants'][0]->sku]))->assertOk()->assertJsonPath('data.0.id', $c['product']->id);
    $this->postJson(route('user.commerce.pos.preview'), $c['data'])->assertOk()->assertJsonPath('data.total', '20.00');
    $c['data']['groups'][0]['unit_price'] = '0.01';
    $this->postJson(route('user.commerce.pos.checkout'), $c['data'])->assertUnprocessable()->assertJsonValidationErrors('groups.0.unit_price');
    unset($c['data']['groups'][0]['unit_price']);
    $c['data']['payment'] = posPayment();
    $response = $this->postJson(route('user.commerce.pos.checkout'), $c['data'])->assertCreated();
    $order = Order::findOrFail($response->json('data.id'));
    $this->get($response->json('data.url'))->assertOk()->assertSee('POS payments and balance')->assertSee('15.00');
    $this->get($response->json('data.receipt_url'))->assertOk()->assertSee('Sales receipt')->assertSee('Payments')->assertSee('USD 15.00');
    $this->get(route('user.commerce.orders.index', ['source' => 'pos', 'payment_state' => 'partially_paid']))->assertOk()->assertSee($order->number);
    $this->get(route('user.commerce.orders.index', ['payment_state' => 'paid']))->assertOk()->assertDontSee($order->number);
    $this->getJson(route('user.commerce.pos.customer-balance', $order->contact))->assertOk()->assertJsonPath('data.0.amount', '15.00');
});

it('shows primary product images and reserved-stock color and size options in POS', function () {
    $c = posContext();
    posManager($c['user']);
    $c['variants'][0]->update(['stock_quantity' => 4]);
    $c['variants'][1]->update(['stock_quantity' => 3]);
    $c['variants'][2]->update(['stock_quantity' => 0]);
    $primary = Media::query()->create(['name' => 'Primary', 'file_name' => 'primary.png', 'original_name' => 'primary.png', 'extension' => 'png', 'type' => 'image', 'mime_type' => 'image/png', 'disk' => 'public', 'path' => 'https://example.test/primary.png', 'size' => 100]);
    $colorPhoto = Media::query()->create(['name' => 'Red front', 'file_name' => 'red-front.png', 'original_name' => 'red-front.png', 'extension' => 'png', 'type' => 'image', 'mime_type' => 'image/png', 'disk' => 'public', 'path' => 'https://example.test/red-front.png', 'size' => 100]);
    $c['product']->update(['primary_media_id' => $primary->id]);
    $c['product']->gallery()->create(['workspace_id' => $c['workspace']->id, 'media_id' => $colorPhoto->id, 'color_id' => $c['color']->id, 'media_type' => 'image', 'position' => 0]);
    $order = app(PosService::class)->checkout($c['workspace'], $c['data'], $c['user']);
    expect(OrderReservation::query()->where('order_id', $order->id)->where('variant_id', $c['variants'][0]->id)->value('quantity'))->toBe(2);

    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id])
        ->getJson(route('user.commerce.pos.products'))
        ->assertOk()
        ->assertJsonPath('data.0.image_url', $primary->url)
        ->assertJsonPath('data.0.gallery.0.url', $primary->url)
        ->assertJsonPath('data.0.gallery.1.url', $colorPhoto->url)
        ->assertJsonPath('data.0.colors.0.name', 'Red')
        ->assertJsonPath('data.0.colors.0.hex_code', '#FF0000')
        ->assertJsonPath('data.0.minimum', 12)
        ->assertJsonPath('data.0.color_minimum', 6)
        ->assertJsonPath('data.0.minimum_sizes', 3)
        ->assertJsonPath('data.0.single_piece_price', '10.0000')
        ->assertJsonPath('data.0.colors.0.available', 5)
        ->assertJsonPath('data.0.colors.0.sizes.0.name', 'S')
        ->assertJsonPath('data.0.colors.0.sizes.0.available', 2)
        ->assertJsonPath('data.0.colors.0.sizes.1.name', 'M')
        ->assertJsonCount(2, 'data.0.colors.0.sizes');
});

it('sells retail and wholesale lines together in one POS sale', function () {
    $c = posContext();
    posManager($c['user']);
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id]);

    $mixed = $c['data'];
    $mixed['groups'][] = ['product_id' => $c['product']->id, 'mode' => 'wholesale', 'color_id' => $c['color']->id, 'box_count' => 1, 'size_quantities' => ['S' => 6, 'M' => 6, 'L' => 6]];
    $preview = $this->postJson(route('user.commerce.pos.preview'), $mixed)->assertOk()->json('data');
    expect(collect($preview['groups'])->pluck('mode')->unique()->sort()->values()->all())->toBe(['retail', 'wholesale']);

    $unknown = $c['data'];
    $unknown['groups'] = [['product_id' => $c['product']->id + 999, 'mode' => 'wholesale', 'color_id' => $c['color']->id, 'box_count' => 1, 'size_quantities' => ['S' => 6]]];
    $this->postJson(route('user.commerce.pos.preview'), $unknown)->assertNotFound();
});

it('shows uncolored available sizes and handles products without an image', function () {
    $c = posContext();
    posManager($c['user']);
    $c['variants']->each(fn ($variant) => $variant->update(['color_id' => null]));
    $c['product']->colors()->delete();
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id])
        ->getJson(route('user.commerce.pos.products'))
        ->assertOk()->assertJsonPath('data.0.image_url', null)
        ->assertJsonCount(0, 'data.0.colors')->assertJsonCount(3, 'data.0.sizes')
        ->assertJsonPath('data.0.available', 300);
});

it('omits sizes with no remaining stock from POS availability', function () {
    $c = posContext();
    posManager($c['user']);
    $c['variants']->each(fn ($variant) => $variant->update(['stock_quantity' => 0]));
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id])
        ->getJson(route('user.commerce.pos.products'))
        ->assertOk()->assertJsonPath('data.0.available', 0)
        ->assertJsonPath('data.0.colors.0.available', 0)->assertJsonCount(0, 'data.0.colors.0.sizes');
});

it('removes the redundant create-order link while keeping POS access', function () {
    $c = posContext();
    posManager($c['user']);
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id])
        ->get(route('user.commerce.orders.index'))
        ->assertOk()->assertDontSee('Create Order')->assertSee(route('user.commerce.pos.index'));
    $this->get(route('user.commerce.orders.create'))->assertOk();
});

it('enforces POS permissions and isolates other workspaces on every order action', function () {
    $c = posContext();
    $order = app(PosService::class)->checkout($c['workspace'], $c['data'], $c['user']);
    $outsider = User::factory()->create();
    $c['workspace']->members()->attach($outsider, ['status' => 'active']);
    $this->actingAs($outsider)->withSession(['active_workspace_id' => $c['workspace']->id]);
    $this->get(route('user.commerce.pos.index'))->assertForbidden();
    $this->postJson(route('user.commerce.pos.checkout'), $c['data'])->assertForbidden();
    $this->postJson(route('user.commerce.pos.payment', $order), posPayment())->assertForbidden();
    $this->post(route('user.commerce.pos.pickup', $order))->assertForbidden();
    $this->get(route('user.commerce.pos.receipt', $order))->assertForbidden();
    $otherUser = User::factory()->create();
    $otherWorkspace = app(WorkspaceResolver::class)->current($otherUser);
    posManager($otherUser);
    $this->actingAs($otherUser)->withSession(['active_workspace_id' => $otherWorkspace->id]);
    $this->postJson(route('user.commerce.pos.payment', $order), posPayment())->assertNotFound();
    $this->post(route('user.commerce.pos.pickup', $order))->assertNotFound();
    $this->get(route('user.commerce.pos.receipt', $order))->assertNotFound();
    $this->getJson(route('user.commerce.pos.customer-balance', $order->contact))->assertNotFound();
    $this->postJson(route('user.commerce.pos.checkout'), $c['data'])->assertNotFound();
});

it('requires delivery fields but permits pickup without an address and verifies wholesale minimums', function () {
    $c = posContext();
    posManager($c['user']);
    $this->actingAs($c['user']);
    $delivery = array_replace($c['data'], ['fulfillment_type' => 'delivery']);
    $this->postJson(route('user.commerce.pos.checkout'), $delivery)->assertUnprocessable()->assertJsonValidationErrors('shipping_address.line1');
    $c['data']['groups'] = [['product_id' => $c['product']->id, 'mode' => 'wholesale', 'color_id' => $c['color']->id, 'box_count' => 1]];
    $this->postJson(route('user.commerce.pos.preview'), $c['data'])->assertUnprocessable()->assertJsonValidationErrors('groups');
    $c['data']['groups'][0]['box_count'] = 2;
    $c['data']['groups'][0]['ratio'] = ['S' => 1];
    $this->postJson(route('user.commerce.pos.preview'), $c['data'])->assertUnprocessable()->assertJsonValidationErrors('groups.0.ratio');
});

it('previews and checks out multiple wholesale colors with editable total size quantities', function () {
    $c = posContext();
    $blue = $c['product']->colors()->create(['workspace_id' => $c['workspace']->id, 'name' => 'Blue', 'hex_code' => '#0000FF']);
    $blueVariants = collect(['S', 'M', 'L'])->map(fn ($size) => $c['product']->variants()->create([
        'workspace_id' => $c['workspace']->id, 'color_id' => $blue->id, 'sku' => 'POS-'.$c['workspace']->id.'-BLUE-'.$size,
        'meta_retailer_id' => 'POS-'.$c['workspace']->id.'-BLUE-'.$size, 'size' => $size, 'price' => 10, 'stock_quantity' => 100, 'status' => 'active',
    ]));
    $groups = [
        ['product_id' => $c['product']->id, 'mode' => 'wholesale', 'color_id' => $c['color']->id, 'size_quantities' => ['S' => 6, 'M' => 7, 'L' => 6]],
        ['product_id' => $c['product']->id, 'mode' => 'wholesale', 'color_id' => $blue->id, 'size_quantities' => ['S' => 6, 'M' => 6, 'L' => 6]],
    ];
    $c['data']['groups'] = $groups;
    posManager($c['user']);
    $this->actingAs($c['user']);

    $this->postJson(route('user.commerce.pos.preview'), $c['data'])
        ->assertOk()
        ->assertJsonPath('data.groups.0.quantity', 19)
        ->assertJsonPath('data.groups.1.quantity', 18);

    $response = $this->postJson(route('user.commerce.pos.checkout'), $c['data'])->assertCreated();
    $order = $response->json('data.id');
    $order = Order::query()->with(['groups', 'boxes.contents.item'])->findOrFail($order);

    expect($order->items->sum('quantity'))->toBe(37)
        ->and($order->groups->pluck('ratio')->all())->toEqual([['S' => 6, 'M' => 7, 'L' => 6], ['S' => 6, 'M' => 6, 'L' => 6]])
        ->and($order->boxes)->toHaveCount(2)
        ->and($order->boxes->map(fn ($box) => $box->contents->sum('quantity'))->all())->toBe([19, 18])
        ->and($blueVariants->first()->fresh()->stock_quantity)->toBe(100);
});

it('rejects invalid POS wholesale size mixes and quantities exceeding reserved stock', function () {
    $c = posContext();
    posManager($c['user']);
    $this->actingAs($c['user']);
    $group = ['product_id' => $c['product']->id, 'mode' => 'wholesale', 'color_id' => $c['color']->id];
    $invalidMixes = [
        ['S' => 6, 'M' => 6],
        ['S' => 5, 'M' => 6, 'L' => 6],
        ['S' => 6, 'M' => 6, 'L' => 6, 'Unavailable' => 6],
    ];

    foreach ($invalidMixes as $sizeQuantities) {
        $data = array_replace($c['data'], ['groups' => [array_merge($group, ['size_quantities' => $sizeQuantities])]]);
        $this->postJson(route('user.commerce.pos.preview'), $data)->assertUnprocessable()->assertJsonValidationErrors('groups');
    }

    $c['product']->update(['ws_main_moq' => 40]);
    $belowMainMinimum = array_replace($c['data'], ['groups' => [array_merge($group, ['size_quantities' => ['S' => 6, 'M' => 6, 'L' => 6]])]]);
    $this->postJson(route('user.commerce.pos.preview'), $belowMainMinimum)->assertUnprocessable()->assertJsonValidationErrors('groups');
    $c['product']->update(['ws_main_moq' => 12]);

    $reservedData = array_replace($c['data'], ['groups' => [array_merge($group, ['size_quantities' => ['S' => 6, 'M' => 6, 'L' => 6]])]]);
    $this->postJson(route('user.commerce.pos.checkout'), $reservedData)->assertCreated();
    $oversizedData = array_replace($c['data'], ['groups' => [array_merge($group, ['size_quantities' => ['S' => 95, 'M' => 6, 'L' => 6]])]]);
    $this->postJson(route('user.commerce.pos.preview'), $oversizedData)->assertUnprocessable()->assertJsonValidationErrors('groups');
    $this->postJson(route('user.commerce.pos.checkout'), $oversizedData)->assertStatus(409);
    expect(Order::count())->toBe(1)->and($c['variants'][0]->fresh()->stock_quantity)->toBe(100);
});

it('deducts completed wholesale quantities from the selected color and size variants', function () {
    $c = posContext();
    $blue = $c['product']->colors()->create(['workspace_id' => $c['workspace']->id, 'name' => 'Blue', 'hex_code' => '#0000FF']);
    $blueVariants = collect(['S', 'M', 'L'])->map(fn ($size) => $c['product']->variants()->create([
        'workspace_id' => $c['workspace']->id, 'color_id' => $blue->id, 'sku' => 'POS-'.$c['workspace']->id.'-BLUE-'.$size,
        'meta_retailer_id' => 'POS-'.$c['workspace']->id.'-BLUE-'.$size, 'size' => $size, 'price' => 10, 'stock_quantity' => 100, 'status' => 'active',
    ]));
    $c['data']['handover'] = true;
    $c['data']['groups'] = [
        ['product_id' => $c['product']->id, 'mode' => 'wholesale', 'color_id' => $c['color']->id, 'size_quantities' => ['S' => 8, 'M' => 6, 'L' => 6]],
        ['product_id' => $c['product']->id, 'mode' => 'wholesale', 'color_id' => $blue->id, 'size_quantities' => ['S' => 6, 'M' => 7, 'L' => 6]],
    ];
    posManager($c['user']);
    $this->actingAs($c['user']);

    $response = $this->postJson(route('user.commerce.pos.checkout'), $c['data'])->assertCreated();
    $order = Order::query()->with(['items', 'boxes.contents.item'])->findOrFail($response->json('data.id'));

    expect($order->status)->toBe('completed')
        ->and($order->items->sum('quantity'))->toBe(39)
        ->and($order->boxes)->toHaveCount(2)
        ->and($c['variants']->map(fn ($variant) => $variant->fresh()->stock_quantity)->all())->toBe([92, 94, 94])
        ->and($blueVariants->map(fn ($variant) => $variant->fresh()->stock_quantity)->all())->toBe([94, 93, 94]);
});

it('seeds the POS demo once using the real checkout and payment workflows', function () {
    $c = posContext();
    config(['commerce-demo.workspace_id' => $c['workspace']->id]);
    $this->seed(PosDemoSeeder::class);
    $this->seed(PosDemoSeeder::class);
    $order = Order::query()->where('source', 'pos')->firstOrFail();
    expect(Order::count())->toBe(1)->and($order->payments)->toHaveCount(1)->and($order->balanceDue())->toBe('67.00');
    $payment = OrderPayment::factory()->forOrder($order, $c['user'])->make();
    expect($payment->workspace_id)->toBe($c['workspace']->id)->and($payment->order_id)->toBe($order->id);
});

it('uses the order currency precision for payments and remaining balances', function (string $currency, string $amount, string $balance) {
    $c = posContext();
    $c['settings']->update(['currency' => $currency]);
    $c['data']['payment'] = posPayment($amount, $currency);
    $order = app(PosService::class)->checkout($c['workspace'], $c['data'], $c['user']);
    expect($order->balanceDue())->toBe($balance);
})->with([['JPY', '5', '15'], ['KWD', '5.123', '14.877']]);

it('sells pack-priced wholesale as whole packs at the pack list price', function () {
    $c = posContext();
    posManager($c['user']);
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id]);
    $c['product']->update(['ws_moq_unit' => 'packs', 'ws_main_moq' => 1, 'ws_pack_prices' => [['packs' => 2, 'price' => '100'], ['packs' => 3, 'price' => '120']]]);

    $data = $c['data'];
    $data['groups'] = [['product_id' => $c['product']->id, 'mode' => 'wholesale', 'color_id' => $c['color']->id, 'box_count' => 2]];
    $preview = $this->postJson(route('user.commerce.pos.preview'), $data)->assertOk()->json('data');
    expect($preview['subtotal'])->toBe('100.00')->and($preview['groups'][0]['quantity'])->toBe(12);

    $data['groups'][0]['box_count'] = 1;
    $this->postJson(route('user.commerce.pos.preview'), $data)->assertUnprocessable()->assertJsonValidationErrors('groups');

    $this->getJson(route('user.commerce.pos.products'))->assertOk()->assertJsonPath('data.0.pack_pricing', true)->assertJsonPath('data.0.min_packs', 2);
});

it('gives a color added after the pack sizes were saved the default pack instead of an empty one', function () {
    $c = posContext();
    posManager($c['user']);
    $c['product']->options()->create(['workspace_id' => $c['workspace']->id, 'name' => 'Size', 'code' => 'size', 'position' => 0])
        ->values()->createMany(collect(['S', 'M', 'L'])->map(fn (string $size, int $position): array => ['workspace_id' => $c['workspace']->id, 'value' => $size, 'position' => $position])->all());
    $blue = $c['product']->colors()->create(['workspace_id' => $c['workspace']->id, 'name' => 'Blue', 'hex_code' => '#0000FF', 'position' => 1]);
    foreach (['S', 'M', 'L'] as $size) {
        $c['product']->variants()->create(['workspace_id' => $c['workspace']->id, 'color_id' => $blue->id, 'sku' => 'POS-BLUE-'.$size, 'meta_retailer_id' => 'POS-BLUE-'.$size, 'size' => $size, 'price' => 10, 'stock_quantity' => 100, 'status' => 'active']);
    }

    $this->actingAs($c['user'])->getJson(route('user.commerce.pos.products'))->assertOk()
        ->assertJsonPath('data.0.ratios.'.$c['color']->id.'.M', 3)
        ->assertJsonPath('data.0.ratios.'.$blue->id.'.S', 6)
        ->assertJsonPath('data.0.ratios.'.$blue->id.'.M', 6)
        ->assertJsonPath('data.0.ratios.'.$blue->id.'.L', 6);

    $c['data']['groups'] = [['product_id' => $c['product']->id, 'mode' => 'wholesale', 'color_id' => $blue->id, 'box_count' => 1]];
    expect(app(PosService::class)->checkout($c['workspace'], $c['data'], $c['user'])->items->sum('quantity'))->toBe(18);
});

it('applies cashier discounts and records split payments with cash change', function () {
    $c = posContext();
    posManager($c['user']);
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id]);
    $data = $c['data'];
    $data['groups'][0]['quantity'] = 10;
    $data['groups'][0]['line_discount'] = 5;
    $data['discount'] = ['type' => 'percent', 'value' => 10];

    $preview = $this->postJson(route('user.commerce.pos.preview'), $data)->assertOk()->json('data');
    expect($preview['subtotal'])->toBe('100.00')->and($preview['discount_amount'])->toBe('14.50')->and($preview['total'])->toBe('85.50');

    $data['payments'] = [
        ['amount' => '50.00', 'currency' => 'USD', 'method' => 'cash', 'submission_reference' => (string) Str::uuid(), 'tendered_amount' => '60.00'],
        ['amount' => '35.50', 'currency' => 'USD', 'method' => 'cash', 'submission_reference' => (string) Str::uuid()],
    ];
    $id = $this->postJson(route('user.commerce.pos.checkout'), $data)->assertCreated()->json('data.id');
    $order = Order::query()->findOrFail($id);
    expect($order->payment_state)->toBe('paid')->and($order->payments)->toHaveCount(2)
        ->and($order->payments->firstWhere('amount', '50.0000')->change_amount)->toBe('10.0000');

    $data['discount'] = ['type' => 'amount', 'value' => 500];
    unset($data['payments']);
    $data['submission_reference'] = (string) Str::uuid();
    $this->postJson(route('user.commerce.pos.preview'), $data)->assertUnprocessable()->assertJsonValidationErrors('discount');

    $role = WorkspaceRole::query()->create(['workspace_id' => $c['workspace']->id, 'name' => 'Cashier', 'is_system' => false]);
    foreach (['workspace.view', 'commerce.pos.use'] as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => $c['workspace']->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $cashier = User::factory()->create();
    $c['workspace']->members()->attach($cashier, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);
    $this->actingAs($cashier)->withSession(['active_workspace_id' => $c['workspace']->id])
        ->postJson(route('user.commerce.pos.preview'), [...$c['data'], 'discount' => ['type' => 'amount', 'value' => 1]])->assertUnprocessable()->assertJsonValidationErrors('discount');
});

it('finds customers and barcodes and holds sales within the workspace only', function () {
    $c = posContext();
    posManager($c['user']);
    $other = posContext();
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id]);
    $contact = Contact::withoutEvents(fn () => Contact::query()->create(['workspace_id' => $c['workspace']->id, 'name' => 'Rahim Traders', 'phone' => '+8801711000000', 'source' => 'manual', 'opt_in_status' => 'unknown']));
    Contact::withoutEvents(fn () => Contact::query()->create(['workspace_id' => $other['workspace']->id, 'name' => 'Rahim Elsewhere', 'phone' => '+8801711000001', 'source' => 'manual', 'opt_in_status' => 'unknown']));

    $this->getJson(route('user.commerce.pos.customers', ['q' => 'Rahim']))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $contact->id);

    $this->getJson(route('user.commerce.pos.products', ['code' => $c['variants'][1]->sku]))->assertOk()->assertJsonPath('matched_variant_id', $c['variants'][1]->id);
    $this->getJson(route('user.commerce.pos.products', ['code' => $other['variants'][1]->sku]))->assertOk()->assertJsonCount(0, 'data');

    $held = $this->postJson(route('user.commerce.pos.held.store'), ['label' => 'Table 4', 'payload' => ['lines' => [['product_id' => $c['product']->id, 'mode' => 'retail']]]])->assertCreated()->json('data.id');
    $this->getJson(route('user.commerce.pos.held.index'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.label', 'Table 4');

    $this->actingAs($other['user'])->withSession(['active_workspace_id' => $other['workspace']->id]);
    posManager($other['user']);
    $this->getJson(route('user.commerce.pos.held.index'))->assertOk()->assertJsonCount(0, 'data');
    $this->deleteJson(route('user.commerce.pos.held.destroy', $held))->assertNotFound();

    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id]);
    $this->deleteJson(route('user.commerce.pos.held.destroy', $held))->assertOk();
    $this->getJson(route('user.commerce.pos.held.index'))->assertJsonCount(0, 'data');
});

it('suggests united states street addresses and returns nothing when the geocoder fails', function () {
    $c = posContext();
    posManager($c['user']);
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id]);
    Cache::flush();
    Http::fake(['*photon*' => Http::sequence()->push(['features' => [
        ['properties' => ['countrycode' => 'US', 'street' => 'Northwest 1st Street', 'housenumber' => '729', 'city' => 'Fort Lauderdale', 'state' => 'Florida', 'postcode' => '33311']],
        ['properties' => ['countrycode' => 'MX', 'street' => 'Calle de Mesones', 'housenumber' => '72', 'city' => 'Mexico City']],
        ['properties' => ['countrycode' => 'US', 'name' => 'Some park']],
    ]])->push('', 500)]);

    $this->getJson(route('user.commerce.pos.address-suggestions', ['q' => '729 NW 1st', 'country' => 'US']))->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.line1', '729 Northwest 1st Street')->assertJsonPath('data.0.state', 'FL')->assertJsonPath('data.0.postal_code', '33311')->assertJsonPath('data.0.country', 'US');
    $this->getJson(route('user.commerce.pos.address-suggestions', ['q' => '72']))->assertUnprocessable();

    Cache::flush();
    $this->getJson(route('user.commerce.pos.address-suggestions', ['q' => '1 Main St', 'country' => 'US']))->assertOk()->assertJsonCount(0, 'data');
});

it('saves a customer and address immediately without duplicating by phone and within the workspace', function () {
    $c = posContext();
    posManager($c['user']);
    $other = posContext();
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id]);
    $address = ['name' => 'Ann Lee', 'phone' => '+13055550100', 'line1' => '729 NW 1st St', 'city' => 'Fort Lauderdale', 'state' => 'FL', 'postal_code' => '33311'];

    $id = $this->postJson(route('user.commerce.pos.customers.store'), ['name' => 'Ann Lee', 'phone' => '+13055550100', 'address' => $address])->assertCreated()
        ->assertJsonPath('data.addresses.0.line1', '729 NW 1st St')->assertJsonPath('data.addresses.0.is_default', true)->json('data.id');
    $this->postJson(route('user.commerce.pos.customers.store'), ['name' => 'Ann Lee', 'phone' => '+13055550100'])->assertCreated()->assertJsonPath('data.id', $id);
    expect(Contact::query()->where('workspace_id', $c['workspace']->id)->where('phone', '+13055550100')->count())->toBe(1);

    $this->postJson(route('user.commerce.pos.customers.store'), ['name' => 'No Street', 'phone' => '+13055550101', 'address' => ['city' => 'Miami']])->assertUnprocessable();
    $this->postJson(route('user.commerce.pos.customers.addresses.store', $id), [...$address, 'line1' => '1 Ocean Dr', 'city' => 'Miami'])->assertCreated()->assertJsonPath('data.is_default', false);
    $this->getJson(route('user.commerce.pos.customers', ['q' => 'Ann']))->assertOk()->assertJsonCount(2, 'data.0.addresses');

    $this->actingAs($other['user'])->withSession(['active_workspace_id' => $other['workspace']->id]);
    posManager($other['user']);
    $this->postJson(route('user.commerce.pos.customers.addresses.store', $id), $address)->assertNotFound();
    $this->getJson(route('user.commerce.pos.customers', ['q' => 'Ann']))->assertJsonCount(0, 'data');
});

it('looks up postal codes for the United States and Bangladesh and tolerates provider failures', function () {
    $c = posContext();
    posManager($c['user']);
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id]);
    Cache::flush();
    Http::fake([
        '*zippopotam*/US/33311' => Http::response(['places' => [['place name' => 'Fort Lauderdale', 'state' => 'Florida', 'state abbreviation' => 'FL']]]),
        '*zippopotam*/BD/1212' => Http::response(['places' => [['place name' => 'Gulshan Model Town ', 'state' => 'Dhaka', 'state abbreviation' => '']]]),
        '*zippopotam*' => Http::response('', 404),
    ]);

    $this->getJson(route('user.commerce.pos.postal-lookup', ['country' => 'US', 'postal_code' => '33311']))->assertOk()
        ->assertJsonPath('data.city', 'Fort Lauderdale')->assertJsonPath('data.state', 'FL')->assertJsonPath('data.country', 'US');
    $this->getJson(route('user.commerce.pos.postal-lookup', ['country' => 'BD', 'postal_code' => '1212']))->assertOk()
        ->assertJsonPath('data.city', 'Dhaka')->assertJsonPath('data.state', 'Dhaka')->assertJsonPath('data.area', 'Gulshan Model Town');
    $this->getJson(route('user.commerce.pos.postal-lookup', ['country' => 'US', 'postal_code' => '00000']))->assertOk()->assertJsonPath('data', null);
    $this->getJson(route('user.commerce.pos.postal-lookup', ['country' => 'US', 'postal_code' => 'abc']))->assertOk()->assertJsonPath('data', null);
    $this->getJson(route('user.commerce.pos.postal-lookup', ['country' => 'FR', 'postal_code' => '75001']))->assertUnprocessable();
});

it('searches addresses in the chosen country and does not repeat a number already in the street name', function () {
    $c = posContext();
    posManager($c['user']);
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id]);
    Cache::flush();
    Http::fake(['*photon*' => Http::response(['features' => [
        ['properties' => ['countrycode' => 'BD', 'street' => 'Uttara Road', 'city' => 'Dhaka', 'state' => 'Dhaka Division', 'postcode' => '1230']],
        ['properties' => ['countrycode' => 'US', 'street' => 'National Forest Road 2334', 'city' => 'Hurley', 'state' => 'Wisconsin']],
    ]])]);

    $this->getJson(route('user.commerce.pos.address-suggestions', ['q' => '12 Uttara', 'country' => 'BD']))->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.line1', '12 Uttara Road')->assertJsonPath('data.0.state', 'Dhaka')->assertJsonPath('data.0.country', 'BD');
    Http::assertSent(fn ($request) => str_contains($request->url(), 'bbox=88.0'));

    Cache::flush();
    $this->getJson(route('user.commerce.pos.address-suggestions', ['q' => '2334 National', 'country' => 'US']))->assertOk()
        ->assertJsonPath('data.0.line1', 'National Forest Road 2334');
});

it('normalises international phone numbers, dedupes contacts across formats and accepts Bangladesh addresses', function () {
    $c = posContext();
    posManager($c['user']);
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id]);
    $address = ['name' => 'Rahim', 'phone' => '01712-345678', 'line1' => 'House 4, Road 2', 'line2' => 'Gulshan Model Town', 'city' => 'Dhaka', 'state' => 'Dhaka', 'postal_code' => '1212', 'country' => 'bd'];

    $this->postJson(route('user.commerce.pos.customers.store'), ['name' => 'Rahim', 'phone' => '+1 (305) 555-0100'])->assertCreated()->assertJsonPath('data.phone', '+13055550100');
    $this->postJson(route('user.commerce.pos.customers.store'), ['name' => 'Rahim again', 'phone' => '+13055550100'])->assertCreated();
    expect(Contact::query()->where('workspace_id', $c['workspace']->id)->where('phone', '+13055550100')->count())->toBe(1);

    $this->postJson(route('user.commerce.pos.customers.store'), ['name' => 'Bad', 'phone' => '12'])->assertUnprocessable()->assertJsonValidationErrors('phone');
    $this->postJson(route('user.commerce.pos.customers.store'), ['name' => 'Bad', 'phone' => '+8801712345678', 'address' => [...$address, 'phone' => 'abc']])->assertUnprocessable()->assertJsonValidationErrors('address.phone');
    $this->postJson(route('user.commerce.pos.customers.store'), ['name' => 'Bad', 'phone' => '+8801712345678', 'address' => [...$address, 'phone' => '+8801712345678', 'country' => 'ZZ']])->assertUnprocessable()->assertJsonValidationErrors('address.country');

    $this->postJson(route('user.commerce.pos.customers.store'), ['name' => 'Rahim BD', 'phone' => '+8801712345678', 'address' => [...$address, 'phone' => '+8801712345678']])->assertCreated()
        ->assertJsonPath('data.addresses.0.country', 'BD')->assertJsonPath('data.addresses.0.postal_code', '1212');
});

it('searches every supported country when none is chosen and picks the country from the result', function () {
    $c = posContext();
    posManager($c['user']);
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id]);
    Cache::flush();
    Http::fake(fn ($request) => Http::response(['features' => str_contains($request->url(), 'bbox=88.0')
        ? [['properties' => ['countrycode' => 'BD', 'street' => 'Uttara Road', 'city' => 'Dhaka', 'state' => 'Dhaka Division', 'postcode' => '1230']]]
        : [['properties' => ['countrycode' => 'US', 'street' => 'Northwest 1st Street', 'housenumber' => '729', 'city' => 'Miami', 'state' => 'Florida', 'postcode' => '33128']]]]));

    $countries = collect($this->getJson(route('user.commerce.pos.address-suggestions', ['q' => '729 1st']))->assertOk()->assertJsonCount(2, 'data')->json('data'))->pluck('country')->all();
    expect($countries)->toEqualCanonicalizing(['US', 'BD']);
    $this->getJson(route('user.commerce.pos.address-suggestions', ['q' => '729 1st']))->assertJsonFragment(['postal_code' => '33128', 'state' => 'FL']);
});

it('prints one invoice in A4 and 80mm receipt formats with store branding and keeps the packing slip free of prices', function () {
    $c = posContext();
    posManager($c['user']);
    $other = posContext();
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id]);
    StorefrontSetting::query()->updateOrCreate(['workspace_id' => $c['workspace']->id], ['config' => ['name' => 'Acme Fashion', 'address' => '12 Market Street', 'tax_id' => 'TAX-99', 'invoice_footer' => 'Pay within 7 days.']]);
    $c['data']['payment'] = posPayment();
    $order = Order::findOrFail($this->postJson(route('user.commerce.pos.checkout'), $c['data'])->assertCreated()->json('data.id'));

    $this->get(route('user.commerce.orders.invoice.print', $order))->assertOk()
        ->assertSee('Acme Fashion')->assertSee('12 Market Street')->assertSee('TAX-99')->assertSee('Pay within 7 days.')
        ->assertSee('INV-'.$order->number)->assertSee('USD 20.00')->assertSee('Balance due')->assertSee('USD 5.00');
    $this->get(route('user.commerce.orders.invoice.print', ['order' => $order, 'format' => 'receipt']))->assertOk()
        ->assertSee('Acme Fashion')->assertSee('Sales receipt')->assertSee('Payments')->assertSee('INV-'.$order->number);
    $this->get(route('user.commerce.pos.receipt', $order))->assertOk()->assertSee('Acme Fashion')->assertSee('Sales receipt');
    $this->get(route('user.commerce.orders.packing-slip', $order))->assertOk()->assertSee('Packing slip')->assertSee('Acme Fashion')->assertDontSee('USD 20.00');
    $this->get(route('user.commerce.orders.show', $order))->assertOk()->assertSee('Documents')->assertSee('Print invoice')->assertSee('Print receipt (80mm)')->assertDontSee('Cancel order');

    $this->actingAs($other['user'])->withSession(['active_workspace_id' => $other['workspace']->id]);
    posManager($other['user']);
    $this->get(route('user.commerce.orders.invoice.print', $order))->assertNotFound();
    $viewer = User::factory()->create();
    $c['workspace']->members()->attach($viewer, ['status' => 'active']);
    $this->actingAs($viewer)->withSession(['active_workspace_id' => $c['workspace']->id]);
    $this->get(route('user.commerce.orders.invoice.print', $order))->assertForbidden();
});

it('shows no balance due once an order is marked paid without a recorded payment', function () {
    $order = new Order(['total' => '1400.00', 'currency' => 'USD', 'payment_state' => 'paid']);

    expect($order->balanceDue())->toBe('0.00');

    $order->payment_state = 'unpaid';

    expect($order->balanceDue())->toBe('1400.00');
});

it('keeps holding stock for a paid delivery sale past the hold window so it cannot be oversold', function () {
    $c = posContext();
    $c['variants'][0]->update(['stock_quantity' => 2]);
    $c['data']['fulfillment_type'] = 'delivery';
    $c['data']['shipping_address'] = ['name' => 'Buyer', 'phone' => '+15555550123', 'line1' => 'Main Street', 'city' => 'Boston', 'country' => 'US'];
    $service = app(PosService::class);
    $order = $service->checkout($c['workspace'], $c['data'], $c['user']);
    app(OrderWorkflowService::class)->quote($order, ['shipping_address' => $c['data']['shipping_address'], 'shipping_amount' => '5']);
    $service->recordPayment($order->fresh(), posPayment('25.00'), $c['user']);
    expect($order->fresh()->payment_state)->toBe('paid')->and($c['variants'][0]->fresh()->stock_quantity)->toBe(2);

    $this->travel(25)->hours();
    app(OrderInventoryService::class)->expire();
    $c['data']['submission_reference'] = (string) Str::uuid();
    expect(fn () => $service->checkout($c['workspace'], $c['data'], $c['user']))->toThrow(ValidationException::class);

    $box = app(OrderPackingService::class)->addRetailBox($order->fresh(), [$order->items[0]->id => 2]);
    app(OrderPackingService::class)->markPacked($order->fresh(), $box->id);
    app(OrderWorkflowService::class)->transition($order->fresh(), 'shipped', ['tracking_number' => 'POS-TRACK']);
    expect($c['variants'][0]->fresh()->stock_quantity)->toBe(0);
});

it('resolves customer shipping addresses from past orders, account address books, and POS saved addresses without leaking across workspaces', function () {
    $c = posContext();
    posManager($c['user']);
    $other = posContext();
    $this->actingAs($c['user'])->withSession(['active_workspace_id' => $c['workspace']->id]);

    $orderCustomer = Contact::withoutEvents(fn () => Contact::query()->create([
        'workspace_id' => $c['workspace']->id,
        'name' => 'Order Only Buyer',
        'phone' => '+8801700000000',
        'source' => 'manual',
        'opt_in_status' => 'unknown',
    ]));

    Order::query()->create([
        'workspace_id' => $c['workspace']->id,
        'contact_id' => $orderCustomer->id,
        'number' => 'ORD-PAST-100',
        'source' => 'storefront',
        'fulfillment_type' => 'delivery',
        'status' => 'completed',
        'payment_state' => 'paid',
        'currency' => 'USD',
        'subtotal' => '40.00',
        'shipping_amount' => '5.00',
        'total' => '45.00',
        'shipping_address' => [
            'name' => 'Order Only Buyer',
            'phone' => '+8801700000000',
            'line1' => 'House 12, Road 5',
            'line2' => 'Dhanmondi',
            'city' => 'Dhaka',
            'state' => 'Dhaka',
            'postal_code' => '1209',
            'country' => 'bd',
        ],
    ]);

    $accountContact = Contact::withoutEvents(fn () => Contact::query()->create([
        'workspace_id' => $c['workspace']->id,
        'name' => 'Account Buyer',
        'phone' => '+13055550199',
        'source' => 'manual',
        'opt_in_status' => 'unknown',
    ]));
    $customer = Customer::query()->create([
        'workspace_id' => $c['workspace']->id,
        'contact_id' => $accountContact->id,
        'source' => 'storefront',
    ]);
    $accountAddress = CustomerAddress::query()->create([
        'workspace_id' => $c['workspace']->id,
        'customer_id' => $customer->id,
        'label' => 'Warehouse',
        'is_default' => true,
        'address' => [
            'address_line1' => '500 Biscayne Blvd',
            'address_line2' => 'Suite 400',
            'city' => 'Miami',
            'region' => 'FL',
            'zip' => '33132',
            'country' => 'US',
        ],
    ]);

    Order::query()->create([
        'workspace_id' => $other['workspace']->id,
        'contact_id' => $orderCustomer->id,
        'number' => 'ORD-OTHER-WS',
        'source' => 'storefront',
        'fulfillment_type' => 'delivery',
        'status' => 'completed',
        'payment_state' => 'paid',
        'currency' => 'USD',
        'subtotal' => '20.00',
        'shipping_amount' => '0.00',
        'total' => '20.00',
        'shipping_address' => [
            'name' => 'Leaked Address',
            'phone' => '+8801700000000',
            'line1' => '999 Secret Ave',
            'city' => 'Boston',
            'postal_code' => '02108',
            'country' => 'US',
        ],
    ]);

    $orderRes = $this->getJson(route('user.commerce.pos.customers', ['q' => 'Order Only']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonCount(1, 'data.0.addresses')
        ->assertJsonPath('data.0.addresses.0.line1', 'House 12, Road 5')
        ->assertJsonPath('data.0.addresses.0.line2', 'Dhanmondi')
        ->assertJsonPath('data.0.addresses.0.city', 'Dhaka')
        ->assertJsonPath('data.0.addresses.0.postal_code', '1209')
        ->assertJsonPath('data.0.addresses.0.country', 'BD')
        ->assertJsonPath('data.0.addresses.0.is_default', true);
    expect($orderRes->json('data.0.addresses.0.id'))->toStartWith('order-');

    $this->getJson(route('user.commerce.pos.customers', ['q' => 'Account Buyer']))
        ->assertOk()
        ->assertJsonCount(1, 'data.0.addresses')
        ->assertJsonPath('data.0.addresses.0.id', 'account-'.$accountAddress->id)
        ->assertJsonPath('data.0.addresses.0.name', 'Account Buyer')
        ->assertJsonPath('data.0.addresses.0.phone', '+13055550199')
        ->assertJsonPath('data.0.addresses.0.line1', '500 Biscayne Blvd')
        ->assertJsonPath('data.0.addresses.0.line2', 'Suite 400')
        ->assertJsonPath('data.0.addresses.0.city', 'Miami')
        ->assertJsonPath('data.0.addresses.0.state', 'FL')
        ->assertJsonPath('data.0.addresses.0.postal_code', '33132')
        ->assertJsonPath('data.0.addresses.0.country', 'US')
        ->assertJsonPath('data.0.addresses.0.is_default', true);

    $savedPosAddress = $this->postJson(route('user.commerce.pos.customers.addresses.store', $orderCustomer->id), [
        'name' => 'Order Only Buyer',
        'phone' => '+8801700000000',
        'line1' => 'House 12, Road 5',
        'line2' => 'Dhanmondi',
        'city' => 'Dhaka',
        'state' => 'Dhaka',
        'postal_code' => '1209',
        'country' => 'BD',
    ])->assertCreated()->json('data');

    $this->getJson(route('user.commerce.pos.customers', ['q' => 'Order Only']))
        ->assertOk()
        ->assertJsonCount(1, 'data.0.addresses')
        ->assertJsonPath('data.0.addresses.0.id', $savedPosAddress['id'])
        ->assertJsonPath('data.0.addresses.0.is_default', true);
});
