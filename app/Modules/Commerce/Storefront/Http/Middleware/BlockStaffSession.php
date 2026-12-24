<?php

namespace App\Modules\Commerce\Storefront\Http\Middleware;

use App\Modules\Commerce\Storefront\Services\StaffCustomerLoginService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps actions only the customer may take (credentials, consent, payouts, reviews) out of staff sessions.
 */
class BlockStaffSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->attributes->get('store_customer')?->currentAccessToken();
        abort_if($token?->can(StaffCustomerLoginService::ABILITY), 403, 'Only the customer can do this. You are logged in as store staff.');

        return $next($request);
    }
}
