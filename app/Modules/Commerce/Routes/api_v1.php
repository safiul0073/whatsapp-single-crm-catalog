<?php

use App\Modules\Commerce\Http\Controllers\Api\MobileCustomInvoiceController;
use App\Modules\Commerce\Http\Controllers\Api\MobileDashboardController;
use App\Modules\Commerce\Http\Controllers\Api\MobileLiveSalesController;
use App\Modules\Commerce\Http\Controllers\Api\MobileLiveStreamController;
use App\Modules\Commerce\Http\Controllers\Api\MobileOrderController;
use App\Modules\Commerce\Http\Controllers\Api\MobileProductController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerCartController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerCatalogTermController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerCategoryController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerConversationProductController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerCountryPriceController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerCustomerBadgeController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerCustomerController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerCustomerRetentionController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerCustomInvoiceController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerDashboardController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerInventoryController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerLiveChatController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerOrderController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerOrderFormController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerOrderFulfilmentController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerOrderSettingsController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerPackTemplateController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerPaymentReceiverController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerPaymentServiceController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerPosController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerProductController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerProductTypeController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerSearchController;
use App\Modules\Commerce\Http\Controllers\Api\Owner\OwnerVariantPresetController;
use App\Modules\Commerce\Http\Controllers\User\CartController;
use App\Modules\Commerce\Http\Controllers\User\CustomInvoiceController;
use App\Modules\Commerce\Http\Controllers\User\FeatureIconController;
use App\Modules\Commerce\Http\Controllers\User\LiveChatController;
use App\Modules\Commerce\Http\Controllers\User\PosController;
use App\Modules\Commerce\Http\Middleware\EnsureRecordInStore;
use App\Modules\Media\Http\Controllers\User\MediaController;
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
    Route::prefix('offer-templates')->middleware(EnsureRecordInStore::class)->whereNumber('offerTemplate')->group(function (): void {
        Route::get('/', [OwnerLiveChatController::class, 'offerTemplates'])->middleware('permission:commerce.live-sales.view');
        Route::middleware(['permission:commerce.live-sales.manage', 'throttle:120,1,mobile.live-sales.offer-templates'])->group(function (): void {
            Route::post('/', [LiveChatController::class, 'saveOfferTemplate']);
            Route::put('{offerTemplate}', [OwnerLiveChatController::class, 'updateOfferTemplate']);
            Route::delete('{offerTemplate}', [OwnerLiveChatController::class, 'deleteOfferTemplate']);
        });
    });
    Route::get('presence', 'presenceStatus')->middleware('permission:commerce.live-sales.view');
    Route::post('presence', 'goOnline')->middleware(['permission:commerce.live-sales.manage', 'throttle:120,1,mobile.live-sales.presence']);
    Route::delete('presence', 'goOffline')->middleware(['permission:commerce.live-sales.manage', 'throttle:120,1,mobile.live-sales.presence']);
});

