<?php

use App\Models\User;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->workspace = app(WorkspaceResolver::class)->current($this->owner);
    $this->zone = ShippingZone::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'North America', 'code' => 'NA', 'is_active' => true]);
    $this->zone->countries()->create(['workspace_id' => $this->workspace->id, 'country_code' => 'US']);
    $this->method = ShippingMethod::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'DHL Express', 'code' => 'dhl', 'type' => 'air', 'is_active' => true]);
});

it('uploads a sample DHL rate sheet, offers a template and removes the sample rates', function () {
    $this->actingAs($this->owner)->get(route('user.shipping.rate-sheets.create'))->assertOk()->assertSee('DHL Express');
    $this->actingAs($this->owner)->get(route('user.shipping.rate-sheets.template'))->assertOk()->assertDownload('shipping-rate-sheet-template.csv');

    $csv = UploadedFile::fake()->createWithContent('rates.csv', "country,min weight,max weight,price\nUS,0,0.5,28\nUS,0.5,1,34\nZZ,0,1,50\n");
    $this->actingAs($this->owner)->post(route('user.shipping.rate-sheets.store'), ['shipping_method_id' => $this->method->id, 'currency' => 'USD', 'is_sample' => '1', 'file' => $csv])
        ->assertRedirect(route('user.shipping.rate-sheets.create'))
        ->assertSessionHas('success', fn (string $message): bool => str_contains($message, '2 rate row(s)') && str_contains($message, 'ZZ'));
    expect(ShippingRate::query()->where('shipping_zone_id', $this->zone->id)->where('is_sample', true)->count())->toBe(2);

    $this->actingAs($this->owner)->delete(route('user.shipping.rate-sheets.samples.destroy'))->assertRedirect();
    expect(ShippingRate::query()->where('workspace_id', $this->workspace->id)->count())->toBe(0);
});

it('rejects a rate sheet for another workspace method or a wrong file type', function () {
    $this->actingAs($this->owner)->post(route('user.shipping.rate-sheets.store'), ['shipping_method_id' => $this->method->id, 'currency' => 'USD', 'file' => UploadedFile::fake()->create('rates.pdf', 10, 'application/pdf')])
        ->assertSessionHasErrors('file');

    $other = User::factory()->create();
    $this->actingAs($other)->post(route('user.shipping.rate-sheets.store'), ['shipping_method_id' => $this->method->id, 'currency' => 'USD', 'file' => UploadedFile::fake()->createWithContent('rates.csv', "country,min weight,max weight,price\nUS,0,1,10\n")])
        ->assertNotFound();
});

it('saves the SmartBox promotional settings per workspace', function () {
    $this->actingAs($this->owner)->put(route('user.commerce.pack-templates.smartbox'), ['enabled' => '1', 'headline' => 'Fill it up', 'subline' => 'Save more', 'messages' => "Free packing\n\n  Ships in 3 days  "])
        ->assertRedirect(route('user.commerce.pack-templates.index'));

    expect(data_get($this->workspace->fresh()->settings, 'commerce.smartbox'))->toEqual(['enabled' => true, 'headline' => 'Fill it up', 'subline' => 'Save more', 'messages' => ['Free packing', 'Ships in 3 days']]);
    $this->actingAs($this->owner)->get(route('user.commerce.pack-templates.index'))->assertOk()->assertSee('Fill it up');
});

it('shows sample rates on the zone page and saves zone charges and billing steps', function () {
    ShippingRate::query()->create(['workspace_id' => $this->workspace->id, 'shipping_zone_id' => $this->zone->id, 'shipping_method_id' => $this->method->id, 'min_weight_kg' => 0, 'max_weight_kg' => 1, 'price' => 20, 'price_per_kg' => 0, 'currency' => 'USD', 'is_active' => true, 'is_sample' => true]);
    $this->actingAs($this->owner)->get(route('user.shipping.zones.edit', $this->zone))->assertOk()->assertSee('Sample')->assertSee('Upload rate sheet');
    $this->actingAs($this->owner)->get(route('user.shipping.methods.edit', $this->method))->assertOk();

    $this->actingAs($this->owner)->put(route('user.shipping.zones.update', $this->zone), ['name' => 'North America', 'code' => 'NA', 'countries' => ['US'], 'is_active' => '1', 'fuel_surcharge_percent' => '12.5', 'extra_charge' => '3'])
        ->assertSessionHasNoErrors();
    expect((float) $this->zone->fresh()->fuel_surcharge_percent)->toBe(12.5)->and((float) $this->zone->fresh()->extra_charge)->toBe(3.0);
});
