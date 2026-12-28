<?php

use App\Http\Middleware\AnswerPanelAction;
use App\Modules\Commerce\Http\Middleware\EnsureRecordInStore;
use App\Modules\Shipping\Http\Controllers\Api\Owner\OwnerShipmentController;
use App\Modules\Shipping\Http\Controllers\Api\Owner\OwnerShippingBillController;
use App\Modules\Shipping\Http\Controllers\Api\Owner\OwnerShippingPartnerController;
use App\Modules\Shipping\Http\Controllers\Api\Owner\OwnerShippingReportController;
use App\Modules\Shipping\Http\Controllers\Api\Owner\OwnerShippingSetupController;
use App\Modules\Shipping\Http\Controllers\User\AgentController;
use App\Modules\Shipping\Http\Controllers\User\BillingController;
use App\Modules\Shipping\Http\Controllers\User\BookingController;
use App\Modules\Shipping\Http\Controllers\User\CarrierAccountController;
use App\Modules\Shipping\Http\Controllers\User\DocumentController;
use App\Modules\Shipping\Http\Controllers\User\InvoiceController;
use App\Modules\Shipping\Http\Controllers\User\PaymentController;
use App\Modules\Shipping\Http\Controllers\User\QuoteController;
use App\Modules\Shipping\Http\Controllers\User\RateSheetController;
use App\Modules\Shipping\Http\Controllers\User\RemoteAreaController;
use App\Modules\Shipping\Http\Controllers\User\ReportController;
use App\Modules\Shipping\Http\Controllers\User\ShipmentController;
use App\Modules\Shipping\Http\Controllers\User\ShippingController;
use App\Modules\Shipping\Http\Controllers\User\ShippingMethodController;
use App\Modules\Shipping\Http\Controllers\User\TrackingController;
use Illuminate\Support\Facades\Route;

/**
 * Shipping for the owner web app. Reading goes through the owner controllers, which choose the fields.
 * Changes use the panel's own actions, and AnswerPanelAction turns their redirect into JSON.
 */
