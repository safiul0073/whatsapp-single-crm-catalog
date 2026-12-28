<?php

namespace App\Modules\AuthApi\Services;

use App\Models\User;
use App\Modules\AuditLog\Services\AuditLogService;
use App\Modules\LoginActivity\Services\LoginActivityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Cookie login for the owner web app, including the 2FA step between password and session.
 */
class OwnerSessionService
{
    public const READY = 'ready';

    public const INACTIVE = 'account_inactive';

    public const EMAIL_UNVERIFIED = 'email_unverified';

    public const TWO_FACTOR_CHALLENGE = 'two_factor_required';

    public const TWO_FACTOR_SETUP = 'two_factor_setup_required';

    private const PENDING = 'owner_two_factor';

    private const VERIFIED = '2fa_verified';

    private const MAX_CODE_ATTEMPTS = 5;

    private const CODE_LOCK_SECONDS = 900;

    public function __construct(
        protected OtpDeliveryService $otp,
        protected AuditLogService $auditLog,
        protected LoginActivityService $loginActivity,
    ) {}

    public function state(Request $request): string
    {
        /** @var User $user */
        $user = $request->user();

        return match (true) {
            ! $user->is_active => self::INACTIVE,
            $this->needsChallenge($user) && ! $request->session()->get(self::VERIFIED) => self::TWO_FACTOR_CHALLENGE,
            ! $user->hasVerifiedEmail() => self::EMAIL_UNVERIFIED,
            $this->mustSetUpTwoFactor($user) => self::TWO_FACTOR_SETUP,
            default => self::READY,
        };
    }

    public function stateMessage(string $state): string
    {
        return match ($state) {
            self::INACTIVE => __('Your account is inactive.'),
            self::EMAIL_UNVERIFIED => __('Please verify your email address to continue.'),
            self::TWO_FACTOR_CHALLENGE => __('Enter your verification code to continue.'),
            self::TWO_FACTOR_SETUP => __('Two-factor authentication is required. Please set it up to continue.'),
            default => '',
        };
    }

    public function twoFactorAvailable(): bool
    {
        return (bool) setting('enable_2fa_for_users', true);
    }

    public function needsChallenge(User $user): bool
    {
        return $this->twoFactorAvailable() && $user->hasTwoFactorEnabled();
    }

    public function login(User $user, Request $request, bool $remember, bool $passedTwoFactor = false): void
    {
        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate();
        $request->session()->forget(self::PENDING);

        if ($passedTwoFactor) {
            $request->session()->put(self::VERIFIED, true);
        }

        $user->update(['last_login_at' => now(), 'last_login_ip' => $request->ip()]);
        $this->loginActivity->recordLogin(User::class, $user->id, $request);
        $this->auditLog->logCustom('login.owner', ['user_id' => $user->id, 'email' => $user->email]);
    }

    public function logout(Request $request): void
    {
        /** @var User $user */
        $user = $request->user();

        $this->loginActivity->recordLogout(User::class, $user->id, $request);
        $this->auditLog->logCustom('logout.owner', ['user_id' => $user->id, 'email' => $user->email]);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /**
     * Sends a sign-in code and remembers, in the session only, who it was for.
     *
     * @return array{channel: string, destination: string}
     */
    public function startChallenge(User $user, Request $request, bool $remember): array
    {
        $this->guardCodeAttempts($user);
        $delivery = $this->otp->destinationFor($request, $user, $user->otp_two_factor_channel);
        $this->otp->send(channel: $delivery['channel'], destination: $delivery['destination']);

        $request->session()->put(self::PENDING, [
            'user_id' => $user->getKey(),
            'remember' => $remember,
            'channel' => $delivery['channel'],
            'destination' => $delivery['destination'],
        ]);

        return $this->maskedDelivery($delivery);
    }

    /** @return array{channel: string, destination: string} */
    public function resendChallenge(Request $request): array
    {
        [$user, $pending] = $this->pending($request);

        return $this->startChallenge($user, $request, (bool) ($pending['remember'] ?? false));
    }

    public function completeChallenge(Request $request, string $code): User
    {
        [$user, $pending] = $this->pending($request);

        if (! isset($pending['channel'])) {
            throw ValidationException::withMessages(['otp' => __('Request a new code to continue.')]);
        }

        $this->guardCodeAttempts($user);
        RateLimiter::hit($this->codeKey($user), self::CODE_LOCK_SECONDS);
        $this->otp->verify($pending['channel'], $pending['destination'], $code);
        RateLimiter::clear($this->codeKey($user));

        if ($request->user()) {
            $request->session()->put(self::VERIFIED, true);
            $request->session()->forget(self::PENDING);
        } else {
            $this->login($user, $request, (bool) $pending['remember'], passedTwoFactor: true);
        }

        return $user;
    }

    /**
     * The user waiting to enter a code: either between password and session, or returning with a
     * "keep me signed in" cookie that has not passed 2FA in this session.
     *
     * @return array{0: User, 1: array<string, mixed>}
     */
    protected function pending(Request $request): array
    {
        $pending = (array) $request->session()->get(self::PENDING, []);
        $user = $request->user() ?? User::query()->find($pending['user_id'] ?? null);

        if (! $user instanceof User || ! $user->is_active || ! $this->needsChallenge($user)) {
            throw ValidationException::withMessages(['otp' => __('Your sign-in has expired. Please sign in again.')]);
        }

        return [$user, ($pending['user_id'] ?? null) === $user->getKey() ? $pending : []];
    }

    protected function mustSetUpTwoFactor(User $user): bool
    {
        return $this->twoFactorAvailable()
            && (bool) setting('require_2fa_for_users', false)
            && ! $user->hasConfirmedTwoFactor();
    }

    protected function guardCodeAttempts(User $user): void
    {
        if (RateLimiter::tooManyAttempts($this->codeKey($user), self::MAX_CODE_ATTEMPTS)) {
            throw ValidationException::withMessages(['otp' => __('Too many wrong codes. Try again in :minutes minutes.', [
                'minutes' => (int) ceil(RateLimiter::availableIn($this->codeKey($user)) / 60),
            ])])->status(429);
        }
    }

    protected function codeKey(User $user): string
    {
        return 'owner-two-factor:'.$user->getKey();
    }

    /**
     * @param  array{channel: string, destination: string}  $delivery
     * @return array{channel: string, destination: string}
     */
    protected function maskedDelivery(array $delivery): array
    {
        return [
            'channel' => $delivery['channel'],
            'destination' => $this->otp->mask($delivery['channel'], $delivery['destination']),
        ];
    }
}
