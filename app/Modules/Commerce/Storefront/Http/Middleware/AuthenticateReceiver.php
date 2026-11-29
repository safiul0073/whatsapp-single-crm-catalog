<?php

namespace App\Modules\Commerce\Storefront\Http\Middleware;

use App\Modules\Commerce\Models\PaymentReceiver;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a payment receiver's bearer token for the store resolved from the request host.
 */
class AuthenticateReceiver
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = PersonalAccessToken::findToken((string) $request->bearerToken());
        abort_unless($token && $token->expires_at && $token->expires_at->isFuture() && $token->can('receiver'), 401);
        $receiver = $token->tokenable;
        abort_unless($receiver instanceof PaymentReceiver && $receiver->active && $receiver->workspace_id === $request->attributes->get('store_workspace')->id, 401);
        $receiver->withAccessToken($token);
        $request->attributes->set('store_receiver', $receiver);

        return $next($request);
    }
}
