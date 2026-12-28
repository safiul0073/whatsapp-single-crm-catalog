<?php

namespace App\Modules\AuthApi\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\AuthApi\Http\Requests\Api\Owner\OwnerEmailRequest;
use App\Modules\AuthApi\Http\Requests\Api\Owner\OwnerTwoFactorCodeRequest;
use App\Modules\AuthApi\Http\Resources\Api\Owner\OwnerUserResource;
use App\Modules\AuthApi\Services\OtpDeliveryService;
use App\Modules\Shared\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * Changes the sign-in email only after a code sent to the new address comes back, so a typing
 * mistake cannot lock anyone out.
 */
class OwnerEmailController extends Controller
{
    use ApiResponse;

    private const PENDING = 'owner_new_email';

    public function __construct(protected OtpDeliveryService $otp) {}

    public function store(OwnerEmailRequest $request): JsonResponse
    {
        $email = $request->validated('email');
        $this->otp->send(channel: 'email', destination: $email, purpose: 'email change');
        $request->session()->put(self::PENDING, $email);

        return $this->successResponse(['delivery' => ['channel' => 'email', 'destination' => $email]]);
    }

    public function confirm(OwnerTwoFactorCodeRequest $request): JsonResponse
    {
        $email = $request->session()->get(self::PENDING);

        if (! is_string($email)) {
            throw ValidationException::withMessages(['otp' => __('Enter your new email address again.')]);
        }

        $this->otp->verify('email', $email, $request->validated('otp'));

        if (User::withTrashed()->where('email', $email)->whereKeyNot($request->user()->getKey())->exists()) {
            throw ValidationException::withMessages(['otp' => __('This email address is already in use.')]);
        }

        $request->user()->forceFill(['email' => $email, 'email_verified_at' => now()])->save();
        $request->session()->forget(self::PENDING);

        return $this->successResponse(['user' => new OwnerUserResource($request->user())], __('Your email address was changed.'));
    }
}
