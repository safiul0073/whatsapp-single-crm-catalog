<?php

use App\Models\User;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Shipping\Models\CarrierAccount;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingZone;
use App\Modules\Shipping\Models\ShippingZoneCountry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    $this->owner = User::factory()->create();
    $this->workspace = app(WorkspaceResolver::class)->current($this->owner);
    $this->actingAs($this->owner);

    $this->account = CarrierAccount::query()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'UPS main',
        'carrier' => 'ups',
        'account_number' => 'ACC123',
        'environment' => 'sandbox',
        'credentials' => ['client_id' => 'client-ups', 'client_secret' => 'super-secret-ups'],
        'origin_address_line1' => '1 Factory Rd',
        'origin_city' => 'Dhaka',
        'origin_postal_code' => '1207',
        'origin_country_code' => 'BD',
        'is_active' => true,
    ]);
    $this->zone = ShippingZone::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Europe']);
    ShippingZoneCountry::query()->create(['workspace_id' => $this->workspace->id, 'shipping_zone_id' => $this->zone->id, 'country_code' => 'GB']);
    $this->method = ShippingMethod::query()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'UPS Saver',
        'type' => 'manual',
        'is_active' => true,
        'live_carrier_account_id' => $this->account->id,
        'live_service_code' => '65',
        'live_markup_percent' => 10,
        'live_markup_fixed' => 2,
    ]);
    $this->rate = ShippingRate::query()->create([
        'workspace_id' => $this->workspace->id,
        'shipping_zone_id' => $this->zone->id,
        'shipping_method_id' => $this->method->id,
        'min_weight_kg' => 0,
        'max_weight_kg' => 5,
        'price' => 12,
        'currency' => 'USD',
        'is_active' => true,
    ]);
});

function zoneSyncUpsResponse(string $serviceCode, string $total): array
{
    return ['RateResponse' => ['RatedShipment' => [[
        'Service' => ['Code' => $serviceCode],
        'TotalCharges' => ['CurrencyCode' => 'USD', 'MonetaryValue' => $total],
        'BillingWeight' => ['UnitOfMeasurement' => ['Code' => 'KGS'], 'Weight' => '5.0'],
    ]]]];
}

it('updates zone rates from UPS with the markup applied', function () {
    Http::fake([
        'wwwcie.ups.com/security/*' => Http::response(['access_token' => 'ups-token', 'expires_in' => 3600]),
        'wwwcie.ups.com/api/rating/*' => Http::response(zoneSyncUpsResponse('65', '40.00')),
    ]);

    $this->artisan('shipping:sync-live-rates')->assertSuccessful();

    expect((string) $this->rate->refresh()->price)->toBe('46.0000')
        ->and($this->method->refresh()->live_synced_at)->not->toBeNull()
        ->and($this->method->live_sync_error)->toBeNull();
    Http::assertSent(fn ($request) => str_contains($request->url(), '/api/rating/')
        && $request['RateRequest']['Shipment']['ShipTo']['Address']['CountryCode'] === 'GB'
        && $request['RateRequest']['Shipment']['Package'][0]['PackageWeight']['Weight'] === '5');
});

it('keeps the old price and records the error when UPS has no matching service', function () {
    Http::fake([
        'wwwcie.ups.com/security/*' => Http::response(['access_token' => 'ups-token', 'expires_in' => 3600]),
        'wwwcie.ups.com/api/rating/*' => Http::response(zoneSyncUpsResponse('07', '40.00')),
    ]);

    $this->artisan('shipping:sync-live-rates')->assertSuccessful();

    expect((string) $this->rate->refresh()->price)->toBe('12.0000')
        ->and($this->method->refresh()->live_sync_error)->toContain('did not offer service 65');
});

it('leaves fixed-price methods untouched', function () {
    $this->method->update(['live_carrier_account_id' => null, 'live_service_code' => null]);
    Http::fake();

    $this->artisan('shipping:sync-live-rates')->assertSuccessful();

    expect((string) $this->rate->refresh()->price)->toBe('12.0000');
    Http::assertNothingSent();
});

it('lets the owner sync now from the zones page', function () {
    Http::fake([
        'wwwcie.ups.com/security/*' => Http::response(['access_token' => 'ups-token', 'expires_in' => 3600]),
        'wwwcie.ups.com/api/rating/*' => Http::response(zoneSyncUpsResponse('65', '20.00')),
    ]);

    $this->post(route('user.shipping.methods.sync-live', $this->method))->assertRedirect()->assertSessionHas('success');

    expect((string) $this->rate->refresh()->price)->toBe('24.0000');
});
