<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Currencies\Models\Currency;
use App\Modules\Currencies\Services\VisitorCurrencyService;
use DateTimeZone;
use Illuminate\Http\Request;
use IntlTimeZone;
use libphonenumber\PhoneNumberUtil;

/** Finds a storefront visitor's country, and the language and display currency that go with it. */
class StorefrontRegionService
{
    /** Storefront language => countries that see it first. Every other country starts in English. */
    private const LANGUAGE_COUNTRIES = [
        'bn' => ['BD'],
        'es' => ['ES', 'MX', 'AR', 'CO', 'CL', 'PE', 'VE', 'EC', 'GT', 'CU', 'BO', 'DO', 'HN', 'PY', 'SV', 'NI', 'CR', 'PA', 'UY', 'PR', 'GQ'],
        'pt' => ['PT', 'BR', 'AO', 'MZ', 'CV', 'GW', 'ST', 'TL'],
        'ar' => ['AE', 'SA', 'QA', 'KW', 'BH', 'OM', 'JO', 'EG', 'MA', 'DZ', 'TN', 'LY', 'IQ', 'LB', 'PS', 'SY', 'YE', 'SD', 'MR'],
    ];

    public function __construct(private VisitorCurrencyService $currencies) {}

    public function detect(Request $request): ?string
    {
        // Behind the storefront, the request's own IP and edge headers describe the storefront server.
        if ($request->attributes->get('storefront_platform') === true) {
            return $this->known($request->header('X-Client-Country'))
                ?? $this->known($this->currencies->countryForIp(trim((string) $request->header('X-Storefront-Client-IP', ''))));
        }

        return $this->known($this->currencies->country($request));
    }

    /** The country a browser time zone such as `Asia/Dhaka` belongs to; null for zones without one, such as UTC. */
    public function countryForTimezone(string $timezone): ?string
    {
        if (! preg_match('#^[A-Za-z0-9_+\-]+(/[A-Za-z0-9_+\-]+){1,2}$#', $timezone)) {
            return null;
        }
        if (class_exists(IntlTimeZone::class)) {
            // Also knows the older names some browsers send, such as Asia/Calcutta.
            return $this->known(IntlTimeZone::getRegion($timezone));
        }

        return in_array($timezone, DateTimeZone::listIdentifiers(), true) ? $this->known((new DateTimeZone($timezone))->getLocation()['country_code'] ?? null) : null;
    }

    /**
     * Amounts stay in the store currency; `rate` only converts them for display and is 1 when no rate is known.
     *
     * @return array{country: ?string, locale: string, currency: string, rate: float, store_currency: string}
     */
    public function region(int $workspace, ?string $country): array
    {
        $country = $this->known($country);
        $store = strtoupper(StoreOrderSetting::forWorkspace($workspace)->currency);
        $local = $country ? $this->currencies->currencyForCountry($country) : null;
        $rates = $local && $local !== $store
            ? Currency::active()->whereIn('code', [$local, $store])->where('exchange_rate', '>', 0)->pluck('exchange_rate', 'code')
            : collect();
        $convertible = $rates->count() === 2;

        return [
            'country' => $country,
            'locale' => $this->locale($country),
            'currency' => $convertible ? $local : $store,
            'rate' => $convertible ? round((float) $rates[$local] / (float) $rates[$store], 8) : 1.0,
            'store_currency' => $store,
        ];
    }

    private function locale(?string $country): string
    {
        foreach (self::LANGUAGE_COUNTRIES as $locale => $countries) {
            if (in_array($country, $countries, true)) {
                return $locale;
            }
        }

        return 'en';
    }

    private function known(mixed $country): ?string
    {
        $code = CountryPricingService::normalize($country);

        return $code && in_array($code, PhoneNumberUtil::getInstance()->getSupportedRegions(), true) ? $code : null;
    }
}
