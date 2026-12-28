<?php

namespace App\Panels\User\Controllers\Api;

use App\Models\User;
use App\Modules\AuthApi\Http\Resources\Api\Owner\OwnerUserResource;
use App\Modules\AuthApi\Services\OtpDeliveryService;
use App\Panels\User\Controllers\ProfileController;
use App\Panels\User\Requests\Api\OwnerProfileRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** The panel's own profile, for the owner web app. Saving works the same way in both. */
class OwnerProfileController extends ProfileController
{
    public function show(Request $request, OtpDeliveryService $otp): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => [
            'user' => new OwnerUserResource($user),
            'bio' => $user->bio,
            'timezone' => $user->timezone ?: config('app.timezone', 'UTC'),
            'locale' => $user->locale ?: app()->getLocale(),
            'timezones' => timezone_identifiers_list(),
            'locales' => collect(glob(resource_path('lang/*.json')) ?: [])->map(fn (string $path): string => basename($path, '.json'))->values(),
            'two_factor' => [
                'available' => (bool) setting('enable_2fa_for_users', true),
                'required' => (bool) setting('require_2fa_for_users', false),
                'email' => $otp->mask('email', $user->email),
                'sms' => $user->phone ? $otp->mask('sms', $user->phone) : null,
            ],
        ]]);
    }

    public function save(OwnerProfileRequest $request): JsonResponse
    {
        $section = $request->validated('section');
        $phone = $request->user()->phone;

        match ($section) {
            'security' => $this->updateSecurity($request),
            'avatar' => $this->updateAvatar($request),
            'preferences' => $this->updatePreferences($request),
            default => $this->updateDetails($request),
        };

        if ($request->user()->phone !== $phone) {
            $request->user()->forceFill(['phone_verified_at' => null])->save();
        }

        return response()->json([
            'data' => ['user' => new OwnerUserResource($request->user())],
            'message' => $this->successMessage($section),
        ]);
    }

    public function sessions(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->sessionService->getActiveSessions($request->user()->id)->map(fn (object $session): array => [
            'id' => $this->publicId($session->id),
            'device' => $session->device,
            'browser' => $session->browser,
            'platform' => $session->platform,
            'ip_address' => $session->ip_address,
            'last_active_at' => $session->last_activity->toIso8601String(),
            'is_current' => $session->is_current,
        ])->values()]);
    }

    public function signOutDevice(Request $request, string $session): JsonResponse
    {
        $user = $request->user();
        $match = $this->sessionService->getActiveSessions($user->id)->first(fn (object $row): bool => $this->publicId($row->id) === $session);
        abort_if($match === null, 404);

        $this->sessionService->revokeSession($match->id, $user->id);
        $this->endRememberedLogins($user);

        return response()->json(['message' => __('That device is signed out.')]);
    }

    public function signOutOthers(Request $request): JsonResponse
    {
        $this->sessionService->revokeAllOtherSessions($request->user()->id, $request->session()->getId());
        $this->endRememberedLogins($request->user());

        return response()->json(['message' => __('All other devices are signed out.')]);
    }

    /** A session id is a login secret, so the app only ever sees a fingerprint of it. */
    protected function publicId(string $sessionId): string
    {
        return hash('sha256', $sessionId);
    }

    /** Without this, "keep me signed in" would sign the device straight back in. */
    protected function endRememberedLogins(User $user): void
    {
        $user->setRememberToken(Str::random(60));
        $user->save();
    }
}
