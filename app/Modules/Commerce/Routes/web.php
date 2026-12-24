<?php

use App\Modules\Commerce\Http\Controllers\MessagePreferenceController;
use App\Modules\Commerce\Http\Controllers\PublicCommerceController;
use App\Modules\Commerce\Http\Controllers\PublicInvoiceController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

Route::get('commerce/catalog/{token}/feed.csv', [PublicCommerceController::class, 'feed'])->name('commerce.catalog.feed');

Route::get('invoices/{token}', [PublicInvoiceController::class, 'show'])->middleware('throttle:60,1')->name('commerce.invoices.show');
Route::get('custom-invoices/{token}', [PublicInvoiceController::class, 'custom'])->middleware('throttle:60,1')->name('commerce.custom-invoices.show');
Route::get('packing-slips/{order}', [PublicInvoiceController::class, 'packingSlip'])->whereNumber('order')->middleware(['signed', 'throttle:60,1'])->name('commerce.packing-slips.show');

Route::middleware(['signed', 'throttle:60,1'])->group(function (): void {
    Route::get('message-preferences/{contact}', [MessagePreferenceController::class, 'show'])->whereNumber('contact')->name('commerce.message-preferences.show');
    // Mail apps post here themselves (one-click unsubscribe) and have no form token; the signature proves the link is ours.
    Route::post('message-preferences/{contact}', [MessagePreferenceController::class, 'stop'])->whereNumber('contact')->withoutMiddleware(PreventRequestForgery::class);
});
