<?php

use App\Http\Middleware\AnswerPanelAction;
use App\Modules\Commerce\Http\Middleware\EnsureRecordInStore;
use App\Modules\Manufacturing\Http\Controllers\Api\Owner\OwnerInquiryController;
use App\Modules\Manufacturing\Http\Controllers\Api\Owner\OwnerManufacturingOrderController;
use App\Modules\Manufacturing\Http\Controllers\Api\Owner\OwnerManufacturingSetupController;
use App\Modules\Manufacturing\Http\Controllers\User\FactoryController;
use App\Modules\Manufacturing\Http\Controllers\User\InquiryController;
use App\Modules\Manufacturing\Http\Controllers\User\OrderController;
use App\Modules\Manufacturing\Http\Controllers\User\ReportController;
use App\Modules\Manufacturing\Http\Controllers\User\SettingsController;
use Illuminate\Support\Facades\Route;

/** Custom manufacturing for the owner web app: owner controllers read, the panel's own actions change. */
Route::prefix('owner/workspaces/{workspace}/manufacturing')->middleware(['owner.store', EnsureRecordInStore::class, AnswerPanelAction::class])->name('owner.manufacturing.')
    ->whereNumber(['workspace', 'inquiry', 'quotation', 'sample', 'payment', 'paymentRequest', 'order', 'stage', 'productType', 'galleryItem'])
    ->group(function (): void {
        Route::middleware('permission:manufacturing.inquiries.view|manufacturing.inquiries.view_all')->group(function (): void {
            Route::get('/', [OwnerInquiryController::class, 'dashboard'])->name('dashboard');
            Route::prefix('inquiries')->name('inquiries.')->controller(InquiryController::class)->group(function (): void {
                Route::get('/', [OwnerInquiryController::class, 'index'])->name('index');
                Route::get('{inquiry}', [OwnerInquiryController::class, 'show'])->name('show');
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
                Route::get('{inquiry}/messages', [OwnerInquiryController::class, 'messages'])->name('messages.index');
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
                    Route::get('/', [OwnerManufacturingOrderController::class, 'index'])->name('index');
                    Route::get('{order}', [OwnerManufacturingOrderController::class, 'show'])->name('show');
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
            Route::get('/', [OwnerManufacturingSetupController::class, 'reports'])->name('index');
            Route::get('export/{report}', 'export')->whereIn('report', ReportController::EXPORTS)->name('export');
        });

        Route::middleware('permission:manufacturing.settings.manage')->prefix('settings')->name('settings.')->controller(SettingsController::class)->group(function (): void {
            Route::get('/', [OwnerManufacturingSetupController::class, 'settings'])->name('edit');
            Route::put('/', 'update')->name('update');
            Route::post('product-types', 'storeProductType')->name('product-types.store');
            Route::put('product-types/{productType}', 'updateProductType')->name('product-types.update');
            Route::delete('product-types/{productType}', 'destroyProductType')->name('product-types.destroy');
            Route::post('storefront/banner', 'addBanner')->name('storefront.banner');
            Route::post('storefront/menu', 'addMenuLink')->name('storefront.menu');
        });
        Route::middleware('permission:manufacturing.settings.manage')->prefix('factory')->name('factory.')->controller(FactoryController::class)->group(function (): void {
            Route::get('/', [OwnerManufacturingSetupController::class, 'factory'])->name('edit');
            Route::put('profile', 'updateProfile')->name('profile.update');
            Route::post('gallery', 'storeGalleryItem')->name('gallery.store');
            Route::put('gallery/{galleryItem}', 'updateGalleryItem')->name('gallery.update');
            Route::delete('gallery/{galleryItem}', 'destroyGalleryItem')->name('gallery.destroy');
        });
    });
