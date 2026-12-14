<?php

namespace App\Modules\Shipping\Services\Rates;

use App\Modules\Shipping\Models\Shipment;
use App\Modules\Shipping\Models\ShipmentCarton;
use App\Modules\Shipping\Models\ShippingMethod;
use App\Modules\Shipping\Models\ShippingRate;
use App\Modules\Shipping\Services\Carriers\UpsRateClient;
use App\Modules\Shipping\Services\ShippingAuditService;
use App\Modules\Shipping\Services\ShippingMoney;
use Illuminate\Support\Collection;
use RuntimeException;
use Throwable;

/**
 * Refreshes the storefront zone rate table from the UPS Rating API: one quote per zone weight bracket,
 * priced at the bracket's top weight, plus the method's markup. Checkout keeps reading the table.
 */
class UpsZoneRateSync
{
    public function __construct(private UpsRateClient $ups, private ShippingAuditService $audit) {}

    /**
     * @return Collection<int, ShippingMethod>
     */
    public function liveMethods(?int $workspaceId = null): Collection
    {
        return ShippingMethod::query()
            ->with('liveCarrierAccount')
            ->where('is_active', true)
            ->whereNotNull('live_carrier_account_id')
            ->whereNotNull('live_service_code')
            ->when($workspaceId !== null, fn ($query) => $query->where('workspace_id', $workspaceId))
            ->get();
    }

    /**
     * @return array{updated: int, failed: int}
     */
    public function syncMethod(ShippingMethod $method): array
    {
        $account = $method->liveCarrierAccount;
        if (! $account || $account->carrier !== 'ups' || ! $account->isReadyForLiveRates()) {
            $method->update(['live_sync_error' => 'The UPS account is missing, inactive or not ready for live rates.']);

            return ['updated' => 0, 'failed' => 0];
        }

        $rates = ShippingRate::query()
            ->with('zone.countries')
            ->where('shipping_method_id', $method->id)
            ->where('is_active', true)
            ->where('is_sample', false)
            ->get();

        $updated = 0;
        $errors = [];
        foreach ($rates as $rate) {
            try {
                $old = (string) $rate->price;
                $rate->update(['price' => $this->price($method, $rate), 'price_per_kg' => 0]);
                $updated++;
                if ($old !== (string) $rate->price) {
                    $this->audit->record($method->workspace_id, 'live_rate_synced', "UPS rate for {$rate->zone->name} ({$this->bracket($rate)}) is now {$rate->price} {$rate->currency}", null, ['price' => $old], ['price' => (string) $rate->price]);
                }
            } catch (Throwable $exception) {
                $errors[] = $rate->zone->name.' ('.$this->bracket($rate).'): '.$exception->getMessage();
            }
        }

        $method->update([
            'live_synced_at' => now(),
            'live_sync_error' => $errors === [] ? null : mb_substr(implode(' | ', $errors), 0, 255),
        ]);

        return ['updated' => $updated, 'failed' => count($errors)];
    }

    private function price(ShippingMethod $method, ShippingRate $rate): string
    {
        $zone = $rate->zone;
        $country = $zone->quote_country_code ?: $zone->countries->first()?->country_code;
        if (! $country) {
            throw new RuntimeException('The zone has no country to quote.');
        }

        $weight = $rate->max_weight_kg !== null ? (float) $rate->max_weight_kg : (float) $rate->min_weight_kg + 1;
        $currency = strtoupper((string) $rate->currency);
        $shipment = new Shipment([
            'workspace_id' => $method->workspace_id,
            'reference' => 'ZONE-'.$zone->id.'-'.$rate->id,
            'country_code' => strtoupper($country),
            'postal_code' => $zone->quote_postal_code,
            'address_type' => 'residential',
            'currency' => $currency,
        ]);
        $shipment->setRelation('cartons', collect([new ShipmentCarton([
            'quantity' => 1,
            'actual_weight_kg' => max(0.1, $weight),
            'length_cm' => 10,
            'width_cm' => 10,
            'height_cm' => 10,
        ])]));

        $quote = collect($this->ups->rates($method->liveCarrierAccount, $shipment))
            ->firstWhere('service_code', $method->live_service_code);
        if (! $quote) {
            throw new RuntimeException('UPS did not offer service '.$method->live_service_code.' for '.$country.'.');
        }
        if ($quote['status'] !== 'verified') {
            throw new RuntimeException('UPS quoted in '.$quote['currency'].'; set the exchange rate on the UPS account.');
        }

        $precision = ShippingMoney::precision($currency);
        $total = ShippingMoney::sum([$quote['base_rate'], ...array_column($quote['charges'], 'amount')], 6);
        $total = ShippingMoney::convert($total, $quote['exchange_rate'], $precision);
        $markup = ShippingMoney::percentOf($total, $method->live_markup_percent ?? 0, $precision);

        return ShippingMoney::sum([$total, $markup, $method->live_markup_fixed ?? 0], $precision);
    }

    private function bracket(ShippingRate $rate): string
    {
        return (float) $rate->min_weight_kg.'-'.($rate->max_weight_kg !== null ? (float) $rate->max_weight_kg : '∞').' kg';
    }
}
