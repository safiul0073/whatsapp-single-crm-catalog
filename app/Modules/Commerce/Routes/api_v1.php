<?php

use App\Modules\Commerce\Http\Controllers\Api\MobileCustomInvoiceController;
use App\Modules\Commerce\Http\Controllers\Api\MobileDashboardController;
use App\Modules\Commerce\Http\Controllers\Api\MobileLiveSalesController;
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
    Route::post('{order}/packing-photo', [MobileOrderController::class, 'packingPhoto'])->middleware('throttle:30,1,mobile.orders.packing-photo');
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

Route::get('mobile/workspaces/{workspace}/dashboard/summary', [MobileDashboardController::class, 'summary'])->middleware(['auth:sanctum', ResolveMobileWorkspace::class]);

Route::prefix('mobile/workspaces/{workspace}/live-sales')->middleware(['auth:sanctum', ResolveMobileWorkspace::class])->controller(MobileLiveSalesController::class)->group(function (): void {
    Route::get('visitors', 'visitors')->middleware('permission:commerce.customers.view|commerce.live-sales.view');
    Route::get('visitors/{visitor}', 'visitor')->whereNumber('visitor')->middleware('permission:commerce.customers.view|commerce.live-sales.view');
    Route::get('conversations', 'conversations')->middleware('permission:commerce.live-sales.view');
    Route::get('visitors/{visitor}/chat', 'chat')->whereNumber('visitor')->middleware('permission:commerce.live-sales.view');
    Route::post('visitors/{visitor}/chat', 'sendChat')->whereNumber('visitor')->middleware(['permission:commerce.live-sales.manage', 'throttle:60,1,mobile.live-sales.chat.send']);
    Route::get('visitors/{visitor}/chat/files/{message}', 'file')->whereNumber(['visitor', 'message'])->middleware('permission:commerce.live-sales.view');
    Route::post('visitors/{visitor}/chat/typing', 'typing')->whereNumber('visitor')->middleware(['permission:commerce.live-sales.manage', 'throttle:120,1,mobile.live-sales.chat.typing']);
    Route::post('visitors/{visitor}/proposals/preview', 'previewProposal')->whereNumber('visitor')->middleware(['permission:commerce.live-sales.manage', 'throttle:120,1,mobile.live-sales.proposals.preview']);
    Route::post('visitors/{visitor}/proposals', 'sendProposal')->whereNumber('visitor')->middleware(['permission:commerce.live-sales.manage', 'throttle:30,1,mobile.live-sales.proposals.store']);
    Route::post('visitors/{visitor}/calls', 'startCall')->whereNumber('visitor')->middleware(['permission:commerce.live-sales.manage', 'throttle:20,1,mobile.live-sales.calls.store']);
    Route::post('visitors/{visitor}/calls/{call}/{action}', 'updateCall')->whereNumber(['visitor', 'call'])->whereIn('action', ['accept', 'decline', 'end', 'signal', 'ping', 'rejoin'])->middleware(['permission:commerce.live-sales.manage', 'throttle:300,1,mobile.live-sales.calls.action']);
    Route::get('presence', 'presenceStatus')->middleware('permission:commerce.live-sales.view');
    Route::post('presence', 'goOnline')->middleware(['permission:commerce.live-sales.manage', 'throttle:120,1,mobile.live-sales.presence']);
    Route::delete('presence', 'goOffline')->middleware(['permission:commerce.live-sales.manage', 'throttle:120,1,mobile.live-sales.presence']);
});
