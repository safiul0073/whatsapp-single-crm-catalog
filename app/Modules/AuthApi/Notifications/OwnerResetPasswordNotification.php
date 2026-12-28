<?php

namespace App\Modules\AuthApi\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;

/** The standard password reset email, opening the owner web app instead of the classic panel. */
class OwnerResetPasswordNotification extends ResetPassword
{
    protected function resetUrl($notifiable): string
    {
        return config('owner.url').'/reset-password?'.http_build_query([
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ]);
    }
}
