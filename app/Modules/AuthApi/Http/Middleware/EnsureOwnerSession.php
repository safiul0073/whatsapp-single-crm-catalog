<?php

namespace App\Modules\AuthApi\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The owner web app signs in with a cookie session. Sanctum only starts one for the hosts in
 * SANCTUM_STATEFUL_DOMAINS, so calls from anywhere else stop here.
 */
class EnsureOwnerSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return response()->json([
                'message' => __('This address is not allowed to use the owner app.'),
                'code' => 'origin_not_allowed',
            ], 403);
        }

        return $next($request);
    }
}
