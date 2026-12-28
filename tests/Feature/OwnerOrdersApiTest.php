<?php

use App\Models\User;
use App\Modules\Commerce\Jobs\NotifyOrderEvent;
use App\Modules\Commerce\Jobs\SendPackingSlipWhatsApp;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderInvoiceWhatsAppService;
use App\Modules\Commerce\Services\OrderMessageService;
use App\Modules\Commerce\Services\OrderWorkflowService;
use App\Modules\Commerce\Services\UnifiedOrderService;
use App\Modules\Commerce\Storefront\Models\OrderEditRequest;
use App\Modules\Contacts\Models\Contact;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake([NotifyOrderEvent::class, SendPackingSlipWhatsApp::class]);
    config(['sanctum.stateful' => ['owner.test'], 'owner.url' => 'https://owner.test']);
    $this->withHeader('Origin', 'https://owner.test');
    $access = Mockery::mock(SubscriptionAccessService::class)->makePartial();
    $access->shouldReceive('canUseServices')->andReturn(true);
    $access->shouldReceive('currentForWorkspace')->andReturn(null);
    app()->instance(SubscriptionAccessService::class, $access);

    $this->owner = User::factory()->create();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'owner_id' => $this->owner->id]);
    StoreOrderSetting::forWorkspace($this->store->id)->update(['currency' => 'USD']);
    $this->product = Product::query()->create([
        'workspace_id' => $this->store->id, 'name' => 'Classic Polo', 'slug' => 'classic-polo', 'sku' => 'POLO', 'status' => 'active', 'visibility' => 'published',
        'selling_mode' => 'both', 'single_piece_price' => 25, 'wholesale_price' => 15, 'ws_enabled' => true,
    ]);
    $this->color = $this->product->colors()->create(['workspace_id' => $this->store->id, 'name' => 'Navy']);
    $this->variant = $this->product->variants()->create([
        'workspace_id' => $this->store->id, 'color_id' => $this->color->id, 'sku' => 'POLO-M', 'meta_retailer_id' => 'POLO-M', 'size' => 'M', 'price' => 25, 'stock_quantity' => 50, 'status' => 'active',
    ]);
    $this->url = "/api/v1/owner/workspaces/{$this->store->id}/orders";
    $this->actingAs($this->owner->fresh(), 'web');
});

function ownerOrder(Workspace $store, int $productId, int $variantId, array $extra = []): Order
{
    return app(UnifiedOrderService::class)->create($store, array_replace_recursive([
        'submission_reference' => (string) Str::uuid(),
        'source' => 'manual',
        'customer' => ['name' => 'Amina Khan', 'phone' => '+15550001111', 'email' => 'amina@example.com'],
        'shipping_address' => ['name' => 'Amina Khan', 'phone' => '+15550001111', 'line1' => '1 Main St', 'city' => 'Austin', 'country' => 'US'],
        'groups' => [['product_id' => $productId, 'mode' => 'retail', 'variant_id' => $variantId, 'quantity' => 2]],
    ], $extra));
}

function pricedOwnerOrder(Workspace $store, int $productId, int $variantId, string $status = 'awaiting_payment'): Order
{
    $order = ownerOrder($store, $productId, $variantId);
    app(OrderWorkflowService::class)->quote($order, ['shipping_address' => $order->shipping_address, 'shipping_amount' => '10']);
    foreach (array_slice(['paid', 'processing'], 0, ['awaiting_payment' => 0, 'paid' => 1, 'processing' => 2][$status]) as $step) {
        app(OrderWorkflowService::class)->transition($order->fresh(), $step);
    }

    return $order->fresh();
}

