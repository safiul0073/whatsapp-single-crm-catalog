<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\PostalLookupRequest;
use App\Modules\Commerce\Services\PostalCodeLookupService;
use App\Modules\Commerce\Storefront\Services\StorefrontRegionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GeoController extends Controller
{
    public function postalLookup(PostalLookupRequest $request, PostalCodeLookupService $postal): JsonResponse
    {
        return response()->json(['data' => $postal->lookup($request->validated('country'), $request->validated('postal_code'))]);
    }

    /** The language and currency of `country`, or of the country found from the visitor's IP, or else their browser's `timezone`. */
    public function region(Request $request, StorefrontRegionService $regions): JsonResponse
    {
        $country = $request->filled('country') ? $request->string('country')->toString() : ($regions->detect($request) ?? $regions->countryForTimezone($request->string('timezone')->toString()));

        return response()->json(['data' => $regions->region($request->attributes->get('store_workspace')->id, $country)]);
    }
}
