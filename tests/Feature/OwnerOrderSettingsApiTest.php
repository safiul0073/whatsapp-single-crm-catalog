<?php

use App\Models\User;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MessageTemplates\Services\MessageTemplateService;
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
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'owner_id' => $this->owner->id, 'settings' => ['commerce' => ['payment_methods' => [['id' => 'bank', 'name' => 'Bank', 'active' => '1', 'sort_order' => 0]]]]]);
    $this->url = "/api/v1/owner/workspaces/{$this->store->id}/order-settings";
    $this->actingAs($this->owner->fresh(), 'web');
});

function whatsappChannel(int $storeId, string $name): ChannelAccount
{
    return ChannelAccount::query()->create(['workspace_id' => $storeId, 'provider' => 'whatsapp', 'provider_account_id' => 'WA-'.$name, 'name' => $name, 'status' => 'connected', 'credentials' => ['access_token' => 'SECRET-TOKEN']]);
}

it('shows the settings without channel secrets', function (): void {
    whatsappChannel($this->store->id, 'Shop line');

    $response = $this->getJson($this->url)->assertOk()->assertJsonPath('data.channels.0.name', 'Shop line')->assertJsonPath('data.settings.packing_slip_recipients', []);
    expect($response->getContent())->not->toContain('SECRET')->not->toContain('integration_token')->and($response->json('data.templates'))->toHaveCount(1);
});

it('saves settings, puts phone numbers in one format and leaves payment services alone', function (): void {
    $data = [
        'currency' => 'BDT', 'reservation_hours' => 12, 'payment_instructions' => 'Pay by bank.', 'order_number_prefix' => 'FF-', 'order_number_digits' => 6, 'next_order_sequence' => 40,
        'review_request_enabled' => false, 'review_request_delay_hours' => 5, 'low_stock_alerts_enabled' => true, 'low_stock_threshold' => 7, 'whatsapp_notifications' => true,
        'whatsapp_channel_id' => whatsappChannel($this->store->id, 'Shop line')->id, 'whatsapp_template_id' => null, 'owner_whatsapp_number' => '+880 1711-223344',
        'packing_slip_recipients' => [['name' => 'Rahim', 'phone' => '+880 1711 223355']], 'payment_methods' => [],
    ];

    $this->putJson($this->url, $data)->assertOk()->assertJsonPath('data.settings.currency', 'BDT')->assertJsonPath('data.settings.owner_whatsapp_number', '+8801711223344')
        ->assertJsonPath('data.settings.packing_slip_recipients.0.phone', '+8801711223355')->assertJsonPath('data.settings.next_order_sequence', 40);
    expect($this->store->fresh()->settings['commerce'])->currency->toBe('BDT')->payment_methods->toHaveCount(1);
    $this->putJson($this->url, ['reservation_hours' => 500] + $data)->assertUnprocessable()->assertJsonValidationErrors('reservation_hours');
    $this->putJson($this->url, ['owner_whatsapp_number' => '01711'] + $data)->assertUnprocessable()->assertJsonValidationErrors('owner_whatsapp_number');
});

it('refuses a channel of another store and roles without the permission', function (): void {
    $other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active', 'owner_id' => User::factory()->create()->id]);
    $this->putJson($this->url, ['currency' => 'USD', 'reservation_hours' => 12, 'whatsapp_channel_id' => whatsappChannel($other->id, 'Other')->id])->assertNotFound();

    $role = WorkspaceRole::query()->create(['workspace_id' => $this->store->id, 'name' => 'Packer', 'is_system' => false]);
    WorkspaceRolePermission::query()->create(['workspace_id' => $this->store->id, 'workspace_role_id' => $role->id, 'permission_name' => 'commerce.orders.view']);
    $member = User::factory()->create();
    $this->store->members()->attach($member, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);
    $this->actingAs($member->fresh(), 'web');
    $this->getJson($this->url)->assertForbidden();
    $this->putJson($this->url, [])->assertForbidden();
    $this->postJson($this->url.'/whatsapp-template')->assertForbidden();
});

it('submits the ready-made template only when a channel is chosen', function (): void {
    $templates = $this->mock(MessageTemplateService::class);
    $templates->shouldReceive('submit')->once()->andReturn(['ok' => true]);

    $this->postJson($this->url.'/whatsapp-template')->assertUnprocessable()->assertJsonValidationErrors('whatsapp_template_id');
    StoreOrderSetting::forWorkspace($this->store->id)->update(['whatsapp_channel_id' => whatsappChannel($this->store->id, 'Shop line')->id]);
    $this->postJson($this->url.'/whatsapp-template')->assertOk();
});
