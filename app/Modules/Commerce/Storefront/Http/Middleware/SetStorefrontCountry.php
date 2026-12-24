<?php

namespace App\Modules\Commerce\Storefront\Http\Middleware;

use App\Modules\Commerce\Models\PriceCountry;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Commerce\Storefront\Services\StorefrontRegionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Prices this request for the visitor's country. The storefront sends the country it detected or the customer
 * chose; the mobile app does not, so its country comes from the phone's IP once the store has country prices.
 */
class SetStorefrontCountry
{
    public function __construct(private CountryPricingService $pricing, private StorefrontRegionService $regions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $country = CountryPricingService::normalize($request->header('X-Store-Country'));
        if ($country === null && $request->attributes->get('storefront_platform') !== true
            && PriceCountry::query()->where('workspace_id', $request->attributes->get('store_workspace')->id)->exists()) {
            $country = $this->regions->detect($request);
        }
        $this->pricing->useCountry($country);

        return $next($request);
    }
}
