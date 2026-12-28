<?php

use App\Http\Middleware\EnsureOwnerAccess;
use App\Http\Middleware\EnsurePlanIncludesFeature;
use App\Http\Middleware\EnsureSubscriptionUsable;
use App\Http\Middleware\EnsureTwoFactorAuthenticated;
use App\Http\Middleware\PanelAccess;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ShareImpersonation;
use App\Modules\AuthApi\Http\Middleware\EnsureOwnerAccountReady;
use App\Modules\AuthApi\Http\Middleware\EnsureOwnerSession;
use App\Modules\Commerce\Storefront\Http\Middleware\AuthenticatePlatform;
use App\Modules\Workspaces\Http\Middleware\ResolveMobileWorkspace;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;

$webMiddleware = [
    SetLocale::class,
    ShareImpersonation::class,
];

$trustedProxyHeaders = Request::HEADER_X_FORWARDED_FOR
    | Request::HEADER_X_FORWARDED_HOST
    | Request::HEADER_X_FORWARDED_PORT
    | Request::HEADER_X_FORWARDED_PROTO;

$csrfExcept = [
    'webhooks/channels/*',
    'webhooks/meta/*',
    'webhooks/whatsapp/*',
    'widgets/chatbot/*',
];

$middlewareAliases = [
    'panel' => PanelAccess::class,
    'role' => RoleMiddleware::class,
    'permission' => PermissionMiddleware::class,
    '2fa' => EnsureTwoFactorAuthenticated::class,
    'subscription.usable' => EnsureSubscriptionUsable::class,
    'plan.feature' => EnsurePlanIncludesFeature::class,
    'owner.ready' => EnsureOwnerAccountReady::class,
];

$isAdminRequest = static fn (Request $request): bool => $request->is('admin')
    || $request->is('admin/*');

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) use (
        $csrfExcept,
        $isAdminRequest,
        $middlewareAliases,
        $trustedProxyHeaders,
        $webMiddleware
    ): void {
        $middleware->web(append: $webMiddleware);

        $middleware->trustProxies(
            at: '*',
            headers: $trustedProxyHeaders
        );

        $middleware->validateCsrfTokens(except: $csrfExcept);
        $middleware->alias($middlewareAliases);

        // Storefront limits count each shopper, which is only known once the storefront server is recognised.
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: AuthenticatePlatform::class);

        // Owner web app (owner_web): cookie login, then the store named in the URL.
        $middleware->group('owner.session', [EnsureFrontendRequestsAreStateful::class, EnsureOwnerSession::class]);
        $middleware->group('owner.account', ['owner.session', 'auth:web', EnsureOwnerAccountReady::class, SetLocale::class]);
        $middleware->group('owner.store', ['owner.account', ResolveMobileWorkspace::class, EnsureOwnerAccess::class]);
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: EnsureFrontendRequestsAreStateful::class);

        $middleware->redirectUsersTo(function (Request $request) use ($isAdminRequest): string {
            return $isAdminRequest($request)
                ? route('admin.dashboard')
                : route('user.dashboard');
        });

        $middleware->redirectGuestsTo(function (Request $request) use ($isAdminRequest): string {
            return $isAdminRequest($request)
                ? route('admin.login')
                : route('login');
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['code', 'grant', 'session_binding']);
    })->create();

$app->useLangPath(resource_path('lang'));

return $app;
