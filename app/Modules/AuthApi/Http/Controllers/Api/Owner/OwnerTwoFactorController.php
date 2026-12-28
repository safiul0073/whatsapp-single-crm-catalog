<?php

namespace App\Modules\AuthApi\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\AuthApi\Http\Requests\Api\Owner\OwnerTwoFactorCodeRequest;
use App\Modules\AuthApi\Http\Requests\Api\V1\Auth\DisableTwoFactorRequest;
use App\Modules\AuthApi\Http\Requests\Api\V1\Auth\SetupOtpTwoFactorRequest;
use App\Modules\AuthApi\Http\Resources\Api\Owner\OwnerUserResource;
use App\Modules\AuthApi\Services\OtpDeliveryService;
use App\Modules\AuthApi\Services\OwnerSessionService;
use App\Modules\Shared\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class OwnerTwoFactorController extends Controller
{
    use ApiResponse;

    private const SETUP = 'owner_two_factor_setup';

    public function __construct(
        protected OwnerSessionService $sessions,
        protected OtpDeliveryService $otp,
    ) {}

    public function verify(OwnerTwoFactorCodeRequest $request): JsonResponse
    {
        $user = $this->sessions->completeChallenge($request, $request->validated('otp'));

        return $this->successResponse([
            'state' => $this->sessions->state($request),
            'user' => new OwnerUserResource($user),
        ]);
    }

    public function resend(Request $request): JsonResponse
    {
        return $this->successResponse(['delivery' => $this->sessions->resendChallenge($request)], __('We sent a new code.'));
    }

    public function setup(SetupOtpTwoFactorRequest $request): JsonResponse
    {
        abort_unless($this->sessions->twoFactorAvailable(), 404);
        $delivery = $this->otp->destinationFor($request, $request->user(), $request->validated('channel'));
        $this->otp->send(channel: $delivery['channel'], destination: $delivery['destination'], purpose: 'two-factor setup');
        $request->session()->put(self::SETUP, $delivery);

        return $this->successResponse(['delivery' => [
            'channel' => $delivery['channel'],
            'destination' => $this->otp->mask($delivery['channel'], $delivery['destination']),
        ]]);
    }

    public function confirm(OwnerTwoFactorCodeRequest $request): JsonResponse
    {
        $delivery = $request->session()->get(self::SETUP);

        if (! is_array($delivery)) {
            throw ValidationException::withMessages(['otp' => __('Two-factor setup session has expired. Please try again.')]);
        }

        $this->otp->verify($delivery['channel'], $delivery['destination'], $request->validated('otp'));
        $request->user()->forceFill([
            'otp_two_factor_enabled' => true,
            'otp_two_factor_channel' => $delivery['channel'],
        ])->save();
        $request->session()->forget(self::SETUP);
        $request->session()->put('2fa_verified', true);

        return $this->successResponse(['user' => new OwnerUserResource($request->user())], __('Two-factor authentication has been enabled.'));
    }

    public function disable(DisableTwoFactorRequest $request): JsonResponse
    {
        if (! Hash::check($request->validated('password'), $request->user()->password)) {
            throw ValidationException::withMessages(['password' => __('The provided password is incorrect.')]);
        }

        $request->user()->forceFill(['otp_two_factor_enabled' => false, 'otp_two_factor_channel' => null])->save();
        $request->session()->forget('2fa_verified');

        return $this->successResponse(['user' => new OwnerUserResource($request->user())], __('Two-factor authentication has been disabled.'));
    }
}
