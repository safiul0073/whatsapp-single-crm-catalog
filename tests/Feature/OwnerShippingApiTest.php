<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use App\Modules\Shipping\Models\CarrierAccount;
use App\Modules\Shipping\Models\Shipment;
use App\Modules\Shipping\Models\ShippingAgent;
use App\Modules\Shipping\Models\ShippingInvoice;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingQuote;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingZone;
use App\Modules\Shipping\Services\ShipmentService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('local');
    Queue::fake();
    Http::preventStrayRequests();
    config(['sanctum.stateful' => ['owner.test']]);
    $this->withHeader('Origin', 'https://owner.test');
    $access = Mockery::mock(SubscriptionAccessService::class)->makePartial();
    $access->shouldReceive('canUseServices')->andReturn(true);
    $access->shouldReceive('assertActiveForUse')->andReturnNull();
    $access->shouldReceive('currentForWorkspace')->andReturn(null);
    app()->instance(SubscriptionAccessService::class, $access);

    $this->owner = User::factory()->create();
    // The classic panel opens the first store, so the one in the address is the second on purpose.
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active', 'owner_id' => $this->owner->id]);
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'owner_id' => $this->owner->id]);
    StoreOrderSetting::forWorkspace($this->store->id)->update(['currency' => 'USD']);
    $this->url = "/api/v1/owner/workspaces/{$this->store->id}/shipping";
    $this->order = ownerShippingOrder($this->store, 'ORD-1');
    $this->actingAs($this->owner->fresh(), 'web');
});

function ownerShippingOrder(Workspace $store, string $number): Order
{
    return Order::query()->create([
        'workspace_id' => $store->id, 'number' => $number, 'provider_message_id' => fake()->uuid(), 'status' => 'paid', 'currency' => 'USD', 'subtotal' => '500.0000', 'total' => '500.0000',
        'shipping_address' => ['name' => 'Jane Buyer', 'phone' => '+12025550147', 'line1' => '1 Main St', 'city' => 'Austin', 'state' => 'TX', 'postal_code' => '73301', 'country' => 'US'],
    ]);
}

