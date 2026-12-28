<?php

use App\Models\User;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\Manufacturing\Models\Quotation;
use App\Modules\Manufacturing\Services\QuotationService;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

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
    $this->url = "/api/v1/owner/workspaces/{$this->store->id}/manufacturing";
    ManufacturingSetting::forWorkspace($this->store->id)->update(['enabled' => true]);
    $this->inquiry = ownerInquiry($this->store);
    $this->actingAs($this->owner->fresh(), 'web');
});

function ownerInquiry(Workspace $store): Inquiry
{
    return Inquiry::query()->create([
        'workspace_id' => $store->id, 'number' => 'MFG-'.Str::random(5), 'submission_reference' => (string) Str::uuid(), 'product_name' => 'Hoodie', 'fabric' => 'Fleece', 'gsm' => 320,
        'size_breakdown' => [['color' => 'Navy', 'size' => 'M', 'qty' => 120], ['color' => 'Navy', 'size' => 'L', 'qty' => 80]], 'total_qty' => 200, 'currency' => 'USD', 'status' => 'submitted',
    ]);
}

it('takes an inquiry through fabric, costing and quotation', function (): void {
    $url = "{$this->url}/inquiries/{$this->inquiry->id}";
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.counts.new', 1);
    $this->getJson("{$this->url}/inquiries")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.quantity', 200);
    $this->getJson($url)->assertOk()->assertJsonPath('data.next.to', 'fabric')->assertJsonPath('data.fabric_plan.saved', false)->assertJsonPath('data.order', null);
    $this->putJson("{$url}/fabric", ['garment' => 'hoodie', 'unit' => 'kg', 'method' => 'measure', 'gsm' => 320, 'length_cm' => 70, 'width_cm' => 58, 'sleeve_cm' => 62, 'extra_percent' => 25, 'wastage_percent' => 10, 'price' => '6.5'])->assertOk();
    $this->getJson($url)->assertJsonPath('data.fabric_plan.price', '6.50')->assertJsonPath('data.fabric_line.category', 'fabric');
    $this->postJson("{$url}/costings", ['quantity' => 200, 'margin_percent' => 25, 'lines' => [['category' => 'making', 'basis' => 'per_piece', 'qty' => 1, 'unit_cost' => '4']]])->assertOk();
    $this->getJson($url)->assertJsonPath('data.costings.0.unit_cost', '4.00')->assertJsonPath('data.next.to', 'quotation');
    $this->postJson("{$url}/quotations", ['items' => [['description' => 'Hoodie', 'quantity' => 200, 'unit_price' => '5']], 'valid_until' => now()->addDays(10)->toDateString()])->assertOk();
    $quotation = Quotation::query()->sole();
    $this->postJson("{$url}/quotations/{$quotation->id}/send")->assertOk();
    $this->getJson($url)->assertJsonPath('data.status', 'quoted')->assertJsonPath('data.quotations.0.total', '1000.00')->assertJsonPath('data.next.to', 'messages');
    $this->get("{$url}/quotations/{$quotation->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('runs an accepted order through payment and production', function (): void {
    $url = "{$this->url}/inquiries/{$this->inquiry->id}";
    $this->postJson("{$url}/quotations", ['items' => [['description' => 'Hoodie', 'quantity' => 200, 'unit_price' => '5']], 'valid_until' => now()->addDays(10)->toDateString()])->assertOk();
    $quotation = Quotation::query()->sole();
    $this->postJson("{$url}/quotations/{$quotation->id}/send")->assertOk();
    app(QuotationService::class)->respond($quotation->fresh(), (new Customer)->forceFill(['id' => 1]), 'accept', null);
    $id = $this->getJson("{$this->url}/orders")->assertOk()->assertJsonPath('data.0.total', '1000.00')->json('data.0.id');
    $this->postJson("{$url}/payments", ['purpose' => 'advance', 'amount' => '500', 'method' => 'Bank'])->assertOk();
    $order = $this->getJson("{$this->url}/orders/{$id}")->assertOk()->assertJsonPath('data.status', 'in_production')->assertJsonPath('data.balance', '500.00')->json('data');
    $this->putJson("{$this->url}/orders/{$id}/stages/{$order['stages'][0]['id']}", ['status' => 'in_progress', 'progress' => 40, 'customer_visible' => true])->assertOk();
    $this->getJson("{$this->url}/orders/{$id}")->assertJsonPath('data.stages.0.status', 'in_progress');
    $this->get("{$this->url}/orders/{$id}/proforma")->assertOk();
    $this->getJson("{$this->url}/reports")->assertOk()->assertJsonPath('data.quotations.accepted', 1)->assertJsonPath('data.profitability.0.revenue', '1000.00');
});

it('keeps messages, files and settings working', function (): void {
    $url = "{$this->url}/inquiries/{$this->inquiry->id}";
    $this->postJson("{$url}/messages", ['body' => 'Call first', 'internal' => true])->assertOk();
    $this->getJson("{$url}/messages")->assertOk()->assertJsonPath('data.messages.0.internal', true);
    $this->post("{$url}/files", ['kind' => 'design', 'files' => [UploadedFile::fake()->image('front.png')]], ['Accept' => 'application/json'])->assertOk();
    $file = $this->getJson($url)->assertJsonMissingPath('data.files.0.path')->json('data.files.0.id');
    $this->get("{$url}/files/{$file}")->assertOk()->assertDownload('front.png');
    $this->getJson("{$this->url}/settings")->assertOk()->assertJsonPath('data.enabled', true);
    $this->postJson("{$this->url}/settings/product-types", ['name' => 'Polo', 'min_qty' => 100, 'active' => true])->assertOk();
    $this->getJson("{$this->url}/settings")->assertJsonPath('data.product_types.0.name', 'Polo');
    $this->putJson("{$this->url}/factory/profile", ['name' => 'North Mill', 'faqs' => [['title' => 'MOQ?', 'text' => '100']]])->assertOk();
    $this->getJson("{$this->url}/factory")->assertOk()->assertJsonPath('data.profile.name', 'North Mill');
});

it('keeps other stores out and hides costs from staff without costing access', function (): void {
    $theirs = ownerInquiry($this->other);
    $this->getJson("{$this->url}/inquiries/{$theirs->id}")->assertNotFound();
    $this->putJson("{$this->url}/inquiries/{$theirs->id}/status", ['status' => 'costing'])->assertNotFound();
    $url = "{$this->url}/inquiries/{$this->inquiry->id}";
    $this->postJson("{$url}/costings", ['quantity' => 200, 'margin_percent' => 25, 'lines' => [['category' => 'making', 'basis' => 'per_piece', 'qty' => 1, 'unit_cost' => '4']]])->assertOk();

    $role = WorkspaceRole::query()->create(['workspace_id' => $this->store->id, 'name' => 'Viewer', 'is_system' => false]);
    foreach (['manufacturing.inquiries.view', 'manufacturing.inquiries.view_all'] as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => $this->store->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $member = User::factory()->create();
    $this->store->members()->attach($member, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);
    $this->actingAs($member->fresh(), 'web');
    $this->getJson($url)->assertOk()->assertJsonPath('data.costings', [])->assertJsonPath('data.fabric_line', null)->assertJsonPath('data.fabric_plan.price', null);
    $this->postJson("{$url}/costings", [])->assertForbidden();
    $this->getJson("{$this->url}/reports")->assertForbidden();
    $this->getJson("{$this->url}/settings")->assertForbidden();
});
