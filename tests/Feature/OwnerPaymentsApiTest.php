<?php

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\PaymentReceiver;
use App\Modules\Commerce\Models\ReceiverEntry;
use App\Modules\Commerce\Models\ReceiverSettlement;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('local');
    config(['sanctum.stateful' => ['owner.test'], 'owner.url' => 'https://owner.test']);
    $this->withHeader('Origin', 'https://owner.test');
    $access = Mockery::mock(SubscriptionAccessService::class)->makePartial();
    $access->shouldReceive('canUseServices')->andReturn(true);
    $access->shouldReceive('currentForWorkspace')->andReturn(null);
    app()->instance(SubscriptionAccessService::class, $access);

    $this->owner = User::factory()->create();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'owner_id' => $this->owner->id, 'settings' => ['theme' => 'keep']]);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active', 'owner_id' => User::factory()->create()->id]);
    StoreOrderSetting::forWorkspace($this->store->id)->update(['currency' => 'USD']);
    $this->url = "/api/v1/owner/workspaces/{$this->store->id}";
    $this->actingAs($this->owner->fresh(), 'web');
});

function storeReceiver(Workspace $store, string $name): PaymentReceiver
{
    return PaymentReceiver::query()->create(['workspace_id' => $store->id, 'name' => $name, 'username' => strtolower($name), 'password' => 'secret-pass', 'active' => true]);
}

function receiverPayment(Workspace $store, ?PaymentReceiver $receiver, int $minor, string $status = 'pending'): ReceiverEntry
{
    $order = Order::query()->create(['workspace_id' => $store->id, 'number' => 'ORD-'.fake()->unique()->numberBetween(1000, 9999), 'meta_message_id' => 'test:'.fake()->uuid(), 'source' => 'storefront', 'status' => 'awaiting_payment', 'currency' => 'USD', 'subtotal' => 50, 'total' => 50]);

    return ReceiverEntry::query()->create(['workspace_id' => $store->id, 'order_id' => $order->id, 'receiver_id' => $receiver?->id, 'receiver_name' => 'typed', 'payment_method_id' => 'zelle', 'payment_method_name' => 'Zelle', 'amount_minor' => $minor, 'currency' => 'USD', 'status' => $status]);
}