function ownerShippingStaff(Workspace $store, array $permissions): User
{
    $role = WorkspaceRole::query()->create(['workspace_id' => $store->id, 'name' => 'Role '.fake()->unique()->word(), 'is_system' => false]);
    foreach ($permissions as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => $store->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $member = User::factory()->create();
    $store->members()->attach($member, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);

    return $member->fresh();
}

it('takes a parcel from an order to an approved price, a bill and a report', function (): void {
    $this->getJson("{$this->url}/shipments/create")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', 'ORD-1')->assertJsonPath('data.0.shipments', 0);
    $id = $this->postJson("{$this->url}/shipments", ['order_id' => $this->order->id])->assertOk()->json('data.id');
    expect(Shipment::query()->findOrFail($id)->workspace_id)->toBe($this->store->id);

    $this->getJson("{$this->url}/shipments/{$id}")->assertOk()
        ->assertJsonPath('data.recipient_name', 'Jane Buyer')->assertJsonPath('data.address_complete', true)
        ->assertJsonPath('data.is_approved', false)->assertJsonPath('data.weight', null)->assertJsonPath('data.can.approve', true);

    $this->putJson("{$this->url}/shipments/{$id}/cartons", ['cartons' => [['quantity' => 2, 'actual_weight_kg' => '4', 'length_cm' => 40, 'width_cm' => 30, 'height_cm' => 30]]])->assertOk();
    $this->getJson("{$this->url}/shipments/{$id}")->assertJsonPath('data.weight.packages', 2)->assertJsonPath('data.cartons.0.actual_weight_kg', '4');

    $quote = ['provider' => 'carrier:ups', 'base_rate' => '90', 'currency' => 'USD', 'remote_status' => 'unknown', 'charges' => ['fuel' => '10']];
    $this->postJson("{$this->url}/shipments/{$id}/quotes", [...$quote, 'provider' => 'nobody'])->assertUnprocessable()->assertJsonValidationErrors('provider');
    $this->postJson("{$this->url}/shipments/{$id}/quotes", $quote)->assertOk();
    $quoteId = $this->getJson("{$this->url}/shipments/{$id}")->assertJsonPath('data.quotes.0.total', '100.00')->assertJsonPath('data.quotes.0.is_lowest', true)->assertJsonPath('data.quotes.0.charges.0.label', 'Fuel')->json('data.quotes.0.id');

    $this->postJson("{$this->url}/shipments/{$id}/quotes/{$quoteId}/approve")->assertUnprocessable();
    $this->putJson("{$this->url}/quotes/{$quoteId}/status", ['status' => 'verified'])->assertOk();
    $this->getJson("{$this->url}/comparison")->assertOk()->assertJsonPath('data.0.lowest.amount', '100.00')->assertJsonPath('data.0.lowest.is_confirmed', true);
    $this->postJson("{$this->url}/shipments/{$id}/quotes/{$quoteId}/approve")->assertOk();

    $this->putJson("{$this->url}/shipments/{$id}/booking", ['tracking_number' => '1Z999', 'status' => 'booked'])->assertOk();
    $this->getJson("{$this->url}/shipments?search=1Z999")->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'booked')->assertJsonPath('data.0.cost', '100.00');

    // A bill over the approved price is saved, and the answer says it needs a look.
    $this->putJson("{$this->url}/shipments/{$id}/billing", ['billed_amount' => '150', 'billed_currency' => 'USD', 'payment_status' => 'unpaid'])
        ->assertOk()->assertJsonPath('data.warning', fn (?string $warning): bool => str_contains((string) $warning, 'Billed amount saved'));
    $this->getJson("{$this->url}/billing?filter=review")->assertOk()->assertJsonPath('data.0.variance', '50.00')->assertJsonPath('data.0.needs_review', true);
    $this->putJson("{$this->url}/shipments/{$id}/review", ['note' => 'Fine'])->assertOk()->assertJsonPath('data.warning', null);
    $this->getJson("{$this->url}/shipments/{$id}")->assertJsonPath('data.needs_review', false)->assertJsonPath('data.billing.final', '150.00');

    $this->getJson("{$this->url}/overview")->assertOk()->assertJsonPath('data.counts.moving', 1)->assertJsonPath('data.counts.unpaid', 1);
    $this->putJson("{$this->url}/orders/{$this->order->id}/other-costs", ['other_costs' => '5'])->assertOk();
    $this->getJson("{$this->url}/reports?period=monthly")->assertOk()
        ->assertJsonPath('data.totals.actual', '150.00')->assertJsonPath('data.totals.difference', '50.00')->assertJsonPath('data.orders.0.other_costs', '5.00')->assertJsonCount(1, 'data.periods');
    $this->getJson("{$this->url}/audit")->assertOk()->assertJsonPath('meta.total', fn (int $total): bool => $total > 3);
});

it('keeps documents private and lets the owner download and remove them', function (): void {
    $shipment = app(ShipmentService::class)->create($this->order);
    $this->post("{$this->url}/shipments/{$shipment->id}/documents", ['type' => 'label', 'file' => UploadedFile::fake()->create('label.exe', 5)], ['Accept' => 'application/json'])->assertUnprocessable();
    $this->post("{$this->url}/shipments/{$shipment->id}/documents", ['type' => 'label', 'file' => UploadedFile::fake()->image('label.png')], ['Accept' => 'application/json'])->assertOk();
    $document = $this->getJson("{$this->url}/shipments/{$shipment->id}")->assertJsonMissingPath('data.documents.0.file_path')->json('data.documents.0');
    $this->get("{$this->url}/documents/{$document['id']}")->assertOk()->assertDownload('label.png');
    $this->deleteJson("{$this->url}/documents/{$document['id']}")->assertOk();
    $this->getJson("{$this->url}/documents/{$document['id']}")->assertNotFound();
});

