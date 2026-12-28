<?php

namespace App\Http\Middleware;

use App\Modules\PlansSubscriptions\Services\PlanFeatureGate;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Subscription and plan limits for the owner API. Its routes carry the same names as the panel's
 * ("api.v1.owner.commerce.orders.index" is "user.commerce.orders.index"), so one set of rules covers both.
 */
class EnsureOwnerAccess
{
    public const ROUTE_PREFIX = 'api.v1.owner.';

    public function __construct(
        protected SubscriptionAccessService $subscriptions,
        protected PlanFeatureGate $plans,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $workspaceId = (int) $request->attributes->get('mobile_workspace_id');
        $routeName = 'user.'.Str::after((string) $request->route()?->getName(), self::ROUTE_PREFIX);

        if (! $this->subscriptions->canUseServices($workspaceId)
            && ! EnsureSubscriptionUsable::allowsWhileExpired($routeName, $request->isMethodSafe())) {
            return $this->deny('subscription_expired', __(SubscriptionAccessService::EXPIRED_MESSAGE));
        }

        $feature = $this->plans->deniedFeatureLabel($workspaceId, $routeName);

        if ($feature !== null) {
            return $this->deny('plan_feature', __("Your current plan doesn't include :feature. Upgrade to unlock it.", ['feature' => $feature]));
        }

        return $next($request);
    }

    protected function deny(string $code, string $message): Response
    {
        return response()->json(['message' => $message, 'code' => $code], 403);
    }
}