function ownerOrderStaff(Workspace $store, array $permissions): User
{
    $role = WorkspaceRole::query()->create(['workspace_id' => $store->id, 'name' => 'Role '.Str::random(6), 'is_system' => false]);
    foreach ($permissions as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => $store->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $member = User::factory()->create();
    $store->members()->attach($member, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);

    return $member->fresh();
}

it('lists orders with tab counts, filters and what each order allows', function (): void {
    $waiting = pricedOwnerOrder($this->store, $this->product->id, $this->variant->id);
    $paid = pricedOwnerOrder($this->store, $this->product->id, $this->variant->id, 'paid');

    $this->getJson($this->url)->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $paid->id)->assertJsonPath('data.0.total', '60.00')->assertJsonPath('data.0.customer.name', 'Amina Khan')
        ->assertJsonPath('data.0.pieces', 2)->assertJsonPath('data.0.can', ['mark_paid' => false, 'cancel_unpaid' => true])
        ->assertJsonPath('data.1.can', ['mark_paid' => true, 'cancel_unpaid' => false])
        ->assertJsonPath('meta.all', 2)->assertJsonPath('meta.counts.paid', 1)->assertJsonPath('meta.can.delete', true);
    $this->getJson($this->url.'?status=awaiting_payment')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $waiting->id);
    $this->getJson($this->url.'?payment_state=paid')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $paid->id);
    $this->getJson($this->url.'?search='.$waiting->number)->assertJsonCount(1, 'data');
    $this->getJson($this->url.'?search=Amina')->assertJsonCount(2, 'data');
    $this->getJson($this->url.'?from='.now()->addDays(3)->toDateString())->assertJsonCount(0, 'data');
    $this->getJson($this->url.'?from=yesterday')->assertUnprocessable();
});

it('hides names, money and payment details a role does not include', function (): void {
    $order = pricedOwnerOrder($this->store, $this->product->id, $this->variant->id);
    $order->update(['payment_evidence' => ['transaction_id' => 'SECRET-TX', 'receipts' => [['path' => 'commerce-receipts/private-name.png']]], 'provider_payload' => ['token' => 'SECRET-PAYLOAD']]);
    $this->actingAs(ownerOrderStaff($this->store, ['commerce.orders.view', 'commerce.orders.update']), 'web');

    $list = $this->getJson($this->url)->assertOk()->assertJsonPath('data.0.customer', null)->assertJsonPath('data.0.total', null)->assertJsonPath('data.0.payment_state', null)->assertJsonPath('meta.can.delete', false);
    $page = $this->getJson("{$this->url}/{$order->id}")->assertOk()
        ->assertJsonPath('data.customer', null)->assertJsonPath('data.summary', null)->assertJsonPath('data.payment', null)->assertJsonPath('data.items.0.unit_price', null)
        ->assertJsonPath('data.delivery.name', null)->assertJsonPath('data.delivery.address.city', 'Austin')->assertJsonPath('data.can.delete', false);
    foreach (['Amina', '+15550001111', 'SECRET', '60.00'] as $hidden) {
        expect($list->getContent())->not->toContain($hidden)->and($page->getContent())->not->toContain($hidden);
    }
    $this->getJson($this->url.'?search=Amina')->assertJsonCount(0, 'data');

    $this->actingAs($this->owner->fresh(), 'web');
    $full = $this->getJson("{$this->url}/{$order->id}")->assertOk()->assertJsonPath('data.payment.evidence.transaction_id', 'SECRET-TX')->getContent();
    expect($full)->not->toContain('SECRET-PAYLOAD')->not->toContain('private-name')->not->toContain('payload_hash')->not->toContain('submission_reference');
});

it('keeps every order action behind its own permission', function (): void {
    $order = pricedOwnerOrder($this->store, $this->product->id, $this->variant->id);
    $this->actingAs(ownerOrderStaff($this->store, ['commerce.orders.view']), 'web');
    $one = "{$this->url}/{$order->id}";

    $this->getJson($one)->assertOk()->assertJsonPath('data.next', [])->assertJsonPath('data.message', null)->assertJsonPath('data.can.edit', false);
    foreach ([
        ['putJson', "$one/status", ['status' => 'paid']], ['putJson', "$one/quote", []], ['putJson', "$one/hold", ['hours' => 1]], ['putJson', "$one/shipment", []],
        ['putJson', "$one/customer", ['name' => 'X']], ['postJson', "$one/payment-evidence", []], ['getJson', "$one/receipt", []], ['postJson', "$one/message", []],
        ['postJson', "$one/boxes", []], ['postJson', "$one/invoice/send", []], ['postJson', "$one/packing-slip/share", []], ['getJson', "$one/edit", []],
        ['putJson', "$one/items", []], ['deleteJson', $one, []], ['postJson', "$one/chat", []], ['postJson', $this->url, []], ['getJson', "{$this->url}/products", []],
        ['getJson', "{$this->url}/contacts", []], ['putJson', "{$this->url}/bulk-status", []], ['deleteJson', $this->url, ['ids' => [$order->id]]],
    ] as [$method, $url, $data]) {
        $response = $method === 'getJson' ? $this->getJson($url) : $this->{$method}($url, $data);
        expect($response->status())->toBe(403, "$method $url");
    }
    expect($order->fresh()->status)->toBe('awaiting_payment');
});