it('keeps agents, their price lists, bills, payments and statement together', function (): void {
    $agent = ['name' => 'Dhaka Cargo', 'currency' => 'usd', 'exchange_rate' => '1', 'fuel_surcharge_percent' => '5', 'other_fee' => '2', 'dim_divisor' => 5000, 'weight_rounding_step' => '0.5', 'payment_status' => 'clear', 'is_active' => true];
    $id = $this->postJson("{$this->url}/agents", $agent)->assertOk()->json('data.id');
    $this->putJson("{$this->url}/agents/{$id}", [...$agent, 'name' => 'Dhaka Air Cargo'])->assertOk();

    $this->postJson("{$this->url}/agents/{$id}/charts", ['name' => 'Winter', 'currency' => 'USD'])->assertOk();
    $chart = $this->getJson("{$this->url}/agents/{$id}")->assertOk()->assertJsonPath('data.name', 'Dhaka Air Cargo')->assertJsonPath('data.charts.0.status', 'pending_review')->json('data.charts.0.id');
    $this->putJson("{$this->url}/charts/{$chart}/status", ['status' => 'active'])->assertUnprocessable();
    $this->postJson("{$this->url}/charts/{$chart}/rows", ['country_code' => 'us', 'min_weight_kg' => '0', 'max_weight_kg' => '20', 'price' => '45', 'price_per_kg' => '3'])->assertOk();
    $this->putJson("{$this->url}/charts/{$chart}/status", ['status' => 'active'])->assertOk();
    $this->getJson("{$this->url}/agents")->assertJsonPath('data.0.active_charts', 1)->assertJsonPath('data.0.fuel_surcharge_percent', '5');

    $this->getJson("{$this->url}/invoices/create")->assertOk()->assertJsonPath('data.providers.0.value', "agent:{$id}");
    $invoice = $this->postJson("{$this->url}/invoices", ['provider' => "agent:{$id}", 'invoice_number' => 'INV-9', 'currency' => 'USD', 'stated_total' => '120', 'invoice_date' => now()->toDateString()])->assertOk()->json('data.id');
    $this->postJson("{$this->url}/invoices/{$invoice}/lines", ['tracking_number' => 'NOPE', 'base_amount' => '120'])->assertOk()->assertJsonPath('data.warning', fn (?string $text): bool => str_contains((string) $text, '1 without a shipment'));
    $line = $this->getJson("{$this->url}/invoices/{$invoice}")->assertOk()->assertJsonPath('data.lines.0.match_status', 'unmatched')->assertJsonPath('data.outstanding', '120.00')->json('data.lines.0.id');
    $this->putJson("{$this->url}/invoice-lines/{$line}", ['action' => 'ignore'])->assertOk();

    $payment = ['provider' => "agent:{$id}", 'shipping_invoice_id' => $invoice, 'amount' => '500', 'currency' => 'USD', 'paid_on' => now()->subDay()->toDateString(), 'method' => 'bank'];
    $this->postJson("{$this->url}/payments", $payment)->assertUnprocessable()->assertJsonValidationErrors('amount');
    $this->postJson("{$this->url}/payments", [...$payment, 'amount' => '70'])->assertOk();
    $this->getJson("{$this->url}/payments")->assertOk()->assertJsonPath('meta.balances.0.balance', '50.00')->assertJsonPath('data.0.invoice.number', 'INV-9');
    $this->getJson("{$this->url}/agents/{$id}/statement")->assertOk()->assertJsonPath('data.closing', '50.00')->assertJsonCount(2, 'data.entries');
    $this->getJson("{$this->url}/invoices?filter=unpaid")->assertJsonCount(1, 'data');
});

it('never shows courier keys, only which are saved', function (): void {
    $account = ['name' => 'UPS main', 'carrier' => 'ups', 'account_number' => 'A1', 'environment' => 'sandbox', 'dim_divisor' => 5000, 'weight_rounding_step' => '0.5', 'is_active' => true, 'credentials' => ['client_id' => 'secret-id', 'client_secret' => 'secret-key']];
    $this->postJson("{$this->url}/carriers", $account)->assertOk()->assertDontSee('secret-');
    $id = $this->getJson("{$this->url}/carriers")->assertOk()->assertDontSee('secret-')
        ->assertJsonPath('data.0.saved_credentials', ['client_id', 'client_secret'])->assertJsonPath('data.0.rate_gaps', ['ship-from address'])->json('data.0.id');

    $this->putJson("{$this->url}/carriers/{$id}", [...$account, 'name' => 'UPS', 'credentials' => ['client_id' => '', 'client_secret' => '']])->assertOk();
    expect(CarrierAccount::query()->find($id)->credentials)->toBe(['client_id' => 'secret-id', 'client_secret' => 'secret-key']);
    $this->putJson("{$this->url}/carriers/{$id}", [...$account, 'credentials' => [], 'clear_credentials' => true])->assertOk();
    $this->postJson("{$this->url}/carriers/{$id}/test")->assertUnprocessable()->assertJsonPath('message', fn (string $text): bool => str_contains($text, 'client id'));
    $this->deleteJson("{$this->url}/carriers/{$id}")->assertOk();
});

