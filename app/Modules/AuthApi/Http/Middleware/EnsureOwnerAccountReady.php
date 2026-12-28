<?php

namespace App\Modules\AuthApi\Http\Middleware;

use App\Modules\AuthApi\Services\OwnerSessionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the web panel's account rules to the owner app: active account, verified email and 2FA.
 * Pass "setup" to let a user who still has to turn 2FA on reach the setup routes, or "email" to let
 * one with an unconfirmed address correct it.
 */
class EnsureOwnerAccountReady
{
    public function __construct(protected OwnerSessionService $sessions) {}

    public function handle(Request $request, Closure $next, string $mode = 'full'): Response
    {
        $state = $this->sessions->state($request);

        if ($state === OwnerSessionService::READY
            || ($mode === 'setup' && $state === OwnerSessionService::TWO_FACTOR_SETUP)
            || ($mode === 'email' && $state === OwnerSessionService::EMAIL_UNVERIFIED)) {
            return $next($request);
        }

        return response()->json([
            'message' => $this->sessions->stateMessage($state),
            'code' => $state,
        ], 403);
    }
}