it('answers not found for an order of another store', function (): void {
    $other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active', 'owner_id' => User::factory()->create()->id]);
    $order = pricedOwnerOrder($this->store, $this->product->id, $this->variant->id);
    $order->forceFill(['workspace_id' => $other->id])->save();

    $this->getJson("{$this->url}/{$order->id}")->assertNotFound();
    $this->putJson("{$this->url}/{$order->id}/status", ['status' => 'paid'])->assertNotFound();
    $this->putJson("{$this->url}/{$order->id}/quote", [])->assertNotFound();
    $this->deleteJson("{$this->url}/{$order->id}")->assertNotFound();
    $this->putJson("{$this->url}/bulk-status", ['ids' => [$order->id], 'status' => 'cancelled'])->assertNotFound();
    $this->postJson("{$this->url}/packing-slips/share", ['order_ids' => [$order->id], 'extra_phone' => '+8801711223344'])->assertNotFound();
    Queue::assertNotPushed(SendPackingSlipWhatsApp::class);
    expect($order->fresh()->status)->toBe('awaiting_payment');
});

it('takes an order from quote to delivered and says what each step still needs', function (): void {
    $order = ownerOrder($this->store, $this->product->id, $this->variant->id);
    $one = "{$this->url}/{$order->id}";

    $this->getJson($one)->assertJsonPath('data.needs_quote', true)->assertJsonPath('data.can.quote', true)->assertJsonPath('data.summary.shipping', null);
    $this->putJson("$one/quote", ['shipping_amount' => '12.50'])->assertOk()->assertJsonPath('data.status', 'awaiting_payment')->assertJsonPath('data.summary.total', '62.50')->assertJsonPath('data.can.hold', true);
    $this->putJson("$one/hold", ['hours' => 5])->assertOk();
    $this->putJson("$one/status", ['status' => 'shipped'])->assertUnprocessable();
    $this->putJson("$one/status", ['status' => 'paid'])->assertOk()->assertJsonPath('data.payment_state', 'paid')->assertJsonPath('data.can.add_box', true)->assertJsonPath('data.can.cancel_unpaid', true);
    $packing = $this->putJson("$one/status", ['status' => 'processing'])->assertOk()->json('data');
    expect(collect($packing['next'])->firstWhere('status', 'packed')['blocked'])->toBe('Pack every piece first.');

    $boxed = $this->postJson("$one/boxes", ['quantities' => [$packing['items'][0]['id'] => 2]])->assertOk()->assertJsonPath('data.items.0.loose', 0)->json('data');
    $box = last($boxed['boxes']);
    expect($box['pieces'])->toBe(2);
    $this->putJson("$one/boxes/{$box['id']}/packed", ['packed' => true])->assertOk();
    $ready = $this->putJson("$one/boxes/packed-all")->assertOk()->json('data');
    if ($ready['status'] !== 'packed') {
        $this->putJson("$one/status", ['status' => 'packed'])->assertOk();
    }
    $this->putJson("$one/status", ['status' => 'shipped'])->assertUnprocessable()->assertJsonValidationErrors('tracking_number');
    $this->putJson("$one/status", ['status' => 'shipped', 'carrier' => 'DHL', 'tracking_number' => 'DH-1'])->assertOk()->assertJsonPath('data.shipment.tracking_number', 'DH-1')->assertJsonPath('data.can.shipment', true);
    $this->putJson("$one/shipment", ['carrier' => 'FedEx', 'tracking_number' => 'FX-9'])->assertOk()->assertJsonPath('data.shipment.carrier', 'FedEx');
    $this->putJson("$one/status", ['status' => 'completed'])->assertOk()->assertJsonPath('data.next', []);
    expect($this->variant->fresh()->stock_quantity)->toBe(48);
});