it('sets the zones, methods and rates shoppers pay', function (): void {
    StoreOrderSetting::forWorkspace($this->store->id)->update(['currency' => 'BDT']);
    $foreign = ShippingMethod::query()->create(['workspace_id' => $this->other->id, 'name' => 'Theirs', 'code' => 'theirs', 'type' => 'manual', 'is_active' => true]);
    $this->postJson("{$this->url}/methods", ['name' => 'Express', 'is_active' => true, 'estimated_delivery_min_days' => 2, 'estimated_delivery_max_days' => 5])->assertOk();
    $method = $this->getJson("{$this->url}/methods")->assertOk()->assertJsonCount(1, 'data')->json('data.0.id');

    $this->postJson("{$this->url}/zones", ['name' => 'Europe', 'countries' => ['ZZ']])->assertUnprocessable();
    $this->postJson("{$this->url}/zones", ['name' => 'Europe', 'countries' => ['DE', 'FR']])->assertOk();
    $zone = $this->getJson("{$this->url}/zones")->assertOk()->assertJsonPath('data.0.countries', ['DE', 'FR'])->json('data.0.id');

    $rate = ['shipping_method_id' => $method, 'min_weight_kg' => '0', 'max_weight_kg' => '1', 'price' => '900'];
    $this->postJson("{$this->url}/zones/{$zone}/rates", [...$rate, 'shipping_method_id' => $foreign->id])->assertUnprocessable()->assertJsonValidationErrors('shipping_method_id');
    $this->postJson("{$this->url}/zones/{$zone}/rates", [...$rate, 'is_sample' => true])->assertOk();
    $saved = ShippingRate::query()->sole();
    expect($saved->workspace_id)->toBe($this->store->id)->and($saved->currency)->toBe('BDT')->and($saved->is_sample)->toBeTrue();
    $this->postJson("{$this->url}/zones/{$zone}/rates/use-at-checkout")->assertOk();
    $saved->update(['currency' => 'USD']);
    $this->putJson("{$this->url}/rates/{$saved->id}", [...$rate, 'price' => '950'])->assertOk();
    expect($saved->fresh()->currency)->toBe('BDT');
    $this->getJson("{$this->url}/zones/{$zone}")->assertOk()->assertJsonPath('data.rates.0.price', '950.00')->assertJsonPath('data.rates.0.is_sample', false)->assertJsonPath('data.methods.0.name', 'Express');
    $this->putJson("{$this->url}/zones/{$zone}", ['name' => 'Europe', 'countries' => ['DE'], 'is_active' => false, 'extra_charge' => '10'])->assertOk();
    expect(ShippingZone::query()->find($zone))->is_active->toBeFalse();

    $this->putJson("{$this->url}/settings", ['default_packaging_weight_kg' => '0.25', 'is_packaging_weight_enabled' => true, 'usa_fallback' => true])->assertOk();
    $this->getJson("{$this->url}/settings")->assertJsonPath('data', ['default_packaging_weight_kg' => '0.25', 'is_packaging_weight_enabled' => true, 'usa_fallback' => true]);
    expect(data_get($this->other->fresh()->settings, 'shipping.usa_fallback'))->toBeNull();
    $this->getJson("{$this->url}/rate-sheets")->assertOk()->assertJsonPath('data.real_rates', 1)->assertJsonPath('data.currency', 'BDT');
    $this->deleteJson("{$this->url}/rates/{$saved->id}")->assertOk();
    $this->deleteJson("{$this->url}/zones/{$zone}")->assertOk();
});

it('compares parcel weights and checks remote areas', function (): void {
    $this->postJson("{$this->url}/calculator", ['cartons' => [['quantity' => 1, 'actual_weight_kg' => 2, 'length_cm' => 50, 'width_cm' => 40, 'height_cm' => 30]]])->assertOk()
        ->assertJsonPath('data.0.billable_weight_kg', 12)->assertJsonPath('data.0.flags.0', 'Dimensional weight applies');
    $this->postJson("{$this->url}/remote-areas", ['provider' => 'carrier:ups', 'country_code' => 'us', 'postal_from' => '997', 'status' => 'remote', 'fee' => '25', 'currency' => 'usd', 'confirmed' => true])->assertOk();
    $this->getJson("{$this->url}/remote-areas?country=us&postal_code=99701")->assertOk()->assertJsonPath('meta.results.0.status', 'remote')->assertJsonPath('meta.results.0.fee', '25.00')->assertJsonPath('data.0.confirmed', true);
});

