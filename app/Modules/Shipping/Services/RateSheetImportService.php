<?php

namespace App\Modules\Shipping\Services;

use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Models\ShippingZone;
use App\Modules\Shipping\Models\ShippingZoneCountry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Loads a carrier's customer rate sheet (Excel or CSV) into the zone rates that checkout and Open Deals use.
 * Each row is matched to a zone by its country code, else by the zone name or code. A sheet replaces the
 * chosen method's rates in every zone it matched; zones it did not mention keep their rates.
 */
class RateSheetImportService
{
    public const TEMPLATE_HEADERS = ['country', 'zone', 'min weight', 'max weight', 'price', 'price per kg'];

    public function __construct(private RateChartImportService $parser) {}

    /**
     * @return array{imported: int, skipped: int, zones: int, unmatched: list<string>}
     */
    public function import(int $workspaceId, string $absolutePath, int $methodId, string $currency, bool $sample): array
    {
        $parsed = $this->parser->parse($absolutePath);
        $countryZones = ShippingZoneCountry::query()->where('workspace_id', $workspaceId)->pluck('shipping_zone_id', 'country_code')->mapWithKeys(fn ($zone, $code): array => [strtoupper((string) $code) => (int) $zone]);
        $zones = ShippingZone::query()->where('workspace_id', $workspaceId)->get(['id', 'name', 'code']);

        $byZone = [];
        $unmatched = [];
        $skipped = $parsed['skipped'];
        foreach ($parsed['rows'] as $row) {
            $zoneId = $row['country_code'] !== null ? ($countryZones[$row['country_code']] ?? null) : $this->zoneByName($zones, (string) $row['zone']);
            if (! $zoneId) {
                $unmatched[] = (string) ($row['country_code'] ?? $row['zone'] ?? '?');
                $skipped++;

                continue;
            }
            $band = $row['min_weight_kg'].'|'.($row['max_weight_kg'] ?? '');
            $byZone[$zoneId][$band] ??= $row;
        }
        if ($byZone === []) {
            throw ValidationException::withMessages(['file' => __('No rows matched your shipping zones. Use the zone countries (2-letter codes such as US) or the zone names in the sheet.')]);
        }

        $imported = 0;
        DB::transaction(function () use ($workspaceId, $methodId, $currency, $sample, $byZone, &$imported): void {
            ShippingRate::query()->where('workspace_id', $workspaceId)->where('shipping_method_id', $methodId)->whereIn('shipping_zone_id', array_keys($byZone))->delete();
            foreach ($byZone as $zoneId => $rows) {
                foreach ($rows as $row) {
                    ShippingRate::query()->create([
                        'workspace_id' => $workspaceId,
                        'shipping_zone_id' => $zoneId,
                        'shipping_method_id' => $methodId,
                        'min_weight_kg' => $row['min_weight_kg'] ?? 0,
                        'max_weight_kg' => $row['max_weight_kg'],
                        'price' => $row['price'] ?? 0,
                        'price_per_kg' => $row['price_per_kg'] ?? 0,
                        'currency' => strtoupper($currency),
                        'is_active' => true,
                        'is_sample' => $sample,
                    ]);
                    $imported++;
                }
            }
        });

        return ['imported' => $imported, 'skipped' => $skipped, 'zones' => count($byZone), 'unmatched' => array_values(array_unique($unmatched))];
    }

    private function zoneByName($zones, string $name): ?int
    {
        $name = strtolower(trim($name));
        if ($name === '') {
            return null;
        }

        return $zones->first(fn (ShippingZone $zone): bool => strtolower($zone->name) === $name || strtolower((string) $zone->code) === $name)?->id;
    }
}
