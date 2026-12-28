<?php

use App\Models\User;
use App\Modules\Commerce\Models\CustomInvoice;
use App\Modules\Commerce\Models\InvoiceRequest;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Services\CustomInvoiceService;
use App\Modules\Commerce\Services\OrderInvoiceWhatsAppService;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Contacts\Models\Contact;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sanctum.stateful' => ['owner.test'], 'owner.url' => 'https://owner.test']);
    $this->withHeader('Origin', 'https://owner.test');
    $access = Mockery::mock(SubscriptionAccessService::class)->makePartial();
    $access->shouldReceive('canUseServices')->andReturn(true);
    $access->shouldReceive('currentForWorkspace')->andReturn(null);
    app()->instance(SubscriptionAccessService::class, $access);

    $this->owner = User::factory()->create();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'owner_id' => $this->owner->id]);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active', 'owner_id' => User::factory()->create()->id]);
    $contact = Contact::query()->create(['workspace_id' => $this->store->id, 'name' => 'Rina', 'phone' => '+14155550101', 'email' => 'rina@example.com']);
    $this->customer = Customer::query()->create(['workspace_id' => $this->store->id, 'contact_id' => $contact->id, 'verified_phone' => $contact->phone, 'verified_at' => now()]);
    $this->product = Product::query()->create(['workspace_id' => $this->store->id, 'name' => 'Linen Shirt', 'slug' => 'linen-shirt', 'sku' => 'LS', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'retail', 'single_piece_price' => 22.5]);
    $this->url = "/api/v1/owner/workspaces/{$this->store->id}/custom-invoices";
    $this->lines = ['items' => [['product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => '22.50'], ['name' => 'Embroidery', 'quantity' => 3, 'unit_price' => '0.10']], 'discount_amount' => '5.30', 'shipping_amount' => '4'];
    $this->actingAs($this->owner->fresh(), 'web');
});

it('adds up an unfinished invoice on the server without saving it', function (): void {
    $this->postJson("{$this->url}/preview", $this->lines)->assertOk()
        ->assertJsonPath('data.lines', ['45.00', '0.30'])->assertJsonPath('data.subtotal', '45.30')->assertJsonPath('data.total', '44.00');
    $this->postJson("{$this->url}/preview", ['items' => [['quantity' => 1]]])->assertOk()->assertJsonPath('data.total', '0.00');
    $this->postJson("{$this->url}/preview", [...$this->lines, 'discount_amount' => '50'])->assertUnprocessable()->assertJsonValidationErrors('discount_amount');
    expect(CustomInvoice::query()->count())->toBe(0);
});

it('writes a draft, edits it, issues it and marks it paid', function (): void {
    $id = $this->postJson($this->url, [...$this->lines, 'customer_id' => $this->customer->id, 'notes' => 'Thanks'])->assertCreated()->json('data.id');
    $this->getJson("{$this->url}/{$id}")->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.bill_to_name', 'Rina')->assertJsonPath('data.total', '44.00')
        ->assertJsonPath('data.items.1.total', '0.30')->assertJsonPath('data.url', null)->assertJsonMissingPath('data.token');
    $this->getJson("{$this->url}/{$id}/edit")->assertOk()->assertJsonPath('data.values.items.0.unit_price', '22.50')->assertJsonPath('data.values.discount_amount', '5.30')->assertJsonPath('data.values.tax_amount', null)->assertJsonPath('data.customer.id', $this->customer->id);

    $this->putJson("{$this->url}/{$id}", ['bill_to_name' => 'Rina Traders', 'items' => [['name' => 'Sewing', 'quantity' => 1, 'unit_price' => '12']], 'issue' => true])->assertOk();
    $this->getJson("{$this->url}/{$id}")->assertOk()->assertJsonPath('data.status', 'sent')->assertJsonPath('data.total', '12.00')->assertJsonCount(1, 'data.items');
    $this->getJson("{$this->url}/{$id}/edit")->assertUnprocessable();
    $this->deleteJson("{$this->url}/{$id}")->assertUnprocessable();
    $this->putJson("{$this->url}/{$id}/status", ['status' => 'paid'])->assertOk()->assertJsonPath('data.status', 'paid');
    $this->putJson("{$this->url}/{$id}/status", ['status' => 'cancelled'])->assertUnprocessable();

    $old = $this->getJson("{$this->url}/{$id}")->json('data.url');
    expect($this->postJson("{$this->url}/{$id}/link")->assertOk()->json('data.url'))->not->toBe($old);
    $this->get("{$this->url}/{$id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
});

it('lists invoices with counts, search and waiting requests', function (): void {
    $service = app(CustomInvoiceService::class);
    $service->save($this->store, [...$this->lines, 'bill_to_name' => 'Asha']);
    $service->save($this->store, [...$this->lines, 'bill_to_name' => 'Bina', 'issue' => true]);
    InvoiceRequest::query()->create(['workspace_id' => $this->store->id, 'customer_id' => $this->customer->id, 'message' => 'Please bill me', 'items' => [['product_id' => $this->product->id, 'name' => 'Linen Shirt', 'quantity' => 4]], 'status' => 'pending']);
    InvoiceRequest::query()->create(['workspace_id' => $this->other->id, 'customer_id' => $this->customer->id, 'message' => 'Hidden', 'status' => 'pending']);

    $this->getJson($this->url)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.lines', 2)->assertJsonPath('meta.counts', ['draft' => 1, 'sent' => 1, 'paid' => 0, 'cancelled' => 0])
        ->assertJsonCount(1, 'requests')->assertJsonPath('requests.0.items.0.quantity', 4);
    $this->getJson("{$this->url}?status=sent")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.bill_to_name', 'Bina');
    $this->getJson("{$this->url}?search=asha")->assertOk()->assertJsonCount(1, 'data');
});

it('answers a customer request, and gives it back when the draft is deleted', function (): void {
    $asked = InvoiceRequest::query()->create(['workspace_id' => $this->store->id, 'customer_id' => $this->customer->id, 'message' => 'Please bill me', 'items' => [['product_id' => $this->product->id, 'name' => 'Linen Shirt', 'quantity' => 4]], 'status' => 'pending']);
    $this->getJson("{$this->url}/create?request={$asked->id}")->assertOk()->assertJsonPath('data.customer.name', 'Rina')->assertJsonPath('data.request.message', 'Please bill me')
        ->assertJsonPath('data.values.items.0.quantity', 4)->assertJsonPath('data.values.items.0.unit_price', '22.50');

    $id = $this->postJson($this->url, [...$this->lines, 'customer_id' => $this->customer->id, 'invoice_request_id' => $asked->id])->assertCreated()->json('data.id');
    expect($asked->fresh()->status)->toBe('invoiced');
    $this->deleteJson("{$this->url}/{$id}")->assertOk();
    expect($asked->fresh()->status)->toBe('pending');
    $this->putJson("{$this->url}/requests/{$asked->id}/reject", ['owner_note' => 'Sorry'])->assertOk();
    expect($asked->fresh()->only(['status', 'owner_note']))->toBe(['status' => 'rejected', 'owner_note' => 'Sorry']);
});

it('issues a draft before sending it on WhatsApp and says when it was not sent', function (): void {
    $whatsapp = Mockery::mock(OrderInvoiceWhatsAppService::class);
    $whatsapp->shouldReceive('sendCustom')->once()->andReturn(['status' => 'skipped_contact', 'message' => 'This customer cannot be messaged.']);
    app()->instance(OrderInvoiceWhatsAppService::class, $whatsapp);
    $invoice = app(CustomInvoiceService::class)->save($this->store, [...$this->lines, 'customer_id' => $this->customer->id]);

    $this->postJson("{$this->url}/{$invoice->id}/send")->assertOk()->assertJsonPath('sent', false)->assertJsonPath('data.status', 'sent');
    app(CustomInvoiceService::class)->transition($invoice->fresh(), CustomInvoice::CANCELLED);
    $this->postJson("{$this->url}/{$invoice->id}/send")->assertUnprocessable();
});

it('finds products and customers of this store only', function (): void {
    Product::query()->create(['workspace_id' => $this->other->id, 'name' => 'Linen Coat', 'slug' => 'linen-coat', 'sku' => 'LC', 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'retail', 'single_piece_price' => 50]);
    $this->getJson("{$this->url}/products?q=linen")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.price', '22.50');
    $this->getJson("{$this->url}/customers?q=rina")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->customer->id);
});

it('hides other stores and respects view and manage permissions', function (): void {
    $foreign = app(CustomInvoiceService::class)->save($this->other, ['bill_to_name' => 'X', 'items' => [['name' => 'A', 'quantity' => 1, 'unit_price' => 1]]]);
    foreach (['', '/edit', '/pdf'] as $path) {
        $this->getJson("{$this->url}/{$foreign->id}{$path}")->assertNotFound();
    }
    $this->deleteJson("{$this->url}/{$foreign->id}")->assertNotFound();
    $this->postJson("{$this->url}/preview", [...$this->lines, 'invoice_id' => $foreign->id])->assertNotFound();

    $role = WorkspaceRole::query()->create(['workspace_id' => $this->store->id, 'name' => 'Viewer', 'is_system' => false]);
    foreach (['workspace.view', 'commerce.invoices.view'] as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => $this->store->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $member = User::factory()->create();
    $this->store->members()->attach($member, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);
    $this->actingAs($member->fresh(), 'web');
    $this->getJson($this->url)->assertOk();
    $this->getJson("{$this->url}/create")->assertForbidden();
    $this->postJson($this->url, [...$this->lines, 'bill_to_name' => 'X'])->assertForbidden();
});
