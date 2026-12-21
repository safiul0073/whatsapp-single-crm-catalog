<?php

use App\Modules\Manufacturing\Http\Controllers\User\DashboardController;
use App\Modules\Manufacturing\Http\Controllers\User\FactoryController;
use App\Modules\Manufacturing\Http\Controllers\User\InquiryController;
use App\Modules\Manufacturing\Http\Controllers\User\OrderController;
use App\Modules\Manufacturing\Http\Controllers\User\ReportController;
use App\Modules\Manufacturing\Http\Controllers\User\SettingsController;
use Illuminate\Support\Facades\Route;

Route::prefix('manufacturing')->name('manufacturing.')->group(function (): void {
    Route::middleware('permission:manufacturing.inquiries.view|manufacturing.inquiries.view_all')->group(function (): void {
        Route::get('/', DashboardController::class)->name('dashboard');
        Route::prefix('inquiries')->name('inquiries.')->controller(InquiryController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('{inquiry}', 'show')->name('show');
            Route::put('{inquiry}/assign', 'assign')->name('assign');
            Route::put('{inquiry}/status', 'status')->name('status');
            Route::post('{inquiry}/files', 'upload')->name('files.store');
            Route::get('{inquiry}/files/{file}', 'download')->whereNumber('file')->name('files.show');
            Route::delete('{inquiry}/files/{file}', 'deleteFile')->whereNumber('file')->name('files.destroy');
            Route::put('{inquiry}/fabric', 'saveFabric')->name('fabric.update');
            Route::post('{inquiry}/costings', 'storeCosting')->name('costings.store');
            Route::post('{inquiry}/quotations', 'storeQuotation')->name('quotations.store');
            Route::put('{inquiry}/quotations/{quotation}', 'updateQuotation')->name('quotations.update');
            Route::post('{inquiry}/quotations/{quotation}/send', 'sendQuotation')->name('quotations.send');
            Route::get('{inquiry}/quotations/{quotation}/pdf', 'quotationPdf')->name('quotations.pdf');
            Route::post('{inquiry}/samples', 'requestSample')->name('samples.store');
            Route::put('{inquiry}/samples/{sample}/price', 'priceSample')->name('samples.price');
            Route::post('{inquiry}/samples/{sample}/dispatch', 'dispatchSample')->name('samples.dispatch');
            Route::post('{inquiry}/samples/{sample}/cancel', 'cancelSample')->name('samples.cancel');
            Route::get('{inquiry}/messages', 'messages')->name('messages.index');
            Route::post('{inquiry}/messages', 'postMessage')->name('messages.store');
            Route::get('{inquiry}/media/{media}', 'media')->whereNumber('media')->name('media.show');
        });
        Route::controller(OrderController::class)->group(function (): void {
            Route::post('inquiries/{inquiry}/payments', 'recordPayment')->name('payments.store');
            Route::post('inquiries/{inquiry}/payment-requests', 'requestPayment')->name('payment-requests.store');
            Route::delete('inquiries/{inquiry}/payment-requests/{paymentRequest}', 'cancelPaymentRequest')->name('payment-requests.destroy');
            Route::post('inquiries/{inquiry}/payments/{payment}/confirm', 'confirmPayment')->name('payments.confirm');
            Route::post('inquiries/{inquiry}/payments/{payment}/reject', 'rejectPayment')->name('payments.reject');
            Route::prefix('orders')->name('orders.')->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::get('{order}', 'show')->name('show');
                Route::put('{order}/status', 'status')->name('status');
                Route::put('{order}/fabric', 'recordFabric')->name('fabric.update');
                Route::put('{order}/stages/{stage}', 'updateStage')->name('stages.update');
                Route::post('{order}/shipments', 'ship')->name('shipments.store');
                Route::get('{order}/proforma', 'proforma')->name('proforma');
                Route::get('{order}/purchase-order', 'purchaseOrder')->name('purchase-order');
            });
        });
    });

    Route::middleware('permission:manufacturing.reports.view')->prefix('reports')->name('reports.')->controller(ReportController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('export/{report}', 'export')->whereIn('report', ReportController::EXPORTS)->name('export');
    });

    Route::middleware('permission:manufacturing.settings.manage')->prefix('settings')->name('settings.')->controller(SettingsController::class)->group(function (): void {
        Route::get('/', 'edit')->name('edit');
        Route::put('/', 'update')->name('update');
        Route::post('product-types', 'storeProductType')->name('product-types.store');
        Route::put('product-types/{productType}', 'updateProductType')->name('product-types.update');
        Route::delete('product-types/{productType}', 'destroyProductType')->name('product-types.destroy');
        Route::post('storefront/banner', 'addBanner')->name('storefront.banner');
        Route::post('storefront/menu', 'addMenuLink')->name('storefront.menu');
    });
    Route::middleware('permission:manufacturing.settings.manage')->prefix('factory')->name('factory.')->controller(FactoryController::class)->group(function (): void {
        Route::get('/', 'edit')->name('edit');
        Route::put('profile', 'updateProfile')->name('profile.update');
        Route::post('gallery', 'storeGalleryItem')->name('gallery.store');
        Route::put('gallery/{galleryItem}', 'updateGalleryItem')->name('gallery.update');
        Route::delete('gallery/{galleryItem}', 'destroyGalleryItem')->name('gallery.destroy');
    });
});
