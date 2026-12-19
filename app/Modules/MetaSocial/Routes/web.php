<?php

use App\Modules\MetaSocial\Http\Controllers\MetaWebhookController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

Route::get('webhooks/meta/{token}', [MetaWebhookController::class, 'verify'])->name('webhooks.meta.verify');
Route::post('webhooks/meta/{token}', [MetaWebhookController::class, 'receive'])
    ->withoutMiddleware([ValidateCsrfToken::class])
    ->name('webhooks.meta.receive');
