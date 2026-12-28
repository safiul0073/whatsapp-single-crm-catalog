<?php

use App\Modules\AuthApi\Http\Controllers\Api\Owner\OwnerEmailController;
use App\Modules\AuthApi\Http\Controllers\Api\Owner\OwnerSessionController;
use App\Modules\AuthApi\Http\Controllers\Api\Owner\OwnerTwoFactorController;
use App\Modules\AuthApi\Http\Controllers\Api\V1\Auth\AuthenticatedUserController;
use App\Modules\AuthApi\Http\Controllers\Api\V1\Auth\LoginController;
use App\Modules\AuthApi\Http\Controllers\Api\V1\Auth\PasswordResetController;
use App\Modules\AuthApi\Http\Controllers\Api\V1\Auth\TwoFactorAuthenticationController;
use App\Panels\User\Controllers\AlertController;
use App\Panels\User\Controllers\Api\OwnerNotificationController;
use App\Panels\User\Controllers\Api\OwnerProfileController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->name('auth.')->group(function (): void {
    Route::middleware('throttle:api')->group(function (): void {
        Route::post('login', [LoginController::class, 'store'])->name('login');
        Route::post('forgot-password', [PasswordResetController::class, 'sendResetLink'])->name('password.email');
        Route::post('reset-password', [PasswordResetController::class, 'reset'])->name('password.reset');

        Route::post('2fa/verify', [TwoFactorAuthenticationController::class, 'verifyChallenge'])
            ->name('2fa.verify');
        Route::post('2fa/recovery', [TwoFactorAuthenticationController::class, 'verifyRecoveryCode'])
            ->name('2fa.recovery');
    });

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('me', [AuthenticatedUserController::class, 'show'])->name('me');
        Route::post('logout', [AuthenticatedUserController::class, 'destroy'])->name('logout');

        Route::prefix('2fa')->name('2fa.')->group(function (): void {
            Route::post('setup', [TwoFactorAuthenticationController::class, 'setup'])->name('setup');
            Route::post('confirm', [TwoFactorAuthenticationController::class, 'confirmSetup'])->name('confirm');
            Route::post('disable', [TwoFactorAuthenticationController::class, 'disable'])->name('disable');
        });
    });
});

Route::prefix('owner/auth')->name('owner.auth.')->middleware('owner.session')->group(function (): void {
    Route::get('config', [OwnerSessionController::class, 'config'])->name('config');
    Route::post('login', [OwnerSessionController::class, 'store'])->middleware('throttle:20,1,owner.auth.login')->name('login');
    Route::post('2fa/verify', [OwnerTwoFactorController::class, 'verify'])->middleware('throttle:20,1,owner.auth.verify')->name('2fa.verify');
    Route::post('2fa/resend', [OwnerTwoFactorController::class, 'resend'])->middleware('throttle:3,1,owner.auth.resend')->name('2fa.resend');
    Route::post('forgot-password', [OwnerSessionController::class, 'forgotPassword'])->middleware('throttle:5,1,owner.auth.forgot')->name('password.email');
    Route::post('reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:10,1,owner.auth.reset')->name('password.reset');

    Route::middleware('auth:web')->group(function (): void {
        Route::get('session', [OwnerSessionController::class, 'show'])->name('session');
        Route::post('logout', [OwnerSessionController::class, 'destroy'])->name('logout');
        Route::post('email/resend', [OwnerSessionController::class, 'resendVerification'])->middleware('throttle:3,1,owner.auth.email')->name('email.resend');

        Route::middleware('owner.ready:setup')->group(function (): void {
            Route::post('2fa/setup', [OwnerTwoFactorController::class, 'setup'])->middleware('throttle:5,1,owner.auth.setup')->name('2fa.setup');
            Route::post('2fa/confirm', [OwnerTwoFactorController::class, 'confirm'])->middleware('throttle:10,1,owner.auth.confirm')->name('2fa.confirm');
        });
        Route::middleware('owner.ready:email')->group(function (): void {
            Route::post('email', [OwnerEmailController::class, 'store'])->middleware('throttle:5,1,owner.auth.email.change')->name('email.change');
            Route::post('email/confirm', [OwnerEmailController::class, 'confirm'])->middleware('throttle:10,1,owner.auth.email.confirm')->name('email.confirm');
        });
        Route::post('2fa/disable', [OwnerTwoFactorController::class, 'disable'])->middleware(['owner.ready', 'throttle:5,1,owner.auth.disable'])->name('2fa.disable');
    });
});

// The signed-in person's own profile and notifications, whichever store is open.
Route::prefix('owner')->name('owner.')->middleware('owner.account')->group(function (): void {
    Route::controller(OwnerProfileController::class)->prefix('profile')->name('profile.')->group(function (): void {
        Route::get('/', 'show')->name('show');
        Route::put('/', 'save')->middleware('throttle:20,1,owner.profile')->name('update');
        Route::post('avatar', 'save')->middleware('throttle:10,1,owner.avatar')->name('avatar');
        Route::get('sessions', 'sessions')->name('sessions');
        Route::delete('sessions', 'signOutOthers')->name('sessions.revoke-all');
        Route::delete('sessions/{session}', 'signOutDevice')->name('sessions.revoke');
    });

    Route::prefix('notifications')->name('system-notifications.')->group(function (): void {
        Route::controller(OwnerNotificationController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('alerts', 'alerts')->name('alerts');
            Route::get('settings', 'settings')->name('settings');
            Route::put('settings', 'updateSettings')->name('settings.update');
            Route::post('read', 'markAllRead')->name('mark-all-read');
            Route::post('{notification}/read', 'markRead')->whereUuid('notification')->name('mark-read');
        });
        Route::controller(AlertController::class)->group(function (): void {
            Route::post('push', 'subscribe')->name('push.subscribe');
            Route::delete('push', 'unsubscribe')->name('push.unsubscribe');
            Route::post('push/test', 'test')->middleware('throttle:6,1,owner.push.test')->name('push.test');
        });
    });
});