it('offers exactly the steps the workflow accepts', function (): void {
    $order = pricedOwnerOrder($this->store, $this->product->id, $this->variant->id);
    $statuses = ['requested', 'needs_details', 'quoted', 'awaiting_payment', 'payment_declined', 'paid', 'processing', 'packed', 'shipped', 'completed', 'cancelled'];
    foreach (['awaiting_payment', 'paid', 'processing'] as $stage) {
        $order->refresh();
        if ($order->status !== $stage) {
            app(OrderWorkflowService::class)->transition($order, $stage);
            $order->refresh();
        }
        $offered = collect(app(OrderWorkflowService::class)->nextSteps($order))->whereNull('blocked')->pluck('status')->sort()->values()->all();
        $accepted = collect($statuses)->reject(fn (string $status): bool => $status === $order->status)->filter(function (string $status) use ($order): bool {
            DB::beginTransaction();
            try {
                app(OrderWorkflowService::class)->transition($order->fresh(), $status, ['tracking_number' => 'T']);

                return true;
            } catch (Throwable) {
                return false;
            } finally {
                DB::rollBack();
            }
        })->sort()->values()->all();
        expect($offered)->toBe($accepted, $stage);
    }
});

it('cancels a paid order when the money never arrived and reopens it', function (): void {
    Storage::fake('public');
    $order = pricedOwnerOrder($this->store, $this->product->id, $this->variant->id, 'paid');
    $one = "{$this->url}/{$order->id}";

    $this->putJson("$one/status", ['status' => 'cancelled', 'cancel_kind' => 'payment_not_received'])->assertUnprocessable()->assertJsonValidationErrors('cancel_reason');
    $this->post("$one/status", ['_method' => 'PUT', 'status' => 'cancelled', 'cancel_kind' => 'payment_not_received', 'cancel_reason' => 'Not in our account.', 'cancel_proof' => UploadedFile::fake()->image('proof.png')], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.cancellation.reason', 'Not in our account.')->assertJsonPath('data.next.0.status', 'paid')->assertJsonPath('data.next.1.status', 'awaiting_payment');
    expect($this->variant->fresh()->stock_quantity)->toBe(50);
    $this->putJson("$one/status", ['status' => 'paid'])->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.cancellation', null);
});

it('changes many orders at once and explains the ones it skipped', function (): void {
    $waiting = pricedOwnerOrder($this->store, $this->product->id, $this->variant->id);
    $paid = pricedOwnerOrder($this->store, $this->product->id, $this->variant->id, 'paid');

    $this->putJson("{$this->url}/bulk-status", ['ids' => [$waiting->id, $paid->id], 'status' => 'processing'])->assertOk()
        ->assertJsonPath('data.updated', 1)->assertJsonPath('data.skipped.0.number', $waiting->number);
    $this->deleteJson($this->url, ['ids' => [$waiting->id]])->assertOk();
    $this->deleteJson("{$this->url}/{$paid->id}")->assertOk();
    expect(Order::query()->count())->toBe(0)->and($this->variant->fresh()->stock_quantity)->toBe(50);
});

it('stores payment proof and serves the screenshots only to roles that may see payments', function (): void {
    Storage::fake('local');
    $order = pricedOwnerOrder($this->store, $this->product->id, $this->variant->id);
    $one = "{$this->url}/{$order->id}";

    $this->postJson("$one/payment-evidence", [])->assertUnprocessable()->assertJsonValidationErrors('receipts');
    $receipt = $this->post("$one/payment-evidence", ['transaction_id' => 'TX-1', 'amount' => '60', 'receipts' => [UploadedFile::fake()->image('pay.png')]], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.payment_state', 'submitted')->assertJsonPath('data.payment.evidence.transaction_id', 'TX-1')->json('data.payment.evidence.receipts.0');
    expect($receipt)->toStartWith("$one/receipt");
    $this->get($receipt)->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->get("$one/receipt?index=4")->assertNotFound();
});

it('updates the customer on the order and the contact', function (): void {
    $order = pricedOwnerOrder($this->store, $this->product->id, $this->variant->id);

    $this->putJson("{$this->url}/{$order->id}/customer", ['name' => ''])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->putJson("{$this->url}/{$order->id}/customer", ['name' => 'Amina Begum', 'phone' => '+15550001111', 'address_line1' => '9 Oak Rd', 'city' => 'Dallas', 'country' => 'US'])
        ->assertOk()->assertJsonPath('data.customer.name', 'Amina Begum')->assertJsonPath('data.customer.address.line1', '9 Oak Rd')->assertJsonPath('data.delivery.address.line1', '1 Main St');
    expect(Contact::query()->find($order->contact_id)->name)->toBe('Amina Begum');
});

it('decides a customer edit request once', function (): void {
    $order = pricedOwnerOrder($this->store, $this->product->id, $this->variant->id, 'paid');
    $request = OrderEditRequest::query()->create(['workspace_id' => $this->store->id, 'order_id' => $order->id, 'reference' => 'ER-1', 'submission_reference' => (string) Str::uuid(), 'status' => 'pending', 'customer_note' => 'Size L please']);
    $other = pricedOwnerOrder($this->store, $this->product->id, $this->variant->id);

    $this->getJson($this->url)->assertJsonPath('data.1.has_edit_request', true);
    $this->getJson("{$this->url}/{$order->id}")->assertJsonPath('data.edit_request.customer_note', 'Size L please');
    $this->putJson("{$this->url}/{$other->id}/edit-requests/{$request->id}", ['decision' => 'approve'])->assertNotFound();
    $this->putJson("{$this->url}/{$order->id}/edit-requests/{$request->id}", ['decision' => 'approve'])->assertOk()->assertJsonPath('data.edit_request.status', 'approved');
});

it('prices and creates an order from the form without trusting client prices', function (): void {
    $form = [
        'submission_reference' => (string) Str::uuid(), 'customer' => ['name' => 'Rafi', 'phone' => '+15550003333'],
        'shipping_address' => ['name' => 'Rafi', 'phone' => '+15550003333', 'line1' => '2 Elm', 'city' => 'Austin', 'country' => 'us'],
        'groups' => [['product_id' => $this->product->id, 'mode' => 'retail', 'variant_id' => $this->variant->id, 'quantity' => 60]],
    ];

    $this->getJson("{$this->url}/create")->assertOk()->assertJsonPath('data.currency', 'USD');
    $this->getJson("{$this->url}/products?q=polo")->assertOk()->assertJsonPath('data.0.id', $this->product->id)->assertJsonPath('data.0.variants.0.stock', 50)->assertJsonPath('data.0.minimum_packs', null)->assertJsonPath('meta.more', false);
    $this->getJson("{$this->url}/products?q=zzz")->assertJsonCount(0, 'data');
    $this->postJson("{$this->url}/preview", $form)->assertOk()->assertJsonPath('data.lines.0', ['pieces' => 60, 'total' => '1500.00'])
        ->assertJsonPath('data.needs_quote', true)->assertJsonPath('data.total', null)->assertJsonPath('data.short.0.available', 50);
    $this->postJson("{$this->url}/preview", ['groups' => [$form['groups'][0], ['quantity' => 1] + $form['groups'][0]], 'rows' => [4, 4]] + $form)->assertOk()->assertJsonPath('data.lines.4', ['pieces' => 61, 'total' => '1525.00']);
    $this->postJson("{$this->url}/preview", ['submission_reference' => (string) Str::uuid(), 'groups' => $form['groups'], 'customer' => [], 'shipping_address' => ['country' => '']])->assertOk()->assertJsonPath('data.subtotal', '1500.00');
    $this->postJson($this->url, ['customer' => [], 'shipping_address' => []] + $form)->assertUnprocessable()->assertJsonValidationErrors(['customer.name', 'shipping_address.line1']);
    $this->postJson($this->url, ['total' => 1] + $form)->assertUnprocessable();
    $form['groups'][0]['quantity'] = 3;
    $id = $this->postJson($this->url, $form)->assertCreated()->json('data.id');
    expect(Order::query()->find($id))->source->toBe('manual')->workspace_id->toBe($this->store->id)->subtotal->toBe('75.0000');
    $this->getJson("{$this->url}/contacts?q=rafi")->assertJsonPath('data.0.name', 'Rafi');

    $draft = ['submission_reference' => (string) Str::uuid(), 'draft' => true] + $form;
    $draftId = $this->postJson($this->url, $draft)->assertCreated()->json('data.id');
    $this->getJson("{$this->url}/{$draftId}")->assertJsonPath('data.status', 'draft')->assertJsonPath('data.next.0.status', 'requested');
});

it('edits an order and shows how the total changes before saving', function (): void {
    $order = pricedOwnerOrder($this->store, $this->product->id, $this->variant->id);
    $one = "{$this->url}/{$order->id}";
    $lines = $this->getJson("$one/edit")->assertOk()->assertJsonPath('data.groups.0.quantity', 2)->assertJsonPath('data.products.0.id', $this->product->id)->json('data.groups');
    $lines[0]['quantity'] = 4;
    $form = ['submission_reference' => (string) Str::uuid(), 'groups' => $lines];

    $this->postJson("$one/edit-preview", $form)->assertOk()->assertJsonPath('data.subtotal', '100.00')->assertJsonPath('data.lines.0.pieces', 4);
    expect($order->fresh()->items->sum('quantity'))->toBe(2);
    $this->putJson("$one/items", $form)->assertOk();
    expect($order->fresh()->items->sum('quantity'))->toBe(4);

    $order->fresh()->update(['status' => 'shipped', 'shipped_at' => now()]);
    $this->getJson("$one/edit")->assertUnprocessable()->assertJsonValidationErrors('order');
    $this->putJson("$one/items", ['submission_reference' => (string) Str::uuid()] + $form)->assertUnprocessable();
});

it('confirms the details of a WhatsApp request once', function (): void {
    $order = Order::query()->create(['workspace_id' => $this->store->id, 'source' => 'native_whatsapp', 'number' => 'WA-1', 'status' => 'needs_details', 'currency' => 'USD', 'subtotal' => 25, 'shipping_amount' => 0, 'submission_reference' => (string) Str::uuid()]);
    $one = "{$this->url}/{$order->id}";
    $form = [
        'submission_reference' => (string) Str::uuid(), 'customer' => ['name' => 'Rafi', 'phone' => '+15550003333'],
        'shipping_address' => ['name' => 'Rafi', 'phone' => '+15550003333', 'line1' => '2 Elm', 'city' => 'Austin', 'country' => 'US'],
        'groups' => [['product_id' => $this->product->id, 'mode' => 'retail', 'variant_id' => $this->variant->id, 'quantity' => 1]],
    ];

    $this->getJson($one)->assertOk()->assertJsonPath('data.can.confirm_details', true);
    $this->getJson("$one/complete")->assertOk()->assertJsonPath('data.number', 'WA-1');
    $this->postJson("$one/complete", $form)->assertOk();
    $this->getJson("$one/complete")->assertUnprocessable();
});

it('sends the invoice, packing slip and messages through the existing services', function (): void {
    StoreOrderSetting::forWorkspace($this->store->id)->update(['packing_slip_recipients' => [['name' => 'Packer', 'phone' => '+8801711223355']]]);
    $order = pricedOwnerOrder($this->store, $this->product->id, $this->variant->id, 'paid');
    $one = "{$this->url}/{$order->id}";
    $invoices = $this->mock(OrderInvoiceWhatsAppService::class);
    $invoices->shouldReceive('send')->twice()->andReturn(['status' => OrderInvoiceWhatsAppService::SENT, 'message' => 'Invoice sent.'], ['status' => 'failed', 'message' => 'No WhatsApp channel.']);
    $messages = $this->mock(OrderMessageService::class)->makePartial();
    $messages->shouldReceive('orderModalPayload')->andReturn(['has_workspace_channels' => false, 'default_subject' => 'Update', 'channels' => []]);
    $messages->shouldReceive('send')->once()->andReturn(['ok' => false, 'error' => 'Could not send.', 'error_detail' => 'Window closed.']);

    $this->getJson($one)->assertJsonPath('data.slip_recipients.0.name', 'Packer');
    $this->postJson("$one/invoice/send")->assertOk()->assertJsonPath('message', 'Invoice sent.');
    $this->postJson("$one/invoice/send")->assertUnprocessable()->assertJsonPath('errors.invoice.0', 'No WhatsApp channel.');
    $this->postJson("$one/message", ['channel_account_id' => 1, 'body' => 'Hello'])->assertUnprocessable()->assertJsonPath('errors.body.0', 'Could not send. Window closed.');
    $this->postJson("{$this->url}/packing-slips/share", ['order_ids' => [$order->id], 'recipients' => ['+8801711223355']])->assertOk();
    Queue::assertPushed(SendPackingSlipWhatsApp::class, 1);

    $before = $this->getJson($one)->json('data.invoice.url');
    expect($this->postJson("$one/invoice/link")->assertOk()->json('data.invoice.url'))->not->toBe($before);
    $this->get("$one/invoice")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get("$one/packing-slip?download=1")->assertOk()->assertHeader('Content-Type', 'application/pdf');
});