it('saves what products cost', function (): void {
    $product = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Polo', 'slug' => 'polo', 'status' => 'active']);
    $variant = ProductVariant::query()->create(['workspace_id' => $this->store->id, 'product_id' => $product->id, 'sku' => 'POLO-M', 'meta_retailer_id' => 'polo-m', 'price' => '20', 'currency' => 'USD', 'attributes' => ['size' => 'M']]);
    $this->getJson("{$this->url}/product-costs?missing=1")->assertOk()->assertJsonPath('data.0.sku', 'POLO-M')->assertJsonPath('data.0.cost', null);
    $this->putJson("{$this->url}/product-costs", ['costs' => [$variant->id => '7.5']])->assertOk();
    $this->getJson("{$this->url}/product-costs?missing=1")->assertJsonCount(0, 'data');
    $this->getJson("{$this->url}/product-costs?search=polo")->assertJsonPath('data.0.cost', '7.5');
});

it('keeps other stores out and hides money from people who may not see it', function (): void {
    $theirs = app(ShipmentService::class)->create(ownerShippingOrder($this->other, 'ORD-2'));
    $this->getJson("{$this->url}/shipments/{$theirs->id}")->assertNotFound();
    $this->putJson("{$this->url}/shipments/{$theirs->id}/status", ['status' => 'cancelled'])->assertNotFound();
    $this->postJson("{$this->url}/shipments", ['order_id' => $theirs->order_id])->assertNotFound();

    $agent = ShippingAgent::query()->create(['workspace_id' => $this->store->id, 'name' => 'Private Agent', 'carrier' => 'ups', 'currency' => 'USD']);
    $shipment = app(ShipmentService::class)->create($this->order);
    $quote = ShippingQuote::query()->create(['workspace_id' => $this->store->id, 'shipping_shipment_id' => $shipment->id, 'shipping_agent_id' => $agent->id, 'carrier' => 'ups', 'source' => 'manual_whatsapp', 'base_rate' => '77', 'total' => '77', 'total_store' => '77', 'currency' => 'USD', 'exchange_rate' => '1', 'status' => 'approved', 'remote_status' => 'unknown']);
    $shipment->forceFill(['shipping_agent_id' => $agent->id, 'carrier' => 'ups', 'approved_quote_id' => $quote->id, 'approved_cost' => '77', 'status' => 'approved'])->save();
    ShippingInvoice::query()->create(['workspace_id' => $this->store->id, 'shipping_agent_id' => $agent->id, 'invoice_number' => 'X', 'currency' => 'USD', 'status' => 'draft', 'payment_status' => 'unpaid']);

    $this->actingAs(ownerShippingStaff($this->store, ['shipping.shipments.view']), 'web');
    $this->getJson("{$this->url}/shipments/{$shipment->id}")->assertOk()->assertDontSee('Private Agent')->assertDontSee('77.00')
        ->assertJsonPath('data.provider', 'UPS')->assertJsonPath('data.quotes', [])->assertJsonPath('data.billing', null)->assertJsonPath('data.providers', []);
    $this->getJson("{$this->url}/shipments")->assertDontSee('Private Agent')->assertDontSee('77.00');
    $this->getJson("{$this->url}/remote-areas?country=US&postal_code=1")->assertDontSee('Private Agent');
    foreach (['comparison', 'invoices', 'payments', 'billing', 'reports', 'audit', 'carriers', 'zones', 'agents', 'product-costs'] as $page) {
        $this->getJson("{$this->url}/{$page}")->assertForbidden();
    }
    $this->putJson("{$this->url}/shipments/{$shipment->id}/status", ['status' => 'cancelled'])->assertForbidden();
});

it('filters shipments by the groups the overview counts', function (): void {
    foreach (['pending', 'quoted', 'booked', 'out_for_delivery', 'closed'] as $index => $status) {
        Shipment::query()->create(['workspace_id' => $this->store->id, 'order_id' => $this->order->id, 'reference' => "GROUP-{$index}", 'status' => $status, 'currency' => 'BDT']);
    }
    $counts = $this->getJson("{$this->url}/overview")->assertOk()->json('data.counts');

    foreach (['new' => 'pending', 'moving' => 'moving', 'done' => 'delivered'] as $group => $count) {
        $this->getJson("{$this->url}/shipments?status={$group}")->assertOk()->assertJsonPath('meta.total', $counts[$count]);
    }
    expect($counts)->toMatchArray(['pending' => 2, 'moving' => 2, 'delivered' => 1]);
});
