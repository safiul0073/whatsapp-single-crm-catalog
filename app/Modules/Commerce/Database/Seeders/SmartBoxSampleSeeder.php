<?php

namespace App\Modules\Commerce\Database\Seeders;

use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Storefront\Models\PackTemplate;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingZone;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Database\Seeder;

/**
 * SmartBox levels from 1 kg to 100 kg and temporary DHL-style sample rates for every shipping zone, so Open
 * Deals can be built and tested before the official DHL price list arrives. Sample rates are flagged
 * `is_sample` and never price a live checkout. Safe to run again: existing boxes and rates are kept.
 *
 * php artisan db:seed --class="App\Modules\Commerce\Database\Seeders\SmartBoxSampleSeeder"
 */
class SmartBoxSampleSeeder extends Seeder
{
    /** @var array<string, string> */
    private const LEVELS = ['1' => 'Starter box', '2' => 'Mini box', '5' => 'Small box', '10' => 'Medium box', '20' => 'Large box', '30' => 'Bulk box', '50' => 'Jumbo box', '100' => 'Mega box'];

    /**
     * Weight bands with a base price and a price per chargeable kg, before the zone multiplier.
     *
     * @var list<array{0: float, 1: float, 2: float, 3: float}>
     */
    private const SLABS = [[0, 0.5, 26, 0], [0.5, 1, 32, 0], [1, 2, 40, 0], [2, 5, 22, 9.5], [5, 10, 30, 7.8], [10, 20, 44, 6.4], [20, 50, 70, 5.2], [50, 100, 110, 4.4]];

    public function run(): void
    {
        $workspace = Workspace::query()->find(config('commerce-demo.workspace_id')) ?? Workspace::query()->first();
        if (! $workspace) {
            $this->command?->warn('SmartBox sample skipped: no workspace found.');

            return;
        }

        $this->levels($workspace->id);
        $method = ShippingMethod::query()->firstOrCreate(
            ['workspace_id' => $workspace->id, 'code' => 'dhl-express-sample'],
            ['name' => 'DHL Express (sample rates)', 'carrier' => 'DHL', 'type' => 'air', 'description' => 'Temporary sample rates until the official DHL price list is uploaded.', 'estimated_delivery_min_days' => 3, 'estimated_delivery_max_days' => 6, 'round_up_to_kg' => 0.5, 'is_active' => true],
        );
        $currency = StoreOrderSetting::forWorkspace($workspace->id)->currency;
        $zones = ShippingZone::query()->where('workspace_id', $workspace->id)->orderBy('id')->get();
        foreach ($zones as $index => $zone) {
            if (ShippingRate::query()->where('shipping_zone_id', $zone->id)->where('shipping_method_id', $method->id)->exists()) {
                continue;
            }
            $multiplier = 1 + 0.12 * ($index % 4);
            foreach (self::SLABS as [$min, $max, $price, $perKg]) {
                ShippingRate::query()->create([
                    'workspace_id' => $workspace->id,
                    'shipping_zone_id' => $zone->id,
                    'shipping_method_id' => $method->id,
                    'min_weight_kg' => $min,
                    'max_weight_kg' => $max,
                    'price' => round($price * $multiplier, 2),
                    'price_per_kg' => round($perKg * $multiplier, 2),
                    'currency' => $currency,
                    'is_active' => true,
                    'is_sample' => true,
                ]);
            }
        }

        $this->command?->info("SmartBox sample ready for workspace {$workspace->id}: ".count(self::LEVELS).' levels, sample rates for '.$zones->count().' zone(s).');
    }

    private function levels(int $workspaceId): void
    {
        $existing = PackTemplate::query()->where('workspace_id', $workspaceId)->whereNotNull('max_weight_kg')->pluck('max_weight_kg')->map(fn ($kg): string => (string) (float) $kg)->all();
        $position = 0;
        foreach (self::LEVELS as $kg => $name) {
            $position += 10;
            if (in_array((string) (float) $kg, $existing, true)) {
                continue;
            }
            PackTemplate::query()->create(['workspace_id' => $workspaceId, 'name' => $name, 'published' => true, 'position' => $position, 'max_weight_kg' => (float) $kg, 'product_ids' => []]);
        }
    }
}