Route::prefix('owner/workspaces/{workspace}/shipping')->middleware(['owner.store', EnsureRecordInStore::class, AnswerPanelAction::class])->name('owner.shipping.')
    ->whereNumber(['workspace', 'shipment', 'quote', 'document', 'agent', 'chart', 'row', 'area', 'carrier', 'invoice', 'line', 'payment', 'zone', 'rate', 'method', 'order'])
    ->group(function (): void {
        Route::middleware('permission:shipping.shipments.view')->group(function (): void {
            Route::get('overview', [OwnerShipmentController::class, 'overview'])->name('overview');
            Route::get('shipments', [OwnerShipmentController::class, 'index'])->name('shipments.index');
            Route::get('shipments/{shipment}', [OwnerShipmentController::class, 'show'])->name('shipments.show');
            Route::post('calculator', [OwnerShipmentController::class, 'calculate'])->name('calculator.calculate');
            Route::get('remote-areas', [OwnerShipmentController::class, 'remoteAreas'])->name('remote-areas.index');
            Route::get('documents/{document}', [DocumentController::class, 'download'])->name('documents.download');
        });
        Route::middleware('permission:shipping.shipments.manage')->group(function (): void {
            Route::get('shipments/create', [OwnerShipmentController::class, 'create'])->name('shipments.create');
            Route::post('shipments', [ShipmentController::class, 'store'])->name('shipments.store');
            Route::put('shipments/{shipment}', [ShipmentController::class, 'update'])->name('shipments.update');
            Route::put('shipments/{shipment}/cartons', [ShipmentController::class, 'cartons'])->name('shipments.cartons');
            Route::put('shipments/{shipment}/booking', [ShipmentController::class, 'booking'])->name('shipments.booking');
            Route::put('shipments/{shipment}/status', [ShipmentController::class, 'status'])->name('shipments.status');
            Route::post('shipments/{shipment}/tracking/refresh', [TrackingController::class, 'refresh'])->name('tracking.refresh');
            Route::post('shipments/{shipment}/documents', [DocumentController::class, 'store'])->name('documents.store');
            Route::delete('documents/{document}', [DocumentController::class, 'destroy'])->name('documents.destroy');
            Route::post('shipments/{shipment}/void-request', [BookingController::class, 'requestVoid'])->name('bookings.void-request');
        });
        Route::post('shipments/{shipment}/book', [BookingController::class, 'store'])->middleware('permission:shipping.bookings.create')->name('bookings.store');
        Route::middleware('permission:shipping.bookings.void')->group(function (): void {
            Route::post('shipments/{shipment}/void', [BookingController::class, 'approveVoid'])->name('bookings.void');
            Route::delete('shipments/{shipment}/void-request', [BookingController::class, 'rejectVoid'])->name('bookings.void-reject');
        });

        Route::get('comparison', [OwnerShipmentController::class, 'comparison'])->middleware('permission:shipping.costs.view')->name('comparison');
        Route::middleware('permission:shipping.quotes.manage')->group(function (): void {
            Route::post('shipments/{shipment}/rates', [QuoteController::class, 'requestRates'])->name('quotes.request');
            Route::post('shipments/{shipment}/quotes', [QuoteController::class, 'store'])->name('quotes.store');
            Route::put('quotes/{quote}/status', [QuoteController::class, 'status'])->name('quotes.status');
        });
        Route::post('shipments/{shipment}/quotes/{quote}/approve', [QuoteController::class, 'approve'])->middleware('permission:shipping.quotes.approve')->name('quotes.approve');

        Route::middleware('permission:shipping.agents.view')->group(function (): void {
            Route::get('agents', [OwnerShippingPartnerController::class, 'agents'])->name('agents.index');
            Route::get('agents/{agent}', [OwnerShippingPartnerController::class, 'agent'])->name('agents.show');
            Route::get('charts/{chart}/file', [AgentController::class, 'chartFile'])->name('charts.file');
        });
        Route::middleware('permission:shipping.agents.manage')->group(function (): void {
            Route::post('agents', [AgentController::class, 'store'])->name('agents.store');
            Route::put('agents/{agent}', [AgentController::class, 'update'])->name('agents.update');
            Route::delete('agents/{agent}', [AgentController::class, 'destroy'])->name('agents.destroy');
            Route::post('agents/{agent}/charts', [AgentController::class, 'storeChart'])->name('charts.store');
            Route::put('charts/{chart}/status', [AgentController::class, 'chartStatus'])->name('charts.status');
            Route::delete('charts/{chart}', [AgentController::class, 'destroyChart'])->name('charts.destroy');
            Route::post('charts/{chart}/rows', [AgentController::class, 'storeRow'])->name('charts.rows.store');
            Route::delete('chart-rows/{row}', [AgentController::class, 'destroyRow'])->name('charts.rows.destroy');
            Route::post('remote-areas', [RemoteAreaController::class, 'store'])->name('remote-areas.store');
            Route::delete('remote-areas/{area}', [RemoteAreaController::class, 'destroy'])->name('remote-areas.destroy');
        });
        Route::middleware('permission:shipping.carriers.manage')->group(function (): void {
            Route::get('carriers', [OwnerShippingPartnerController::class, 'carriers'])->name('carriers.index');
            Route::post('carriers', [CarrierAccountController::class, 'store'])->name('carriers.store');
            Route::put('carriers/{carrier}', [CarrierAccountController::class, 'update'])->name('carriers.update');
            Route::delete('carriers/{carrier}', [CarrierAccountController::class, 'destroy'])->name('carriers.destroy');
            Route::post('carriers/{carrier}/test', [CarrierAccountController::class, 'test'])->name('carriers.test');
        });

        Route::middleware('permission:shipping.billing.view')->group(function (): void {
            Route::get('billing', [OwnerShippingBillController::class, 'shipments'])->name('billing.index');
            Route::get('invoices', [OwnerShippingBillController::class, 'invoices'])->name('invoices.index');
            Route::get('invoices/{invoice}', [OwnerShippingBillController::class, 'invoice'])->name('invoices.show');
            Route::get('invoices/{invoice}/file', [InvoiceController::class, 'file'])->name('invoices.file');
            Route::get('payments', [OwnerShippingBillController::class, 'payments'])->name('payments.index');
            Route::get('payments/{payment}/receipt', [PaymentController::class, 'receipt'])->name('payments.receipt');
            Route::get('agents/{agent}/statement', [OwnerShippingBillController::class, 'statement'])->name('payments.statement');
        });
        Route::middleware('permission:shipping.billing.manage')->group(function (): void {
            Route::put('shipments/{shipment}/billing', [BillingController::class, 'update'])->middleware(AnswerPanelAction::class.':saved')->name('billing.update');
            Route::get('invoices/create', [OwnerShippingBillController::class, 'createInvoice'])->name('invoices.create');
            Route::post('invoices', [InvoiceController::class, 'store'])->name('invoices.store');
            Route::delete('invoices/{invoice}', [InvoiceController::class, 'destroy'])->name('invoices.destroy');
            Route::post('invoices/{invoice}/reconcile', [InvoiceController::class, 'reconcile'])->name('invoices.reconcile');
            Route::post('invoices/{invoice}/lines', [InvoiceController::class, 'storeLine'])->name('invoices.lines.store');
            Route::put('invoice-lines/{line}', [InvoiceController::class, 'resolveLine'])->name('invoices.lines.resolve');
            Route::delete('invoice-lines/{line}', [InvoiceController::class, 'destroyLine'])->name('invoices.lines.destroy');
            Route::post('payments', [PaymentController::class, 'store'])->name('payments.store');
            Route::delete('payments/{payment}', [PaymentController::class, 'destroy'])->name('payments.destroy');
        });
        Route::put('shipments/{shipment}/review', [BillingController::class, 'review'])->middleware('permission:shipping.billing.approve')->name('billing.review');

        Route::get('reports', [OwnerShippingReportController::class, 'index'])->middleware('permission:shipping.reports.view')->name('reports.index');
        Route::middleware('permission:shipping.product_costs.manage')->group(function (): void {
            Route::get('product-costs', [OwnerShippingReportController::class, 'productCosts'])->name('product-costs.index');
            Route::put('product-costs', [ReportController::class, 'updateProductCosts'])->name('product-costs.update');
            Route::put('orders/{order}/other-costs', [ReportController::class, 'updateOtherCosts'])->name('other-costs.update');
        });
        Route::get('audit', [OwnerShippingReportController::class, 'audit'])->middleware('permission:shipping.audit.view')->name('audit.index');

        Route::middleware('permission:shipping.manage')->group(function (): void {
            Route::get('zones', [OwnerShippingSetupController::class, 'zones'])->name('index');
            Route::post('zones', [OwnerShippingSetupController::class, 'storeZone'])->name('zones.store');
            Route::get('zones/{zone}', [OwnerShippingSetupController::class, 'zone'])->name('zones.edit');
            Route::put('zones/{zone}', [OwnerShippingSetupController::class, 'updateZone'])->name('zones.update');
            Route::delete('zones/{zone}', [ShippingController::class, 'destroyZone'])->name('zones.destroy');
            Route::post('zones/{zone}/rates', [OwnerShippingSetupController::class, 'storeRate'])->name('rates.store');
            Route::post('zones/{zone}/rates/use-at-checkout', [ShippingController::class, 'activateSampleRates'])->name('zones.rates.activate');
            Route::put('rates/{rate}', [OwnerShippingSetupController::class, 'updateRate'])->name('rates.update');
            Route::delete('rates/{rate}', [ShippingController::class, 'destroyRate'])->name('rates.destroy');
            Route::get('methods', [OwnerShippingSetupController::class, 'methods'])->name('methods.index');
            Route::post('methods', [ShippingMethodController::class, 'store'])->name('methods.store');
            Route::put('methods/{method}', [ShippingMethodController::class, 'update'])->name('methods.update');
            Route::delete('methods/{method}', [ShippingMethodController::class, 'destroy'])->name('methods.destroy');
            Route::post('methods/{method}/sync-live', [ShippingMethodController::class, 'syncLive'])->middleware(AnswerPanelAction::class.':saved')->name('methods.sync-live');
            Route::get('settings', [OwnerShippingSetupController::class, 'settings'])->name('settings');
            Route::put('settings', [ShippingController::class, 'updateSettings'])->name('settings.update');
            Route::get('rate-sheets', [OwnerShippingSetupController::class, 'rateSheets'])->name('rate-sheets.create');
            Route::post('rate-sheets', [RateSheetController::class, 'store'])->name('rate-sheets.store');
            Route::get('rate-sheets/template', [RateSheetController::class, 'template'])->name('rate-sheets.template');
            Route::delete('rate-sheets/samples', [RateSheetController::class, 'destroySamples'])->name('rate-sheets.samples.destroy');
        });
    });
