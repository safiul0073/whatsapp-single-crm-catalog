<?php

use App\Models\User;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Shipping\Models\CarrierAccount;
use App\Modules\Shipping\Models\ShippingMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->workspace = app(WorkspaceResolver::class)->current($this->owner);
    $this->actingAs($this->owner);

    $this->method = ShippingMethod::query()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'Express',
        'type' => 'manual',
        'is_active' => true,
        'estimated_delivery_min_days' => 1,
        'estimated_delivery_max_days' => 3,
    ]);
});

it('shows the methods table and both forms', function () {
    $this->get(route('user.shipping.methods.index'))->assertOk()->assertSee('Express')->assertSee('1–3 days')->assertSee('Fixed');
    $this->get(route('user.shipping.methods.create'))->assertOk()->assertSee('Live UPS rates')->assertSee('Method is active');
    $this->get(route('user.shipping.methods.edit', $this->method))->assertOk()->assertSee('Update Method');
});

it('creates an active method by default', function () {
    $this->post(route('user.shipping.methods.store'), ['name' => 'Standard', 'is_active' => '1'])
        ->assertRedirect(route('user.shipping.methods.index'));

    expect(ShippingMethod::query()->where('name', 'Standard')->value('is_active'))->toBeTrue();
});

it('deactivates a method when the box is unchecked', function () {
    $this->put(route('user.shipping.methods.update', $this->method), ['name' => 'Express', 'is_active' => '0'])
        ->assertRedirect(route('user.shipping.methods.index'));

    expect($this->method->refresh()->is_active)->toBeFalse();
});

it('asks for a UPS service when a UPS account is picked', function () {
    $account = CarrierAccount::query()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'UPS main',
        'carrier' => 'ups',
        'environment' => 'sandbox',
        'is_active' => true,
    ]);

    $this->from(route('user.shipping.methods.edit', $this->method))
        ->put(route('user.shipping.methods.update', $this->method), ['name' => 'Express', 'live_carrier_account_id' => $account->id])
        ->assertSessionHasErrors('live_service_code');

    $this->put(route('user.shipping.methods.update', $this->method), ['name' => 'Express', 'is_active' => '1', 'live_carrier_account_id' => $account->id, 'live_service_code' => '65'])
        ->assertSessionHasNoErrors();

    $this->get(route('user.shipping.methods.index'))->assertSee('Live · UPS Worldwide Saver');
});
