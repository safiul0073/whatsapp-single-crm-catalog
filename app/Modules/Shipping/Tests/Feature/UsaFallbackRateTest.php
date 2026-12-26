<?php

use App\Models\User;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingZone;
use App\Modules\Shipping\Services\ShippingCalculatorService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->workspace = app(WorkspaceResolver::class)->current($this->owner);
    StoreOrderSetting::forWorkspace($this->workspace->id)->update(['currency' => 'USD']);
    $this->usa = usaFallbackZone($this->workspace, 'US');
    $this->usa->update(['fuel_surcharge_percent' => 10, 'extra_charge' => 3]);
    usaFallbackRate($this->workspace, $this->usa, 60, ['max_weight_kg' => 15]);
});

function usaFallbackZone(Workspace $workspace, string $country): ShippingZone
{
    $zone = ShippingZone::query()->create(['workspace_id' => $workspace->id, 'name' => $country, 'code' => $country, 'is_active' => true]);
    $zone->countries()->create(['workspace_id' => $workspace->id, 'country_code' => $country]);

    return $zone;
}

/** @param  array<string, mixed>  $extra */
function usaFallbackRate(Workspace $workspace, ShippingZone $zone, float $price, array $extra = []): ShippingRate
{
    $method = ShippingMethod::query()->firstOrCreate(['workspace_id' => $workspace->id, 'code' => 'air'], ['name' => 'Air', 'type' => 'air', 'is_active' => true]);

    return ShippingRate::query()->create(['workspace_id' => $workspace->id, 'shipping_zone_id' => $zone->id, 'shipping_method_id' => $method->id, 'min_weight_kg' => 0, 'max_weight_kg' => 100, 'price' => $price, 'price_per_kg' => 0, 'currency' => 'USD', 'is_active' => true, 'is_sample' => false, ...$extra]);
}

/** @return list<float> */
function usaFallbackPrices(Workspace $workspace, string $country, float $kg = 2, bool $sample = false): array
{
    $service = app(ShippingCalculatorService::class);

    return $service->getAvailableRates($workspace->fresh(), $country, ['total_physical_weight_kg' => $kg, 'total_volumetric_air_kg' => $kg, 'total_volumetric_sea_kg' => $kg], $sample)
        ->map(fn (ShippingRate $rate): float => $service->rateTotal($rate))->all();
}

function useUsaFallback(Workspace $workspace): void
{
    $workspace->forceFill(['settings' => [...$workspace->settings ?? [], 'shipping' => ['usa_fallback' => true]]])->save();
}

it('leaves a country without rates unpriced until the store turns the USA rate on', function () {
    $europe = usaFallbackZone($this->workspace, 'DE');
    expect(usaFallbackPrices($this->workspace, 'BR'))->toBe([])->and(usaFallbackPrices($this->workspace, 'DE'))->toBe([]);

    useUsaFallback($this->workspace);

    // 60 plus the USA zone's 10% surcharge and 3.00 extra charge.
    expect(usaFallbackPrices($this->workspace, 'US'))->toBe([69.0])
        ->and(usaFallbackPrices($this->workspace, 'BR'))->toBe([69.0])
        ->and(usaFallbackPrices($this->workspace, 'br'))->toBe([69.0])
        ->and(usaFallbackPrices($this->workspace, 'DE'))->toBe([69.0]);

    usaFallbackRate($this->workspace, $europe, 25, ['max_weight_kg' => 5]);
    expect(usaFallbackPrices($this->workspace, 'DE', 5))->toBe([25.0])
        ->and(usaFallbackPrices($this->workspace, 'DE', 6))->toBe([69.0])
        ->and(usaFallbackPrices($this->workspace, 'DE', 16))->toBe([])
        ->and(usaFallbackPrices($this->workspace, 'BR', 16))->toBe([]);
});

it('uses the USA rate instead of a sample rate or a rate in another currency', function () {
    usaFallbackRate($this->workspace, usaFallbackZone($this->workspace, 'DE'), 25, ['is_sample' => true]);
    usaFallbackRate($this->workspace, usaFallbackZone($this->workspace, 'GB'), 30, ['currency' => 'GBP']);
    expect(usaFallbackPrices($this->workspace, 'DE', sample: true))->toBe([25.0]);

    useUsaFallback($this->workspace);

    expect(usaFallbackPrices($this->workspace, 'DE', sample: true))->toBe([69.0])
        ->and(usaFallbackPrices($this->workspace, 'GB'))->toBe([69.0])
        ->and(usaFallbackPrices($this->workspace, 'DE', 20, true))->toBe([25.0])
        ->and(usaFallbackPrices($this->workspace, 'DE', 20))->toBe([]);
});

it('never prices a country whose zone is switched off, nor uses a switched off USA zone', function () {
    useUsaFallback($this->workspace);
    $zone = usaFallbackZone($this->workspace, 'DE');
    $this->actingAs($this->owner)->put(route('user.shipping.zones.update', $zone), ['name' => 'DE', 'countries' => ['DE'], 'is_active' => '0'])->assertSessionHasNoErrors();
    expect($zone->fresh()->is_active)->toBeFalse()->and(usaFallbackPrices($this->workspace, 'DE'))->toBe([])->and(usaFallbackPrices($this->workspace, 'BR'))->toBe([69.0]);

    $this->get(route('user.shipping.zones.edit', $zone))->assertOk()->assertSeeInOrder(['type="hidden" name="is_active" value="0"', 'type="checkbox" name="is_active" value="1"'], false);

    $this->usa->update(['is_active' => false]);
    expect(usaFallbackPrices($this->workspace, 'BR'))->toBe([]);
});

it('saves the switch on the shipping settings page for that store only', function () {
    $this->workspace->forceFill(['settings' => ['commerce' => ['smartbox' => ['headline' => 'Fill it up']]]])->save();
    $other = app(WorkspaceResolver::class)->current(User::factory()->create());
    usaFallbackRate($other, usaFallbackZone($other, 'US'), 40);
    $save = fn (array $data) => $this->actingAs($this->owner)->put(route('user.shipping.settings.update'), ['default_packaging_weight_kg' => '0', ...$data])->assertSessionHasNoErrors();

    $save(['usa_fallback' => '1']);
    expect($this->workspace->fresh()->settings)->toEqual(['commerce' => ['smartbox' => ['headline' => 'Fill it up']], 'shipping' => ['usa_fallback' => true]])
        ->and(usaFallbackPrices($this->workspace, 'BR'))->toBe([69.0])
        ->and(usaFallbackPrices($other, 'BR'))->toBe([]);
    expect($this->get(route('user.shipping.settings'))->assertOk()->getContent())->toMatch('/name="usa_fallback"[^>]*checked/');

    $save([]);
    expect(usaFallbackPrices($this->workspace, 'BR'))->toBe([]);
    expect($this->get(route('user.shipping.settings'))->assertOk()->getContent())->not->toMatch('/name="usa_fallback"[^>]*checked/');
});
