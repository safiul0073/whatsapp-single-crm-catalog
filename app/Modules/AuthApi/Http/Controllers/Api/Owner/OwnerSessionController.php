<?php

namespace App\Modules\AuthApi\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Mail\AccountLockedMail;
use App\Models\User;
use App\Modules\AuthApi\Http\Requests\Api\V1\Auth\ForgotPasswordRequest;
use App\Modules\AuthApi\Http\Resources\Api\Owner\OwnerUserResource;
use App\Modules\AuthApi\Notifications\OwnerResetPasswordNotification;
use App\Modules\AuthApi\Services\OwnerSessionService;
use App\Modules\LoginActivity\Services\LoginActivityService;
use App\Modules\Shared\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OwnerSessionController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected OwnerSessionService $sessions,
        protected LoginActivityService $loginActivity,
    ) {}

    /** What the sign-in screen needs before anyone is signed in. Also sets the CSRF cookie. */
    public function config(): JsonResponse
    {
        $siteKey = trim((string) setting('plugin_turnstile_site_key', ''));

        return $this->successResponse([
            'name' => (string) setting('site_name', config('app.name')),
            'logo_url' => setting('site_logo') ? media_url(setting('site_logo')) : null,
            'primary_color' => setting('primary_color'),
            'recaptcha_site_key' => (bool) setting('plugin_turnstile_enabled', false) && $siteKey !== '' ? $siteKey : null,
            'classic_url' => route('user.dashboard'),
        ]);
    }

    public function store(LoginRequest $request): JsonResponse
    {
        $email = $request->string('email')->lower()->toString();
        $throttleKey = Str::transliterate($email.'|'.$request->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $this->loginActivity->recordLockout(User::class, $request);
            $seconds = RateLimiter::availableIn($throttleKey);
            Mail::to($email)->queue(new AccountLockedMail($email, $request->ip(), (int) ceil($seconds / 60)));

            throw ValidationException::withMessages([
                'email' => __('Too many login attempts. Please try again in :seconds seconds.', ['seconds' => $seconds]),
            ])->status(429);
        }

        $user = User::query()->where('email', $email)->first();

        if (! $user || ! Hash::check($request->string('password')->toString(), $user->password)) {
            RateLimiter::hit($throttleKey);
            $this->loginActivity->recordFailed(User::class, $request, ['email' => $email]);

            throw ValidationException::withMessages(['email' => __('Invalid credentials.')]);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages(['email' => __('Your account is inactive.')]);
        }

        RateLimiter::clear($throttleKey);

        if ($this->sessions->needsChallenge($user)) {
            return $this->successResponse([
                'state' => OwnerSessionService::TWO_FACTOR_CHALLENGE,
                'delivery' => $this->sessions->startChallenge($user, $request, $request->boolean('remember')),
            ]);
        }

        $this->sessions->login($user, $request, $request->boolean('remember'));

        return $this->sessionResponse($request);
    }

    public function show(Request $request): JsonResponse
    {
        return $this->sessionResponse($request);
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->sessions->logout($request);

        return $this->successResponse([], __('You have been logged out successfully.'));
    }

    /** Answers the same way whether or not the address has an account. */
    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        Password::broker('users')->sendResetLink(
            ['email' => $request->string('email')->lower()->toString()],
            function (User $user, string $token): void {
                $user->notify(new OwnerResetPasswordNotification($token));
            },
        );

        return $this->successResponse([], __('If this email has an account, a reset link is on its way.'));
    }

    public function resendVerification(Request $request): JsonResponse
    {
        if (! $request->user()->hasVerifiedEmail()) {
            $request->user()->sendEmailVerificationNotification();
        }

        return $this->successResponse([], __('A new verification link has been sent to your email address.'));
    }

    protected function sessionResponse(Request $request): JsonResponse
    {
        $state = $this->sessions->state($request);

        return $this->successResponse([
            'state' => $state,
            'user' => $state === OwnerSessionService::TWO_FACTOR_CHALLENGE ? null : new OwnerUserResource($request->user()),
        ]);
    }
}
