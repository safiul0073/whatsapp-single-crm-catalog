<?php

use App\Models\User;
use App\Modules\Commerce\Jobs\NotifyOrderEvent;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderPayment;
use App\Modules\Commerce\Models\PosHeldSale;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Contacts\Models\Contact;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake([NotifyOrderEvent::class]);
    config(['sanctum.stateful' => ['owner.test'], 'owner.url' => 'https://owner.test']);
    $this->withHeader('Origin', 'https://owner.test');
    $access = Mockery::mock(SubscriptionAccessService::class)->makePartial();
    $access->shouldReceive('canUseServices')->andReturn(true);
    $access->shouldReceive('currentForWorkspace')->andReturn(null);
    app()->instance(SubscriptionAccessService::class, $access);

    $this->owner = User::factory()->create();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'owner_id' => $this->owner->id]);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active', 'owner_id' => User::factory()->create()->id]);
    StoreOrderSetting::forWorkspace($this->store->id)->update(['currency' => 'USD']);
    $this->product = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Counter Shirt', 'slug' => 'counter-shirt', 'sku' => 'CS', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 10, 'wholesale_price' => 6, 'ws_enabled' => true, 'ws_main_moq' => 6, 'ws_color_moq' => 1, 'ws_min_sizes' => 2, 'ws_ratio_multiplier' => 1]);
    $this->color = $this->product->colors()->create(['workspace_id' => $this->store->id, 'name' => 'Red', 'hex_code' => '#FF0000']);
    $this->sizes = collect(['S', 'M'])->map(fn (string $size): ProductVariant => $this->product->variants()->create(['workspace_id' => $this->store->id, 'color_id' => $this->color->id, 'sku' => 'CS-'.$size, 'meta_retailer_id' => 'CS-'.$size, 'size' => $size, 'price' => 10, 'stock_quantity' => 50, 'status' => 'active']));
    $this->url = "/api/v1/owner/workspaces/{$this->store->id}";
    $this->actingAs($this->owner->fresh(), 'web');
});

function counterSale(object $test, array $changes = []): array
{
    return array_replace([
        'submission_reference' => (string) Str::uuid(), 'fulfillment_type' => 'pickup', 'walk_in' => true, 'handover' => true,
        'groups' => [['product_id' => $test->product->id, 'mode' => 'retail', 'variant_id' => $test->sizes[0]->id, 'quantity' => 3]],
    ], $changes);
}

function counterPayment(string $amount, array $changes = []): array
{
    return array_replace(['amount' => $amount, 'currency' => 'USD', 'method' => 'cash', 'reference' => null, 'submission_reference' => (string) Str::uuid()], $changes);
}