it('saves payment services with pictures and refuses a list that changed meanwhile', function (): void {
    $start = $this->getJson("{$this->url}/payment-services")->assertOk()->json('data');
    $service = ['id' => 'bank', 'name' => 'Bank', 'recipient_details' => 'Account 1', 'active' => '1', 'sort_order' => 0, 'fields' => [['name' => 'ref_no', 'label' => 'Reference', 'required' => '1']]];

    $saved = $this->post("{$this->url}/payment-services", ['_method' => 'PUT', 'version' => $start['version'], 'payment_methods' => [$service], 'payment_qr_codes' => ['bank' => UploadedFile::fake()->image('qr.png')]], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonCount(1, 'data.services')->assertJsonPath('data.services.0.active', true)->assertJsonPath('data.services.0.fields.0', ['name' => 'ref_no', 'label' => 'Reference', 'required' => true])->json('data');
    expect($saved['services'][0]['qr_url'])->not->toBeNull()->and($this->store->fresh()->settings['theme'])->toBe('keep');
    $path = $this->store->fresh()->settings['commerce']['payment_methods'][0]['qr_path'];
    Storage::disk('public')->assertExists($path);

    $this->putJson("{$this->url}/payment-services", ['version' => $start['version'], 'payment_methods' => [[...$service, 'name' => 'Old copy']]])->assertUnprocessable()->assertJsonValidationErrors('version');
    $this->putJson("{$this->url}/payment-services", ['version' => $saved['version'], 'payment_methods' => [[...$service, 'name' => 'New name']]])->assertOk()->assertJsonPath('data.services.0.name', 'New name')->assertJsonPath('data.services.0.qr_url', $saved['services'][0]['qr_url']);
    $version = $this->getJson("{$this->url}/payment-services")->json('data.version');
    $this->putJson("{$this->url}/payment-services", ['version' => $version, 'payment_methods' => [[...$service, 'video_url' => 'https://example.com/x']]])->assertUnprocessable()->assertJsonPath('errors', ['payment_methods.0.video_url' => ['Paste a full YouTube or Vimeo link that starts with https.']]);
    $this->putJson("{$this->url}/payment-services", ['version' => $version, 'payment_methods' => [[...$service, 'remove_qr' => true]]])->assertOk()->assertJsonPath('data.services.0.qr_url', null);
    Storage::disk('public')->assertMissing($path);
});

it('shows what every receiver holds, without their password', function (): void {
    $karim = storeReceiver($this->store, 'Karim');
    receiverPayment($this->store, $karim, 5000, 'confirmed');
    receiverPayment($this->store, $karim, 1250);
    receiverPayment($this->store, null, 700);
    ReceiverSettlement::query()->create(['workspace_id' => $this->store->id, 'receiver_id' => $karim->id, 'amount_minor' => 2000, 'currency' => 'USD', 'method' => 'Bank', 'status' => 'sent']);
    receiverPayment($this->other, storeReceiver($this->other, 'Hidden'), 9900, 'confirmed');

    $response = $this->getJson("{$this->url}/receivers")->assertOk()
        ->assertJsonPath('data.totals', ['pending' => '19.50', 'confirmed' => '50.00', 'handed_over' => '20.00', 'on_the_way' => '20.00', 'balance' => '30.00', 'pending_count' => 2, 'unassigned_count' => 1])
        ->assertJsonCount(1, 'data.receivers')->assertJsonPath('data.receivers.0.balance', '30.00')->assertJsonPath('data.receivers.0.username', 'karim')
        ->assertJsonPath('data.services.0', ['name' => 'Zelle', 'payments' => 3, 'pending' => '19.50', 'confirmed' => '50.00']);
    expect($response->getContent())->not->toContain('password')->not->toContain($karim->password);
    $this->getJson("{$this->url}/receivers/entries?status=unassigned")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.amount', '7.00')->assertJsonPath('data.0.differs', true)->assertJsonPath('data.0.order.total', '50.00');
    $this->getJson("{$this->url}/receivers/entries?receiver={$karim->id}")->assertOk()->assertJsonPath('meta.total', 2);
    $this->getJson("{$this->url}/receivers/entries?from=".now()->addDays(2)->toDateString())->assertOk()->assertJsonPath('meta.total', 0);
});

it('adds, changes and removes receivers and their accounts', function (): void {
    $this->postJson("{$this->url}/receivers", ['name' => 'Karim', 'username' => 'Karim', 'active' => true])->assertUnprocessable()->assertJsonValidationErrors('password');
    $id = $this->postJson("{$this->url}/receivers", ['name' => 'Karim', 'username' => 'Karim', 'password' => 'first-pass', 'active' => true])->assertCreated()->json('data.id');
    $receiver = PaymentReceiver::query()->findOrFail($id);
    $receiver->createToken('phone');

    $this->putJson("{$this->url}/receivers/{$id}", ['name' => 'Karim Ali', 'username' => 'karim', 'active' => true])->assertOk();
    expect($receiver->fresh()->name)->toBe('Karim Ali')->and(Hash::check('first-pass', $receiver->fresh()->password))->toBeTrue()->and($receiver->tokens()->count())->toBe(1);
    $this->putJson("{$this->url}/receivers/{$id}", ['name' => 'Karim Ali', 'username' => 'karim', 'password' => 'second-pass', 'active' => true])->assertOk();
    expect($receiver->tokens()->count())->toBe(0);

    $this->postJson("{$this->url}/receivers/{$id}/accounts", ['service' => 'Zelle', 'account_name' => 'K Ali'])->assertOk();
    $account = $receiver->accounts()->sole();
    $second = storeReceiver($this->store, 'Salma');
    $this->deleteJson("{$this->url}/receivers/{$second->id}/accounts/{$account->id}")->assertNotFound();
    $this->deleteJson("{$this->url}/receivers/{$id}/accounts/{$account->id}")->assertOk();

    receiverPayment($this->store, $receiver, 100);
    $this->deleteJson("{$this->url}/receivers/{$id}")->assertUnprocessable();
    $this->deleteJson("{$this->url}/receivers/{$second->id}")->assertOk();
});

it('confirms and rejects payments and marks handovers received, once', function (): void {
    $karim = storeReceiver($this->store, 'Karim');
    $entry = receiverPayment($this->store, null, 100);
    $this->putJson("{$this->url}/receivers/entries/{$entry->id}", ['status' => 'confirmed'])->assertUnprocessable();
    $this->putJson("{$this->url}/receivers/entries/{$entry->id}/assign", ['receiver_id' => $karim->id])->assertOk();
    $this->putJson("{$this->url}/receivers/entries/{$entry->id}", ['status' => 'confirmed', 'note' => 'ok'])->assertOk();
    expect($entry->fresh()->only(['status', 'note', 'decided_by_type']))->toBe(['status' => 'confirmed', 'note' => 'ok', 'decided_by_type' => 'user']);
    $this->putJson("{$this->url}/receivers/entries/{$entry->id}", ['status' => 'rejected'])->assertUnprocessable();

    Storage::disk('local')->put('commerce-receiver-settlements/proof.jpg', 'x');
    $handover = ReceiverSettlement::query()->create(['workspace_id' => $this->store->id, 'receiver_id' => $karim->id, 'amount_minor' => 100, 'currency' => 'USD', 'method' => 'Bank', 'status' => 'sent', 'proof_path' => 'commerce-receiver-settlements/proof.jpg']);
    $proof = $this->getJson("{$this->url}/receivers/settlements")->assertOk()->assertJsonPath('data.0.amount', '1.00')->json('data.0.proof_url');
    $this->get($proof)->assertOk();
    $this->putJson("{$this->url}/receivers/settlements/{$handover->id}/received")->assertOk();
    $this->putJson("{$this->url}/receivers/settlements/{$handover->id}/received")->assertUnprocessable();
    expect($handover->fresh()->received_by)->toBe($this->owner->id);
});

it('hides other stores and respects view and manage permissions', function (): void {
    $hidden = storeReceiver($this->other, 'Hidden');
    $entry = receiverPayment($this->other, $hidden, 100);
    $this->putJson("{$this->url}/receivers/{$hidden->id}", ['name' => 'X', 'username' => 'xyz', 'active' => true])->assertNotFound();
    $this->deleteJson("{$this->url}/receivers/{$hidden->id}")->assertNotFound();
    $this->putJson("{$this->url}/receivers/entries/{$entry->id}", ['status' => 'rejected'])->assertNotFound();

    $role = WorkspaceRole::query()->create(['workspace_id' => $this->store->id, 'name' => 'Viewer', 'is_system' => false]);
    foreach (['workspace.view', 'commerce.orders.payments.view'] as $permission) {
        WorkspaceRolePermission::query()->create(['workspace_id' => $this->store->id, 'workspace_role_id' => $role->id, 'permission_name' => $permission]);
    }
    $member = User::factory()->create();
    $this->store->members()->attach($member, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);
    $own = receiverPayment($this->store, storeReceiver($this->store, 'Karim'), 100);
    $this->actingAs($member->fresh(), 'web');
    $this->getJson("{$this->url}/receivers")->assertOk();
    $this->getJson("{$this->url}/payment-services")->assertForbidden();
    $this->postJson("{$this->url}/receivers", [])->assertForbidden();
    $this->putJson("{$this->url}/receivers/entries/{$own->id}", ['status' => 'confirmed'])->assertForbidden();
});
