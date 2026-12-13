<?php

use App\Modules\Commerce\Storefront\Http\Middleware\AuthenticateCustomer;
use App\Modules\Commerce\Storefront\Http\Middleware\AuthenticatePlatform;
use App\Modules\Commerce\Storefront\Http\Middleware\ResolveStore;
use App\Modules\Commerce\Storefront\Http\Middleware\SetStorefrontLocale;
use App\Modules\Manufacturing\Http\Controllers\Storefront\InquiryController;
use Illuminate\Support\Facades\Route;

/**
 * Custom manufacturing storefront API, mounted on the same web and mobile prefixes as the
 * Commerce storefront API. Nothing here touches the cart or checkout.
 */
$manufacturingRoutes = function (): void {
    Route::get('manufacturing/config', [InquiryController::class, 'config'])->name('manufacturing.config');
    Route::get('manufacturing/factory', [InquiryController::class, 'factory'])->name('manufacturing.factory');
    Route::get('manufacturing/gallery', [InquiryController::class, 'gallery'])->name('manufacturing.gallery');
    Route::middleware(AuthenticateCustomer::class)->prefix('me/manufacturing/inquiries')->name('manufacturing.inquiries.')->group(function (): void {
        Route::get('/', [InquiryController::class, 'index'])->name('index');
        Route::post('/', [InquiryController::class, 'store'])->name('store');
        Route::get('{number}', [InquiryController::class, 'show'])->name('show');
        Route::post('{number}/files', [InquiryController::class, 'upload'])->name('upload');
        Route::get('{number}/files/{file}', [InquiryController::class, 'download'])->whereNumber('file')->name('download');
        Route::post('{number}/cancel', [InquiryController::class, 'cancel'])->name('cancel');
        Route::post('{number}/quotations/{quotation}/respond', [InquiryController::class, 'respond'])->whereNumber('quotation')->name('respond');
        Route::get('{number}/quotations/{quotation}/pdf', [InquiryController::class, 'quotationPdf'])->whereNumber('quotation')->name('quotation-pdf');
        Route::post('{number}/samples', [InquiryController::class, 'requestSample'])->name('samples.store');
        Route::post('{number}/samples/{sample}/respond', [InquiryController::class, 'respondSample'])->whereNumber('sample')->name('samples.respond');
        Route::post('{number}/payments', [InquiryController::class, 'submitPayment'])->name('payments.store');
        Route::get('{number}/messages', [InquiryController::class, 'messages'])->name('messages.index');
        Route::post('{number}/messages', [InquiryController::class, 'postMessage'])->name('messages.store');
        Route::post('{number}/order/po', [InquiryController::class, 'uploadPo'])->name('order.po');
        Route::get('{number}/documents/{type}', [InquiryController::class, 'document'])->whereIn('type', ['proforma', 'purchase-order'])->name('documents.show');
        Route::get('{number}/media/{media}', [InquiryController::class, 'media'])->whereNumber('media')->name('media.show');
    });
};

Route::middleware([AuthenticatePlatform::class, 'throttle:storefront'])
    ->prefix('api/storefront/v1')
    ->name('storefront.')
    ->middleware([ResolveStore::class, SetStorefrontLocale::class])
    ->group($manufacturingRoutes);

Route::prefix('api/v1/mobile/storefront')
    ->name('mobile.storefront.')
    ->middleware(['throttle:storefront', ResolveStore::class, SetStorefrontLocale::class])
    ->group($manufacturingRoutes);