function counterStaff(object $test, array $permissions): void
{
    $role = WorkspaceRole::query()->create(['workspace_id' => $test->store->id, 'name' => 'Cashier', 'is_system' => false]);
    foreach ($permissions as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => $test->store->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $member = User::factory()->create();
    $test->store->members()->attach($member, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);
    $test->actingAs($member->fresh(), 'web');
}

it('opens the counter with what it needs and finds products by name and barcode', function (): void {
    $this->getJson("{$this->url}/pos")->assertOk()
        ->assertJsonPath('data.currency', 'USD')->assertJsonPath('data.precision', 2)->assertJsonPath('data.payment_methods.0', ['id' => 'cash', 'name' => 'Cash']);
    $this->getJson("{$this->url}/pos/products?search=counter")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.available', 100);
    $this->getJson("{$this->url}/pos/products?code=CS-M")->assertOk()->assertJsonPath('matched_variant_id', $this->sizes[1]->id);
});

it('prices a mixed cart line by line, with cashier discounts', function (): void {
    $cart = counterSale($this, ['groups' => [
        ['product_id' => $this->product->id, 'mode' => 'retail', 'variant_id' => $this->sizes[0]->id, 'quantity' => 3, 'line_discount' => 2],
        ['product_id' => $this->product->id, 'mode' => 'wholesale', 'color_id' => $this->color->id, 'size_quantities' => ['S' => 3, 'M' => 3]],
    ], 'discount' => ['type' => 'percent', 'value' => 10]]);

    $this->postJson("{$this->url}/pos/preview", $cart)->assertOk()
        ->assertJsonPath('data.lines.0', ['pieces' => 3, 'total' => '30.00'])->assertJsonPath('data.lines.1', ['pieces' => 6, 'total' => '36.00'])
        ->assertJsonPath('data.subtotal', '66.00')->assertJsonPath('data.discount', '8.40')->assertJsonPath('data.total', '57.60');
    $this->postJson("{$this->url}/pos/preview", counterSale($this, ['discount' => ['type' => 'amount', 'value' => 31]]))->assertUnprocessable()->assertJsonValidationErrors('discount');
    expect(Order::query()->count())->toBe(0);
});

it('prices a delivery before the address is complete', function (): void {
    $this->postJson("{$this->url}/pos/preview", counterSale($this, ['fulfillment_type' => 'delivery', 'walk_in' => false, 'handover' => false, 'shipping_address' => ['country' => 'US']]))
        ->assertOk()->assertJsonPath('data.subtotal', '30.00')->assertJsonPath('data.needs_quote', true)->assertJsonPath('data.total', null);
});

it('completes a paid walk-in sale once, takes the stock and gives change', function (): void {
    $sale = counterSale($this, ['payments' => [counterPayment('30', ['tendered_amount' => '50'])]]);

    $id = $this->postJson("{$this->url}/pos/checkout", $sale)->assertCreated()
        ->assertJsonPath('data.total', '30.00')->assertJsonPath('data.paid', '30.00')->assertJsonPath('data.change', '20.00')->assertJsonPath('data.balance_due', '0.00')->json('data.id');
    $this->postJson("{$this->url}/pos/checkout", $sale)->assertCreated()->assertJsonPath('data.id', $id);

    expect(Order::query()->sole()->status)->toBe('completed')->and(OrderPayment::query()->count())->toBe(1)->and($this->sizes[0]->fresh()->stock_quantity)->toBe(47);
    $this->getJson("{$this->url}/orders/{$id}/print")->assertOk()
        ->assertJsonPath('data.groups.0', ['name' => 'Counter Shirt', 'color' => 'Red', 'pieces' => 3, 'total' => '30.00', 'sizes' => [['size' => 'S', 'quantity' => 3]]])
        ->assertJsonPath('data.payments.0.method', 'Cash')->assertJsonPath('data.payments.0.tendered', '50.00')->assertJsonPath('data.payments.0.change', '20.00');
});

it('refuses a walk-in sale that is not fully paid', function (): void {
    $this->postJson("{$this->url}/pos/checkout", counterSale($this, ['payments' => [counterPayment('10')]]))->assertUnprocessable()->assertJsonValidationErrors('customer');
    expect(Order::query()->count())->toBe(0)->and($this->sizes[0]->fresh()->stock_quantity)->toBe(50);
});

it('sells on credit to a customer, then collects the rest and hands over from the order', function (): void {
    $contact = $this->postJson("{$this->url}/pos/customers", ['name' => 'Rina', 'phone' => '+14155550101'])->assertCreated()->json('data.id');
    $id = $this->postJson("{$this->url}/pos/checkout", counterSale($this, ['walk_in' => false, 'handover' => false, 'contact_id' => $contact, 'payments' => [counterPayment('10')]]))
        ->assertCreated()->assertJsonPath('data.balance_due', '20.00')->json('data.id');
    $this->getJson("{$this->url}/pos/customers/{$contact}/balance")->assertOk()->assertJsonPath('data.0', ['currency' => 'USD', 'amount' => '20.00']);

    $this->getJson("{$this->url}/orders/{$id}")->assertOk()->assertJsonPath('data.can.pos_payment', true)->assertJsonPath('data.can.pos_pickup', true)
        ->assertJsonPath('data.payment.methods.0.id', 'cash')->assertJsonPath('data.payment.records.0.method', 'Cash');
    $this->postJson("{$this->url}/orders/{$id}/payments", counterPayment('21'))->assertUnprocessable()->assertJsonValidationErrors('amount');
    $this->postJson("{$this->url}/orders/{$id}/payments", counterPayment('20'))->assertOk()->assertJsonPath('data.payment_state', 'paid')->assertJsonPath('data.can.pos_payment', false);
    $this->postJson("{$this->url}/orders/{$id}/pickup")->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.can.pos_pickup', false);
    expect($this->sizes[0]->fresh()->stock_quantity)->toBe(47);
});

it('leaves payments of other orders to their own workflow', function (): void {
    $order = Order::query()->create(['workspace_id' => $this->store->id, 'number' => 'ORD-1', 'meta_message_id' => 'test:1', 'source' => 'storefront', 'status' => 'awaiting_payment', 'currency' => 'USD', 'subtotal' => 5, 'total' => 5]);
    $this->postJson("{$this->url}/orders/{$order->id}/payments", counterPayment('5'))->assertNotFound();
    $this->postJson("{$this->url}/orders/{$order->id}/pickup")->assertNotFound();
    $this->getJson("{$this->url}/orders/{$order->id}/print")->assertOk()->assertJsonPath('data.balance_due', '5.00');
});

it('holds a sale and gives it back', function (): void {
    $payload = ['lines' => [['key' => 'a', 'mode' => 'retail', 'variant_id' => $this->sizes[0]->id, 'count' => 1]], 'customerType' => 'walk_in'];
    $id = $this->postJson("{$this->url}/pos/held", ['label' => 'Blue jacket lady', 'payload' => $payload])->assertCreated()->json('data.id');
    $foreign = PosHeldSale::query()->create(['workspace_id' => $this->other->id, 'user_id' => $this->owner->id, 'label' => 'Other', 'payload' => $payload]);

    $this->getJson("{$this->url}/pos/held")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.payload.lines.0.count', 1);
    $this->deleteJson("{$this->url}/pos/held/{$foreign->id}")->assertNotFound();
    $this->deleteJson("{$this->url}/pos/held/{$id}")->assertOk();
    expect(PosHeldSale::query()->pluck('id')->all())->toBe([$foreign->id]);
});

it('saves an address for a customer of this store only', function (): void {
    $address = ['name' => 'Rina', 'phone' => '+14155550101', 'line1' => '1 Main St', 'city' => 'Boston', 'country' => 'US'];
    $own = Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Rina', 'phone' => '+14155550101']);
    $foreign = Contact::query()->create(['workspace_id' => $this->other->id, 'name' => 'Not ours', 'phone' => '+14155550102']);

    $this->postJson("{$this->url}/pos/customers/{$own->id}/addresses", $address)->assertCreated()->assertJsonPath('data.city', 'Boston');
    $this->postJson("{$this->url}/pos/customers/{$foreign->id}/addresses", $address)->assertNotFound();
    $this->getJson("{$this->url}/pos/customers/{$foreign->id}/balance")->assertNotFound();
    $this->getJson("{$this->url}/pos/customers?q=rina")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.addresses.0.line1', '1 Main St');
});

it('lets a cashier sell but not discount, see balances or collect later payments', function (): void {
    counterStaff($this, ['workspace.view', 'commerce.pos.use', 'commerce.orders.view']);
    $contact = Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Rina', 'phone' => '+14155550101']);

    $this->postJson("{$this->url}/pos/preview", counterSale($this, ['discount' => ['type' => 'amount', 'value' => 1]]))->assertUnprocessable()->assertJsonValidationErrors('discount');
    $this->getJson("{$this->url}/pos/customers/{$contact->id}/balance")->assertForbidden();
    $id = $this->postJson("{$this->url}/pos/checkout", counterSale($this, ['walk_in' => false, 'handover' => false, 'contact_id' => $contact->id]))->assertCreated()->json('data.id');
    $this->postJson("{$this->url}/orders/{$id}/payments", counterPayment('30'))->assertForbidden();
    $this->postJson("{$this->url}/orders/{$id}/pickup")->assertForbidden();
    $this->getJson("{$this->url}/orders/{$id}")->assertOk()->assertJsonPath('data.can.pos_payment', false);
});

it('keeps the counter closed to staff without the permission', function (): void {
    counterStaff($this, ['workspace.view', 'commerce.orders.view']);
    foreach (['pos', 'pos/products', 'pos/customers', 'pos/held'] as $path) {
        $this->getJson("{$this->url}/{$path}")->assertForbidden();
    }
    $this->postJson("{$this->url}/pos/checkout", counterSale($this))->assertForbidden();
});