Route::prefix('owner/workspaces/{workspace}')->middleware('owner.store')->whereNumber('workspace')->name('owner.')->group(function (): void {
    Route::get('dashboard', OwnerDashboardController::class)->name('dashboard');
    Route::get('search', OwnerSearchController::class)->middleware('throttle:120,1,owner.search')->name('global-search');

    Route::middleware('permission:commerce.orders.settings')->controller(OwnerOrderSettingsController::class)->group(function (): void {
        Route::get('order-settings', 'show')->name('commerce.orders.settings');
        Route::put('order-settings', 'update')->name('commerce.orders.settings.update');
        Route::post('order-settings/whatsapp-template', 'submitTemplate')->middleware('throttle:10,1,owner.orders.template')->name('commerce.orders.settings.whatsapp-template');
    });

    Route::put('receivers/entries/{entry}/assign', [OwnerOrderFulfilmentController::class, 'assignReceiver'])->whereNumber('entry')
        ->middleware('permission:commerce.orders.payments.manage')->name('commerce.receivers.entries.assign');

    Route::prefix('live-chat')->name('commerce.live-chat.')->middleware(EnsureRecordInStore::class)->whereNumber(['visitor', 'message', 'quickReply', 'offerTemplate'])->group(function (): void {
        Route::middleware('permission:commerce.live-sales.view')->group(function (): void {
            Route::get('/', [OwnerLiveChatController::class, 'index'])->name('index');
            Route::get('conversations', [LiveChatController::class, 'conversations'])->name('conversations');
            Route::get('discounts', [OwnerLiveChatController::class, 'discounts'])->name('discounts');
            Route::get('files/{message}', [OwnerLiveChatController::class, 'file'])->name('file');
            Route::get('{visitor}/profile', [OwnerLiveChatController::class, 'profile'])->name('profile');
        });
        Route::get('ringing', [LiveChatController::class, 'ringing'])->middleware('permission:commerce.live-sales.manage')->name('ringing');
        Route::middleware(['permission:commerce.live-sales.manage', 'throttle:120,1,owner.live-chat'])->group(function (): void {
            Route::get('products', [LiveChatController::class, 'products'])->name('products');
            Route::post('quick-replies', [LiveChatController::class, 'saveQuickReply'])->name('quick-replies.store');
            Route::delete('quick-replies/{quickReply}', [OwnerLiveChatController::class, 'deleteQuickReply'])->name('quick-replies.destroy');
            Route::post('offer-templates', [LiveChatController::class, 'saveOfferTemplate'])->name('offer-templates.store');
            Route::put('offer-templates/{offerTemplate}', [OwnerLiveChatController::class, 'updateOfferTemplate'])->name('offer-templates.update');
            Route::delete('offer-templates/{offerTemplate}', [OwnerLiveChatController::class, 'deleteOfferTemplate'])->name('offer-templates.destroy');
            Route::post('{visitor}/contact', [OwnerLiveChatController::class, 'saveContact'])->name('contact');
            Route::post('{visitor}/categories', [OwnerLiveChatController::class, 'setCategory'])->name('categories');
            Route::post('{visitor}/products', [OwnerLiveChatController::class, 'sendProducts'])->name('products.send');
            Route::post('{visitor}/email', [OwnerLiveChatController::class, 'sendEmail'])->middleware('throttle:10,1,owner.live-chat-email')->name('email');
        });
    });
    Route::prefix('live-chat/{visitor}')->name('commerce.visitors.')->whereNumber(['visitor', 'call'])->group(function (): void {
        Route::get('chat', [OwnerLiveChatController::class, 'chat'])->middleware('permission:commerce.live-sales.view')->name('chat');
        Route::middleware('permission:commerce.live-sales.manage')->group(function (): void {
            Route::post('chat', [MobileLiveSalesController::class, 'sendChat'])->middleware('throttle:60,1,owner.live-chat.send')->name('chat.send');
            Route::post('typing', [MobileLiveSalesController::class, 'typing'])->middleware('throttle:120,1,owner.live-chat.typing')->name('chat.typing');
            Route::post('offers/preview', [MobileLiveSalesController::class, 'previewProposal'])->middleware('throttle:120,1,owner.live-chat.preview')->name('proposals.preview');
            Route::post('offers', [MobileLiveSalesController::class, 'sendProposal'])->middleware('throttle:30,1,owner.live-chat.offers')->name('proposals.store');
            Route::post('calls', [MobileLiveSalesController::class, 'startCall'])->middleware('throttle:20,1,owner.live-chat.calls')->name('calls.store');
            Route::post('calls/{call}/{action}', [MobileLiveSalesController::class, 'updateCall'])->whereIn('action', ['accept', 'decline', 'end', 'signal', 'ping', 'rejoin'])->middleware('throttle:300,1,owner.live-chat.call')->name('calls.action');
            Route::post('help', [OwnerLiveChatController::class, 'sendHelp'])->middleware([EnsureRecordInStore::class, 'throttle:30,1,owner.live-chat.help'])->name('help');
            Route::post('assist/{action}', [OwnerLiveChatController::class, 'assist'])->whereIn('action', ['invite', 'stop'])->middleware([EnsureRecordInStore::class, 'throttle:20,1,owner.live-chat.assist'])->name('assist');
        });
    });
    Route::prefix('inbox/conversations/{conversation}/products')->name('commerce.conversations.')->whereNumber('conversation')->middleware('permission:inbox.reply')->controller(OwnerConversationProductController::class)->group(function (): void {
        Route::get('/', 'index')->middleware('permission:commerce.products.view')->name('products');
        Route::middleware(['permission:commerce.catalog.manage', 'throttle:30,1,owner.inbox.products'])->group(function (): void {
            Route::post('catalog', 'catalog')->name('catalog');
            Route::post('/', 'product')->name('product');
            Route::post('list', 'productList')->name('product-list');
            Route::post('video', 'video')->name('product-video');
        });
    });

    Route::prefix('orders')->name('commerce.orders.')->middleware(EnsureRecordInStore::class)->whereNumber(['order', 'box', 'editRequest'])->group(function (): void {
        Route::controller(OwnerOrderFormController::class)->group(function (): void {
            Route::middleware('permission:commerce.orders.create')->group(function (): void {
                Route::get('create', 'create')->name('create');
                Route::post('preview', 'preview')->middleware('throttle:240,1,owner.orders.preview')->name('preview');
                Route::post('/', 'store')->name('store');
                Route::get('contacts', 'contacts')->name('form.contacts');
                Route::get('{order}/complete', 'completeForm')->name('complete.form');
                Route::post('{order}/complete', 'complete')->name('complete');
            });
            Route::get('products', 'products')->middleware('permission:commerce.orders.create|commerce.orders.update')->name('form.products');
            Route::middleware('permission:commerce.orders.update')->group(function (): void {
                Route::get('{order}/edit', 'edit')->name('edit');
                Route::post('{order}/edit-preview', 'previewEdit')->middleware('throttle:240,1,owner.orders.preview')->name('edit-preview');
                Route::put('{order}/items', 'update')->name('update');
            });
        });

        Route::controller(OwnerOrderFulfilmentController::class)->group(function (): void {
            Route::middleware('permission:commerce.orders.update')->group(function (): void {
                Route::post('{order}/boxes', 'addBox')->name('boxes.store');
                Route::put('{order}/boxes/packed-all', 'packAll')->name('boxes.packed-all');
                Route::put('{order}/boxes/{box}/packed', 'packBox')->name('boxes.packed');
                Route::post('{order}/invoice/send', 'sendInvoice')->middleware('throttle:30,1,owner.orders.send')->name('invoice.send');
                Route::post('{order}/invoice/link', 'newInvoiceLink')->name('invoice.link');
                Route::post('packing-slips/share', 'bulkShareSlips')->middleware('throttle:30,1,owner.orders.send')->name('packing-slips.bulk-share');
                Route::post('{order}/packing-slip/share', 'shareSlip')->middleware('throttle:30,1,owner.orders.send')->name('packing-slip.share');
            });
            Route::get('{order}/packing-slip', 'packingSlip')->middleware('permission:commerce.orders.view')->name('packing-slip');
            Route::get('{order}/invoice', 'invoice')->middleware('permission:commerce.orders.view')->name('invoice');
            Route::post('{order}/payment-evidence', 'paymentProof')->middleware('permission:commerce.orders.payments.manage')->name('payment-evidence');
            Route::get('{order}/receipt', 'receipt')->middleware('permission:commerce.orders.payments.view')->name('receipt');
        });

        Route::controller(OwnerOrderController::class)->group(function (): void {
            Route::get('/', 'index')->middleware('permission:commerce.orders.view')->name('index');
            Route::delete('/', 'bulkDestroy')->name('bulk-destroy');
            Route::put('bulk-status', 'bulkTransition')->middleware('permission:commerce.orders.update')->name('bulk-transition');
            Route::get('{order}', 'show')->middleware('permission:commerce.orders.view')->name('show');
            Route::delete('{order}', 'destroy')->name('destroy');
            Route::put('{order}/customer', 'customer')->middleware('permission:commerce.orders.customer.edit')->name('customer.update');
            Route::post('{order}/chat', 'chat')->middleware('permission:inbox.view|inbox.assigned_only')->name('chat');
            Route::middleware('permission:commerce.orders.update')->group(function (): void {
                Route::put('{order}/quote', 'quote')->name('quote');
                Route::put('{order}/hold', 'hold')->name('hold');
                Route::put('{order}/status', 'transition')->name('transition');
                Route::put('{order}/edit-requests/{editRequest}', 'decideEdit')->name('edit-requests.decide');
                Route::put('{order}/shipment', 'shipment')->name('shipment');
                Route::post('{order}/message', 'message')->middleware('throttle:30,1,owner.orders.send')->name('message.send');
            });
        });
    });

    Route::name('commerce.')->middleware(EnsureRecordInStore::class)->whereNumber(['product', 'variant', 'category', 'brand', 'audience', 'productType', 'preset', 'id'])->group(function (): void {
        Route::middleware('permission:commerce.products.view')->group(function (): void {
            Route::get('products', [OwnerProductController::class, 'index'])->name('products.index');
            Route::get('inventory', [OwnerInventoryController::class, 'index'])->name('inventory.index');
            Route::get('inventory/products/{product}', [OwnerInventoryController::class, 'product'])->name('inventory.product');
            Route::get('inventory/variants/{variant}/history', [MobileProductController::class, 'history'])->name('inventory.history');
            Route::get('categories', [OwnerCategoryController::class, 'index'])->name('categories.index');
            Route::get('brands', [OwnerCatalogTermController::class, 'brands'])->name('brands.index');
            Route::get('audiences', [OwnerCatalogTermController::class, 'audiences'])->name('audiences.index');
            Route::get('product-types', [OwnerProductTypeController::class, 'index'])->name('product-types.index');
            Route::get('variants', [OwnerVariantPresetController::class, 'index'])->name('variants.index');
            Route::get('country-prices', [OwnerCountryPriceController::class, 'index'])->name('country-prices.index');
            Route::get('country-prices/{id}', [OwnerCountryPriceController::class, 'show'])->name('country-prices.show');
        });

        Route::middleware('permission:commerce.products.manage')->group(function (): void {
            Route::controller(OwnerProductController::class)->prefix('products')->name('products.')->group(function (): void {
                Route::get('create', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::put('bulk/kind', 'bulkKind')->name('bulk-kind');
                Route::delete('bulk', 'bulkDestroy')->name('bulk-destroy');
                Route::get('{product}/edit', 'edit')->name('edit');
                Route::put('{product}/details', 'update')->name('details.update');
                Route::put('{product}/gallery', 'gallery')->name('gallery.update');
                Route::put('{product}/options', 'options')->name('options.update');
                Route::put('{product}/stock', 'stock')->name('variants.update');
                Route::put('{product}/publish', 'publish')->name('publish');
                Route::post('{product}/duplicate', 'duplicate')->name('duplicate');
                Route::post('{product}/translate', 'translate')->middleware('throttle:20,1,owner.products.translate')->name('translate');
                Route::delete('{product}', 'destroy')->name('destroy');
            });
            Route::post('products/media', [MobileProductController::class, 'uploadMedia'])->name('products.media.upload');
            Route::get('feature-icons', [FeatureIconController::class, 'index'])->name('icon-picker.icons');

            Route::delete('inventory/products/{product}/colors', [OwnerInventoryController::class, 'destroyColor'])->name('inventory.colors.destroy');
            Route::post('inventory/products/{product}/colors/retail', [OwnerInventoryController::class, 'moveToRetail'])->name('inventory.colors.retail');
            Route::patch('inventory/variants/{variant}', [MobileProductController::class, 'adjust'])->name('inventory.adjust');

            Route::controller(OwnerCategoryController::class)->prefix('categories')->name('categories.')->group(function (): void {
                Route::post('/', 'store')->name('store');
                Route::put('hierarchy', 'hierarchy')->name('hierarchy');
                Route::put('{category}', 'update')->name('update');
                Route::delete('bulk', 'bulkDestroy')->name('bulk-destroy');
                Route::delete('{category}', 'destroy')->name('destroy');
            });
            Route::controller(OwnerCatalogTermController::class)->group(function (): void {
                Route::post('brands', 'storeBrand')->name('brands.store');
                Route::put('brands/{brand}', 'updateBrand')->name('brands.update');
                Route::delete('brands/bulk', 'bulkDestroyBrands')->name('brands.bulk-destroy');
                Route::delete('brands/{brand}', 'destroyBrand')->name('brands.destroy');
                Route::post('audiences', 'storeAudience')->name('audiences.store');
                Route::put('audiences/{audience}', 'updateAudience')->name('audiences.update');
                Route::delete('audiences/bulk', 'bulkDestroyAudiences')->name('audiences.bulk-destroy');
                Route::delete('audiences/{audience}', 'destroyAudience')->name('audiences.destroy');
            });
            Route::controller(OwnerProductTypeController::class)->prefix('product-types')->name('product-types.')->group(function (): void {
                Route::post('/', 'store')->name('store');
                Route::put('{productType}', 'update')->name('update');
                Route::delete('{productType}', 'destroy')->name('destroy');
            });
            Route::controller(OwnerVariantPresetController::class)->prefix('variants')->name('variants.')->group(function (): void {
                Route::post('/', 'store')->name('store');
                Route::put('{preset}', 'update')->name('update');
                Route::delete('bulk', 'bulkDestroy')->name('bulk-destroy');
                Route::delete('{preset}', 'destroy')->name('destroy');
            });
            Route::controller(OwnerCountryPriceController::class)->prefix('country-prices')->name('country-prices.')->group(function (): void {
                Route::post('/', 'store')->name('store');
                Route::put('{id}', 'update')->name('update');
                Route::put('{id}/products', 'updateProducts')->name('products');
                Route::delete('{id}', 'destroy')->name('destroy');
            });
        });

        Route::post('products/{product}/catalog', [OwnerProductController::class, 'syncCatalog'])->middleware('permission:commerce.catalog.manage')->name('products.catalog.sync');

        Route::controller(OwnerPackTemplateController::class)->prefix('order-boxes')->name('pack-templates.')->middleware('permission:commerce.pack-templates.manage')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'create')->name('store');
            Route::put('smartbox', 'saveSmartBox')->name('smartbox');
            Route::put('{id}', 'update')->name('update');
            Route::delete('{id}', 'destroy')->name('destroy');
        });
    });

    Route::name('commerce.')->middleware(EnsureRecordInStore::class)->whereNumber(['customer', 'cart', 'item', 'group', 'id'])->group(function (): void {
        Route::prefix('customers')->name('customers.')->group(function (): void {
            Route::middleware('permission:commerce.customers.view')->group(function (): void {
                Route::get('/', [OwnerCustomerController::class, 'index'])->name('index');
                Route::get('retention', [OwnerCustomerRetentionController::class, 'index'])->name('retention');
                Route::get('follow-ups', [OwnerCustomerRetentionController::class, 'followUps'])->name('follow-ups');
                Route::get('{customer}', [OwnerCustomerController::class, 'show'])->name('show');
            });
            Route::middleware('permission:commerce.customers.manage')->group(function (): void {
                Route::post('/', [OwnerCustomerController::class, 'store'])->name('store');
                Route::post('retention/category', [OwnerCustomerRetentionController::class, 'saveCategory'])->middleware('throttle:20,1,owner.customers.category')->name('retention.category');
                Route::put('follow-ups', [OwnerCustomerRetentionController::class, 'updateFollowUps'])->name('follow-ups.update');
                Route::put('{customer}', [OwnerCustomerController::class, 'update'])->name('update');
                Route::put('{customer}/preferences', [OwnerCustomerController::class, 'preferences'])->name('preferences');
                Route::delete('{customer}', [OwnerCustomerController::class, 'destroy'])->name('destroy');
            });
            Route::post('{customer}/login', [OwnerCustomerController::class, 'login'])->middleware(['permission:commerce.customers.login', 'throttle:20,1,owner.customers.login'])->name('login');
        });

        Route::controller(OwnerCustomerBadgeController::class)->prefix('badges')->name('badges.')->group(function (): void {
            Route::get('/', 'index')->middleware('permission:commerce.badges.view')->name('index');
            Route::middleware('permission:commerce.badges.manage')->group(function (): void {
                Route::post('/', 'store')->name('store');
                Route::put('{id}', 'update')->name('update');
                Route::post('{id}/toggle', 'toggle')->name('toggle');
                Route::delete('{id}', 'destroy')->name('destroy');
            });
        });

        Route::controller(OwnerCartController::class)->prefix('carts')->name('carts.')->group(function (): void {
            Route::get('products', [CartController::class, 'products'])->middleware('permission:commerce.customers.view')->name('products');
            Route::middleware('permission:commerce.customers.view')->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::get('{cart}', 'show')->name('show');
            });
            Route::middleware(['permission:commerce.customers.view', 'permission:commerce.orders.create'])->group(function (): void {
                Route::get('{cart}/order', 'order')->name('order');
                Route::post('{cart}/order/preview', 'previewOrder')->middleware('throttle:120,1,owner.carts.order.preview')->name('order.preview');
                Route::post('{cart}/order', 'storeOrder')->middleware('throttle:20,1,owner.carts.order.store')->name('order.store');
            });
            Route::middleware('permission:commerce.customers.manage')->group(function (): void {
                Route::post('{cart}/items', 'addItem')->name('items.store');
                Route::put('{cart}/items/{item}', 'updateItem')->name('items.update');
                Route::delete('{cart}/items/{item}', 'destroyItem')->name('items.destroy');
                Route::delete('{cart}/groups/{group}', 'destroyGroup')->name('groups.destroy');
                Route::delete('{cart}/items', 'clear')->name('clear');
            });
        });
    });

    Route::name('commerce.')->middleware(EnsureRecordInStore::class)->whereNumber(['contact', 'held', 'order', 'customInvoice', 'invoiceRequest', 'receiver', 'account', 'entry', 'settlement'])->group(function (): void {
        Route::prefix('pos')->name('pos.')->group(function (): void {
            Route::middleware('permission:commerce.pos.use')->group(function (): void {
                Route::get('/', [OwnerPosController::class, 'index'])->name('index');
                Route::get('products', [PosController::class, 'products'])->name('products');
                Route::post('preview', [OwnerPosController::class, 'preview'])->middleware('throttle:240,1,owner.pos.preview')->name('preview');
                Route::post('checkout', [OwnerPosController::class, 'checkout'])->name('checkout');
                Route::get('customers', [PosController::class, 'customers'])->name('customers');
                Route::post('customers', [PosController::class, 'storeCustomer'])->name('customers.store');
                Route::post('customers/{contact}/addresses', [OwnerPosController::class, 'storeAddress'])->name('customers.addresses.store');
                Route::get('address-suggestions', [PosController::class, 'addressSuggestions'])->middleware('throttle:60,1,owner.pos.address')->name('address-suggestions');
                Route::get('postal-lookup', [PosController::class, 'postalLookup'])->middleware('throttle:60,1,owner.pos.postal')->name('postal-lookup');
                Route::get('held', [PosController::class, 'heldSales'])->name('held.index');
                Route::post('held', [PosController::class, 'holdSale'])->name('held.store');
                Route::delete('held/{held}', [OwnerPosController::class, 'releaseHeldSale'])->name('held.destroy');
            });
            Route::get('customers/{contact}/balance', [OwnerPosController::class, 'customerBalance'])->middleware('permission:commerce.customers.view')->name('customer-balance');
        });
        Route::controller(OwnerPosController::class)->prefix('orders/{order}')->middleware('permission:commerce.orders.view')->group(function (): void {
            Route::get('print', 'receipt')->name('orders.invoice.print');
            Route::post('payments', 'payment')->middleware('permission:commerce.pos.use')->name('pos.payment');
            Route::post('pickup', 'pickup')->middleware(['permission:commerce.pos.use', 'permission:commerce.orders.payments.manage'])->name('pos.pickup');
        });

        Route::prefix('custom-invoices')->name('custom-invoices.')->controller(OwnerCustomInvoiceController::class)->group(function (): void {
            Route::middleware('permission:commerce.invoices.manage')->group(function (): void {
                Route::get('create', 'create')->name('create');
                Route::get('customers', [CustomInvoiceController::class, 'customers'])->middleware('throttle:120,1,owner.invoices.search')->name('customers');
                Route::get('products', 'products')->middleware('throttle:120,1,owner.invoices.search')->name('products');
                Route::post('preview', 'preview')->middleware('throttle:240,1,owner.invoices.preview')->name('preview');
                Route::post('/', 'store')->name('store');
                Route::put('requests/{invoiceRequest}/reject', 'rejectRequest')->name('requests.reject');
                Route::get('{customInvoice}/edit', 'edit')->name('edit');
                Route::put('{customInvoice}', 'update')->name('update');
                Route::put('{customInvoice}/status', 'transition')->name('transition');
                Route::post('{customInvoice}/send', 'send')->middleware('throttle:30,1,owner.orders.send')->name('send');
                Route::post('{customInvoice}/link', 'newLink')->name('link');
                Route::delete('{customInvoice}', 'destroy')->name('destroy');
            });
            Route::middleware('permission:commerce.invoices.view')->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::get('{customInvoice}', 'show')->name('show');
                Route::get('{customInvoice}/pdf', 'pdf')->name('pdf');
            });
        });

        Route::prefix('payment-services')->name('payment-services.')->controller(OwnerPaymentServiceController::class)->middleware('permission:commerce.orders.settings')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::put('/', 'update')->name('update');
        });

        Route::prefix('receivers')->name('receivers.')->controller(OwnerPaymentReceiverController::class)->group(function (): void {
            Route::middleware('permission:commerce.orders.payments.view')->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::get('entries', 'entries')->name('entries.index');
                Route::get('settlements', 'settlements')->name('settlements.index');
                Route::get('settlements/{settlement}/proof', 'settlementProof')->name('settlements.proof');
            });
            Route::middleware('permission:commerce.orders.payments.manage')->group(function (): void {
                Route::post('/', 'store')->name('store');
                Route::put('entries/{entry}', 'decide')->name('entries.decide');
                Route::put('settlements/{settlement}/received', 'received')->name('settlements.received');
                Route::put('{receiver}', 'update')->name('update');
                Route::delete('{receiver}', 'destroy')->name('destroy');
                Route::post('{receiver}/accounts', 'storeAccount')->name('accounts.store');
                Route::delete('{receiver}/accounts/{account}', 'destroyAccount')->name('accounts.destroy');
            });
        });
    });

    Route::post('reminders', [OwnerCustomerRetentionController::class, 'remind'])->middleware('permission:crm.manage')->name('crm.tasks.store');

    Route::get('media', [MediaController::class, 'browse'])->middleware('permission:commerce.products.manage')->name('media.browse');
});
