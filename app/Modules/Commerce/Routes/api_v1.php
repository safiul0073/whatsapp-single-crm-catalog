<?php

use App\Modules\Commerce\Http\Controllers\Api\MobileCustomInvoiceController;
use App\Modules\Commerce\Http\Controllers\Api\MobileLiveStreamController;
use App\Modules\Commerce\Http\Controllers\Api\MobileOrderController;
use App\Modules\Commerce\Http\Controllers\Api\MobileProductController;
use App\Modules\Workspaces\Http\Middleware\ResolveMobileWorkspace;
use Illuminate\Support\Facades\Route;

Route::prefix('mobile/workspaces/{workspace}/orders')->middleware(['auth:sanctum', ResolveMobileWorkspace::class])->group(function (): void {
    Route::get('/', [MobileOrderController::class, 'index']);
    Route::get('{order}', [MobileOrderController::class, 'show']);
    Route::get('{order}/invoice', [MobileOrderController::class, 'invoice']);
    Route::post('{order}/invoice/send', [MobileOrderController::class, 'sendInvoice']);
    Route::put('{order}/status', [MobileOrderController::class, 'transition']);
    Route::put('{order}/hold', [MobileOrderController::class, 'extendHold']);
});

Route::prefix('mobile/workspaces/{workspace}')->middleware(['auth:sanctum', ResolveMobileWorkspace::class])->controller(MobileCustomInvoiceController::class)->group(function (): void {
    Route::get('custom-invoices', 'index');
    Route::post('custom-invoices', 'store');
    Route::get('custom-invoices/products', 'products');
    Route::get('custom-invoices/{invoice}', 'show')->whereNumber('invoice');
    Route::put('custom-invoices/{invoice}/status', 'transition')->whereNumber('invoice');
    Route::post('custom-invoices/{invoice}/send', 'send')->whereNumber('invoice');
    Route::get('invoice-requests/{invoiceRequest}/draft', 'draft')->whereNumber('invoiceRequest');
    Route::put('invoice-requests/{invoiceRequest}/reject', 'reject')->whereNumber('invoiceRequest');
});

Route::prefix('mobile/workspaces/{workspace}/lives')->middleware(['auth:sanctum', ResolveMobileWorkspace::class])->group(function (): void {
    Route::get('/', [MobileLiveStreamController::class, 'index']);
    Route::put('settings', [MobileLiveStreamController::class, 'updateSettings']);
    Route::post('facebook/verify', [MobileLiveStreamController::class, 'verifyFacebook']);
    Route::post('/', [MobileLiveStreamController::class, 'store']);
    Route::get('{live}', [MobileLiveStreamController::class, 'show']);
    Route::post('{live}/start', [MobileLiveStreamController::class, 'start']);
    Route::post('{live}/signal', [MobileLiveStreamController::class, 'signal']);
    Route::post('{live}/pin-product', [MobileLiveStreamController::class, 'pinProduct']);
    Route::post('{live}/comments', [MobileLiveStreamController::class, 'comment']);
    Route::post('{live}/facebook/sync', [MobileLiveStreamController::class, 'syncFacebook']);
    Route::post('{live}/chunk', [MobileLiveStreamController::class, 'chunk']);
    Route::post('{live}/stop', [MobileLiveStreamController::class, 'stop']);
    Route::post('{live}/toggle-slider', [MobileLiveStreamController::class, 'toggleSlider']);
    Route::delete('{live}', [MobileLiveStreamController::class, 'destroy']);
});

Route::prefix('mobile/workspaces/{workspace}')->middleware(['auth:sanctum', ResolveMobileWorkspace::class])->controller(MobileProductController::class)->group(function (): void {
    Route::get('products', 'index');
    Route::post('products', 'store');
    Route::get('products/meta', 'meta');
    Route::get('products/{product}', 'show')->whereNumber('product');
    Route::put('products/{product}', 'update')->whereNumber('product');
    Route::put('products/{product}/options', 'options')->whereNumber('product');
    Route::put('products/{product}/gallery', 'gallery')->whereNumber('product');
    Route::get('products/{product}/variants/preview', 'previewVariants')->whereNumber('product');
    Route::put('products/{product}/variants', 'variants')->whereNumber('product');
    Route::post('products/{product}/publish', 'publish')->whereNumber('product');
    Route::delete('products/{product}', 'destroy')->whereNumber('product');
    Route::post('media', 'uploadMedia');
    Route::get('inventory/summary', 'inventorySummary');
    Route::post('inventory/variants/{variant}/adjust', 'adjust')->whereNumber('variant');
    Route::get('inventory/variants/{variant}/history', 'history')->whereNumber('variant');
});
