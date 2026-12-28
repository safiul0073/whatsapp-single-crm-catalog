<?php

use App\Modules\Commerce\Http\Controllers\User\CartController;
use App\Modules\Commerce\Http\Controllers\User\CommerceController;
use App\Modules\Commerce\Http\Controllers\User\CountryPriceController;
use App\Modules\Commerce\Http\Controllers\User\CustomerRetentionController;
use App\Modules\Commerce\Http\Controllers\User\CustomInvoiceController;
use App\Modules\Commerce\Http\Controllers\User\FeatureIconController;
use App\Modules\Commerce\Http\Controllers\User\InventoryController;
use App\Modules\Commerce\Http\Controllers\User\LiveChatController;
use App\Modules\Commerce\Http\Controllers\User\OrderManagementController;
use App\Modules\Commerce\Http\Controllers\User\PaymentReceiverController;
use App\Modules\Commerce\Http\Controllers\User\PosController;
use App\Modules\Commerce\Http\Controllers\User\VisitorController;
use App\Modules\Commerce\Storefront\Http\Controllers\AdminController;
use App\Modules\Commerce\Storefront\Http\Controllers\CustomerBadgeAdminController;
use App\Modules\Commerce\Storefront\Http\Controllers\PackTemplateAdminController;
use App\Modules\Commerce\Storefront\Http\Controllers\ReferralAdminController;
use App\Modules\Commerce\Storefront\Http\Controllers\RefundAdminController;
use App\Modules\Commerce\Storefront\Http\Controllers\SmartFitAdminController;
use App\Modules\Commerce\Storefront\Http\Controllers\TrendLabAdminController;
use App\Modules\Commerce\Storefront\Http\Controllers\WithdrawalAdminController;
use Illuminate\Support\Facades\Route;

Route::prefix('commerce')->name('commerce.')->group(function (): void {
    Route::middleware('permission:commerce.pack-templates.manage')->group(function (): void {
        Route::get('pack-templates', [PackTemplateAdminController::class, 'index'])->name('pack-templates.index');
        Route::get('pack-templates/create', [PackTemplateAdminController::class, 'create'])->name('pack-templates.create');
        Route::post('pack-templates', [PackTemplateAdminController::class, 'save'])->name('pack-templates.store');
        Route::get('pack-templates/{id}/edit', [PackTemplateAdminController::class, 'edit'])->name('pack-templates.edit');
        Route::put('pack-templates/smartbox', [PackTemplateAdminController::class, 'saveSmartBox'])->name('pack-templates.smartbox');
        Route::put('pack-templates/{id}', [PackTemplateAdminController::class, 'save'])->name('pack-templates.update');
        Route::delete('pack-templates/{id}', [PackTemplateAdminController::class, 'destroy'])->name('pack-templates.destroy');
    });
    Route::prefix('pos')->name('pos.')->group(function (): void {
        Route::middleware('permission:commerce.pos.use')->group(function (): void {
            Route::get('/', [PosController::class, 'index'])->name('index');
            Route::get('products', [PosController::class, 'products'])->name('products');
            Route::post('preview', [PosController::class, 'preview'])->name('preview');
            Route::post('checkout', [PosController::class, 'checkout'])->name('checkout');
            Route::get('customers', [PosController::class, 'customers'])->name('customers');
            Route::post('customers', [PosController::class, 'storeCustomer'])->name('customers.store');
            Route::post('customers/{contact}/addresses', [PosController::class, 'storeAddress'])->name('customers.addresses.store');
            Route::get('address-suggestions', [PosController::class, 'addressSuggestions'])->middleware('throttle:60,1')->name('address-suggestions');
            Route::get('postal-lookup', [PosController::class, 'postalLookup'])->middleware('throttle:60,1')->name('postal-lookup');
            Route::get('held', [PosController::class, 'heldSales'])->name('held.index');
            Route::post('held', [PosController::class, 'holdSale'])->name('held.store');
            Route::delete('held/{held}', [PosController::class, 'releaseHeldSale'])->name('held.destroy');
            Route::post('orders/{order}/payments', [PosController::class, 'payment'])->name('payment');
            Route::post('orders/{order}/pickup', [PosController::class, 'pickup'])->name('pickup');
        });
        Route::get('orders/{order}/receipt', [PosController::class, 'receipt'])->middleware('permission:commerce.orders.view')->name('receipt');
        Route::get('customers/{contact}/balance', [PosController::class, 'customerBalance'])->middleware('permission:commerce.customers.view')->name('customer-balance');
    });

    Route::get('/', [CommerceController::class, 'index'])->middleware('permission:commerce.products.view')->name('products.index');
    Route::get('icon-picker/icons', [FeatureIconController::class, 'index'])->middleware('permission:commerce.products.manage')->name('icon-picker.icons');
    Route::get('products/create', [CommerceController::class, 'create'])->middleware('permission:commerce.products.manage')->name('products.create');
    Route::post('products', [CommerceController::class, 'store'])->middleware('permission:commerce.products.manage')->name('products.store');
    Route::get('products/{product}/edit', [CommerceController::class, 'edit'])->middleware('permission:commerce.products.manage')->name('products.edit');
    Route::put('products/{product}', [CommerceController::class, 'update'])->middleware('permission:commerce.products.manage')->name('products.update');
    Route::put('products/{product}/details', [CommerceController::class, 'updateDetails'])->middleware('permission:commerce.products.manage')->name('products.details.update');
    Route::post('products/{product}/translate', [CommerceController::class, 'translate'])->middleware('permission:commerce.products.manage')->name('products.translate');
    Route::put('products/{product}/gallery', [CommerceController::class, 'updateGallery'])->middleware('permission:commerce.products.manage')->name('products.gallery.update');
    Route::put('products/{product}/options', [CommerceController::class, 'updateOptions'])->middleware('permission:commerce.products.manage')->name('products.options.update');
    Route::get('products/{product}/variants/preview', [CommerceController::class, 'previewVariants'])->middleware('permission:commerce.products.manage')->name('products.variants.preview');
    Route::put('products/{product}/variants', [CommerceController::class, 'updateVariants'])->middleware('permission:commerce.products.manage')->name('products.variants.update');
    Route::post('products/{product}/catalog', [CommerceController::class, 'syncProductCatalog'])->middleware('permission:commerce.catalog.manage')->name('products.catalog.sync');
    Route::put('products/{product}/publish', [CommerceController::class, 'publish'])->middleware('permission:commerce.products.manage')->name('products.publish');
    Route::post('products/{product}/duplicate', [CommerceController::class, 'duplicate'])->middleware('permission:commerce.products.manage')->name('products.duplicate');
    Route::post('products/media', [CommerceController::class, 'uploadMedia'])->middleware('permission:commerce.products.manage')->name('products.media.upload');
    Route::put('products/bulk/kind', [CommerceController::class, 'bulkKindProducts'])->middleware('permission:commerce.products.manage')->name('products.bulk-kind');
    Route::delete('products/bulk', [CommerceController::class, 'bulkDestroyProducts'])->middleware('permission:commerce.products.manage')->name('products.bulk-destroy');
    Route::delete('products/{product}', [CommerceController::class, 'destroy'])->middleware('permission:commerce.products.manage')->name('products.destroy');
    Route::get('inventory', [InventoryController::class, 'index'])->middleware('permission:commerce.products.view')->name('inventory.index');
    Route::get('inventory/products/{product}', [InventoryController::class, 'product'])->middleware('permission:commerce.products.view')->name('inventory.product');
    Route::delete('inventory/products/{product}/colors', [InventoryController::class, 'destroyColor'])->middleware('permission:commerce.products.manage')->name('inventory.colors.destroy');
    Route::post('inventory/products/{product}/colors/retail', [InventoryController::class, 'moveToRetail'])->middleware('permission:commerce.products.manage')->name('inventory.colors.retail');
    Route::patch('inventory/variants/{variant}', [InventoryController::class, 'adjust'])->middleware('permission:commerce.products.manage')->name('inventory.adjust');
    Route::get('inventory/variants/{variant}/history', [InventoryController::class, 'history'])->middleware('permission:commerce.products.view')->name('inventory.history');
    Route::get('product-types', [CommerceController::class, 'productTypes'])->middleware('permission:commerce.products.view')->name('product-types.index');
    Route::post('product-types', [CommerceController::class, 'storeProductType'])->middleware('permission:commerce.products.manage')->name('product-types.store');
    Route::put('product-types/{productType}', [CommerceController::class, 'updateProductType'])->middleware('permission:commerce.products.manage')->name('product-types.update');
    Route::delete('product-types/{productType}', [CommerceController::class, 'destroyProductType'])->middleware('permission:commerce.products.manage')->name('product-types.destroy');
    Route::get('categories', [CommerceController::class, 'categories'])->middleware('permission:commerce.products.view')->name('categories.index');
    Route::post('categories', [CommerceController::class, 'storeCategory'])->middleware('permission:commerce.products.manage')->name('categories.store');
    Route::put('categories/hierarchy', [CommerceController::class, 'updateCategoryHierarchy'])->middleware('permission:commerce.products.manage')->name('categories.hierarchy');
    Route::put('categories/{category}', [CommerceController::class, 'updateCategory'])->middleware('permission:commerce.products.manage')->name('categories.update');
    Route::delete('categories/bulk', [CommerceController::class, 'bulkDestroyCategories'])->middleware('permission:commerce.products.manage')->name('categories.bulk-destroy');
    Route::delete('categories/{category}', [CommerceController::class, 'destroyCategory'])->middleware('permission:commerce.products.manage')->name('categories.destroy');
    Route::get('brands', [CommerceController::class, 'brands'])->middleware('permission:commerce.products.view')->name('brands.index');
    Route::post('brands', [CommerceController::class, 'storeBrand'])->middleware('permission:commerce.products.manage')->name('brands.store');
    Route::put('brands/{brand}', [CommerceController::class, 'updateBrand'])->middleware('permission:commerce.products.manage')->name('brands.update');
    Route::delete('brands/bulk', [CommerceController::class, 'bulkDestroyBrands'])->middleware('permission:commerce.products.manage')->name('brands.bulk-destroy');
    Route::delete('brands/{brand}', [CommerceController::class, 'destroyBrand'])->middleware('permission:commerce.products.manage')->name('brands.destroy');
    Route::get('audiences', [CommerceController::class, 'audiences'])->middleware('permission:commerce.products.view')->name('audiences.index');
    Route::post('audiences', [CommerceController::class, 'storeAudience'])->middleware('permission:commerce.products.manage')->name('audiences.store');
    Route::put('audiences/{audience}', [CommerceController::class, 'updateAudience'])->middleware('permission:commerce.products.manage')->name('audiences.update');
    Route::delete('audiences/bulk', [CommerceController::class, 'bulkDestroyAudiences'])->middleware('permission:commerce.products.manage')->name('audiences.bulk-destroy');
    Route::delete('audiences/{audience}', [CommerceController::class, 'destroyAudience'])->middleware('permission:commerce.products.manage')->name('audiences.destroy');
    Route::get('variants', [CommerceController::class, 'variants'])->middleware('permission:commerce.products.view')->name('variants.index');
    Route::post('variants', [CommerceController::class, 'storeVariantPreset'])->middleware('permission:commerce.products.manage')->name('variants.store');
    Route::put('variants/{preset}', [CommerceController::class, 'updateVariantPreset'])->middleware('permission:commerce.products.manage')->name('variants.update');
    Route::delete('variants/bulk', [CommerceController::class, 'bulkDestroyVariantPresets'])->middleware('permission:commerce.products.manage')->name('variants.bulk-destroy');
    Route::delete('variants/{preset}', [CommerceController::class, 'destroyVariantPreset'])->middleware('permission:commerce.products.manage')->name('variants.destroy');
    Route::get('catalog', [CommerceController::class, 'catalog'])->middleware('permission:commerce.catalog.manage')->name('catalog');
    Route::post('catalog', [CommerceController::class, 'storeCatalog'])->middleware('permission:commerce.catalog.manage')->name('catalog.store');
    Route::post('catalog/{catalog}/token', [CommerceController::class, 'rotateFeedToken'])->middleware('permission:commerce.catalog.manage')->name('catalog.token.rotate');
    Route::post('catalog/{catalog}/sync', [CommerceController::class, 'syncCatalog'])->middleware('permission:commerce.catalog.manage')->name('catalog.sync');
    Route::post('catalog/{catalog}/verify-access', [CommerceController::class, 'verifyCatalogAccess'])->middleware('permission:commerce.catalog.manage')->name('catalog.verify-access');
    Route::post('catalog/{catalog}/verify-sales-channels', [CommerceController::class, 'verifySalesChannels'])->middleware('permission:commerce.catalog.manage')->name('catalog.verify-sales-channels');
    Route::post('catalog/{catalog}/commerce-settings', [CommerceController::class, 'updateCommerceSettings'])->middleware('permission:commerce.catalog.manage')->name('catalog.commerce-settings');
    Route::get('orders', [CommerceController::class, 'orders'])->middleware('permission:commerce.orders.view')->name('orders.index');
    Route::prefix('custom-invoices')->name('custom-invoices.')->controller(CustomInvoiceController::class)->group(function (): void {
        Route::middleware('permission:commerce.invoices.manage')->group(function (): void {
            Route::get('create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('customers', 'customers')->middleware('throttle:60,1')->name('customers');
            Route::get('{customInvoice}/edit', 'edit')->name('edit');
            Route::put('{customInvoice}', 'update')->name('update');
            Route::put('{customInvoice}/status', 'transition')->name('transition');
            Route::post('{customInvoice}/send', 'send')->name('send');
            Route::post('{customInvoice}/link', 'regenerateLink')->name('link');
            Route::delete('{customInvoice}', 'destroy')->name('destroy');
            Route::put('requests/{invoiceRequest}/reject', 'rejectRequest')->name('requests.reject');
        });
        Route::middleware('permission:commerce.invoices.view')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('{customInvoice}/pdf', 'pdf')->name('pdf');
            Route::get('{customInvoice}', 'show')->name('show');
        });
    });
    Route::prefix('live-chat')->name('live-chat.')->controller(LiveChatController::class)->group(function (): void {
        Route::middleware('permission:commerce.live-sales.view')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('conversations', 'conversations')->name('conversations');
            Route::get('files/{message}', 'file')->whereNumber('message')->name('file');
            Route::get('discounts', 'discounts')->name('discounts');
            Route::get('{visitor}/profile', 'profile')->whereNumber('visitor')->name('profile');
        });
        Route::get('ringing', 'ringing')->middleware('permission:commerce.live-sales.manage')->name('ringing');
        Route::middleware(['permission:commerce.live-sales.manage', 'throttle:120,1,live-chat'])->group(function (): void {
            Route::post('{visitor}/contact', 'saveContact')->whereNumber('visitor')->name('contact');
            Route::post('{visitor}/categories', 'setCategory')->whereNumber('visitor')->name('categories');
            Route::get('products', 'products')->name('products');
            Route::post('{visitor}/products', 'sendProducts')->whereNumber('visitor')->name('products.send');
            Route::post('{visitor}/email', 'sendEmail')->whereNumber('visitor')->middleware('throttle:10,1,live-chat-email')->name('email');
            Route::post('quick-replies', 'saveQuickReply')->name('quick-replies.store');
            Route::delete('quick-replies/{quickReply}', 'deleteQuickReply')->whereNumber('quickReply')->name('quick-replies.destroy');
            Route::post('offer-templates', 'saveOfferTemplate')->name('offer-templates.store');
            Route::put('offer-templates/{offerTemplate}', 'updateOfferTemplate')->whereNumber('offerTemplate')->name('offer-templates.update');
            Route::delete('offer-templates/{offerTemplate}', 'deleteOfferTemplate')->whereNumber('offerTemplate')->name('offer-templates.destroy');
        });
    });
    Route::get('visitors', [VisitorController::class, 'index'])->middleware('permission:commerce.customers.view')->name('visitors.index');
    Route::get('visitors/live', [VisitorController::class, 'live'])->middleware('permission:commerce.customers.view|commerce.live-sales.view')->name('visitors.live');
    Route::get('visitors/now', [VisitorController::class, 'livePage'])->middleware('permission:commerce.customers.view|commerce.live-sales.view')->name('visitors.live-page');
    Route::get('visitors/products', [VisitorController::class, 'products'])->middleware('permission:commerce.customers.view')->name('visitors.products');
    Route::get('visitors/sales', [VisitorController::class, 'sales'])->middleware('permission:commerce.live-sales.view')->name('visitors.sales');
    Route::get('visitors/all', [VisitorController::class, 'list'])->middleware('permission:commerce.customers.view')->name('visitors.list');
    Route::get('visitors/{visitor}', [VisitorController::class, 'show'])->whereNumber('visitor')->middleware('permission:commerce.customers.view|commerce.live-sales.view')->name('visitors.show');
    Route::get('visitors/{visitor}/chat', [VisitorController::class, 'chat'])->whereNumber('visitor')->middleware('permission:commerce.live-sales.view')->name('visitors.chat');
    Route::post('visitors/{visitor}/chat', [VisitorController::class, 'sendChat'])->whereNumber('visitor')->middleware(['permission:commerce.live-sales.manage', 'throttle:60,1,visitors.chat.send'])->name('visitors.chat.send');
    Route::post('visitors/{visitor}/chat/typing', [VisitorController::class, 'chatTyping'])->whereNumber('visitor')->middleware(['permission:commerce.live-sales.manage', 'throttle:120,1,visitors.chat.typing'])->name('visitors.chat.typing');
    Route::post('visitors/{visitor}/proposals/preview', [VisitorController::class, 'previewProposal'])->whereNumber('visitor')->middleware(['permission:commerce.live-sales.manage', 'throttle:120,1,visitors.proposals.preview'])->name('visitors.proposals.preview');
    Route::post('visitors/{visitor}/proposals', [VisitorController::class, 'sendProposal'])->whereNumber('visitor')->middleware(['permission:commerce.live-sales.manage', 'throttle:30,1,visitors.proposals.store'])->name('visitors.proposals.store');
    Route::post('visitors/{visitor}/help', [VisitorController::class, 'sendHelp'])->whereNumber('visitor')->middleware(['permission:commerce.live-sales.manage', 'throttle:30,1,visitors.help'])->name('visitors.help');
    Route::post('visitors/{visitor}/assist/{action}', [VisitorController::class, 'assist'])->whereNumber('visitor')->whereIn('action', ['invite', 'stop'])->middleware(['permission:commerce.live-sales.manage', 'throttle:20,1,visitors.assist'])->name('visitors.assist');
    Route::post('visitors/{visitor}/calls', [VisitorController::class, 'startCall'])->whereNumber('visitor')->middleware(['permission:commerce.live-sales.manage', 'throttle:20,1,visitors.calls.store'])->name('visitors.calls.store');
    Route::post('visitors/{visitor}/calls/{call}/{action}', [VisitorController::class, 'updateCall'])->whereNumber(['visitor', 'call'])->whereIn('action', ['accept', 'decline', 'end', 'signal', 'ping', 'rejoin'])->middleware(['permission:commerce.live-sales.manage', 'throttle:300,1,visitors.calls.action'])->name('visitors.calls.action');
    Route::prefix('carts')->name('carts.')->controller(CartController::class)->group(function (): void {
        Route::get('products', 'products')->middleware('permission:commerce.customers.view|commerce.live-sales.manage')->name('products');
        Route::middleware('permission:commerce.customers.view')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('{cart}', 'show')->whereNumber('cart')->name('show');
        });
        Route::middleware(['permission:commerce.customers.view', 'permission:commerce.orders.create'])->group(function (): void {
            Route::get('{cart}/order', 'order')->whereNumber('cart')->name('order');
            Route::post('{cart}/order/preview', 'previewOrder')->whereNumber('cart')->middleware('throttle:120,1,carts.order.preview')->name('order.preview');
            Route::post('{cart}/order', 'storeOrder')->whereNumber('cart')->middleware('throttle:20,1,carts.order.store')->name('order.store');
        });
        Route::middleware('permission:commerce.customers.manage')->group(function (): void {
            Route::post('{cart}/items', 'addItem')->whereNumber('cart')->name('items.store');
            Route::put('{cart}/items/{item}', 'updateItem')->whereNumber(['cart', 'item'])->name('items.update');
            Route::delete('{cart}/items/{item}', 'destroyItem')->whereNumber(['cart', 'item'])->name('items.destroy');
            Route::delete('{cart}/groups/{group}', 'destroyGroup')->whereNumber(['cart', 'group'])->name('groups.destroy');
            Route::delete('{cart}/items', 'clear')->whereNumber('cart')->name('clear');
        });
    });
    Route::get('customers', [CommerceController::class, 'customers'])->middleware('permission:commerce.customers.view')->name('customers.index');
    Route::controller(CustomerRetentionController::class)->prefix('customers')->name('customers.')->group(function (): void {
        Route::middleware('permission:commerce.customers.view')->group(function (): void {
            Route::get('retention', 'index')->name('retention');
            Route::get('follow-ups', 'followUps')->name('follow-ups');
        });
        Route::middleware('permission:commerce.customers.manage')->group(function (): void {
            Route::post('retention/category', 'saveCategory')->middleware('throttle:20,1')->name('retention.category');
            Route::put('follow-ups', 'updateFollowUps')->name('follow-ups.update');
            Route::put('{customer}/preferences', 'updatePreferences')->whereNumber('customer')->name('preferences');
        });
    });
    Route::get('customers/{customer}', [CommerceController::class, 'customer'])->middleware('permission:commerce.customers.view')->name('customers.show');
    Route::post('customers/{customer}/login', [CommerceController::class, 'loginAsCustomer'])->middleware(['permission:commerce.customers.login', 'throttle:20,1'])->name('customers.login');
    Route::middleware('permission:commerce.customers.manage')->group(function (): void {
        Route::post('customers', [CommerceController::class, 'storeCustomerAccount'])->name('customers.store');
        Route::put('customers/{customer}', [CommerceController::class, 'updateCustomerAccount'])->name('customers.update');
        Route::delete('customers/{customer}', [CommerceController::class, 'destroyCustomerAccount'])->name('customers.destroy');
    });
    $controller = OrderManagementController::class;
    Route::middleware('permission:commerce.orders.create')->group(function () use ($controller): void {
        Route::get('orders/create', [$controller, 'create'])->name('orders.create');
        Route::post('orders/preview', [$controller, 'preview'])->name('orders.preview');
        Route::post('orders', [$controller, 'store'])->name('orders.store');
        Route::get('orders/{order}/complete', [$controller, 'create'])->name('orders.complete.form');
        Route::post('orders/{order}/complete', [$controller, 'complete'])->name('orders.complete');
    });
    Route::middleware('permission:commerce.orders.settings')->group(function () use ($controller): void {
        Route::get('order-settings', [$controller, 'settings'])->name('orders.settings');
        Route::put('order-settings', [$controller, 'updateSettings'])->name('orders.settings.update');
        Route::put('order-settings/customer-auth', [$controller, 'updateAuthSettings'])->name('orders.settings.customer-auth');
        Route::post('order-settings/whatsapp-template', [$controller, 'createWhatsAppTemplate'])->name('orders.settings.whatsapp-template');
        Route::get('payment-services', [$controller, 'paymentServices'])->name('payment-services.index');
        Route::put('payment-services', [$controller, 'updatePaymentServices'])->name('payment-services.update');
    });
    Route::middleware('permission:commerce.orders.update')->group(function () use ($controller): void {
        Route::get('orders/{order}/edit', [$controller, 'edit'])->name('orders.edit');
        Route::put('orders/{order}/items', [$controller, 'update'])->name('orders.update');
        Route::post('orders/{order}/edit-preview', [$controller, 'previewEdit'])->name('orders.edit-preview');
        Route::post('orders/{order}/boxes', [$controller, 'retailBox'])->name('orders.boxes.store');
        Route::put('orders/{order}/boxes/packed-all', [$controller, 'packedAll'])->name('orders.boxes.packed-all');
        Route::put('orders/{order}/boxes/{box}/packed', [$controller, 'packed'])->name('orders.boxes.packed');
        Route::post('orders/{order}/invoice/send', [$controller, 'sendInvoice'])->name('orders.invoice.send');
        Route::post('orders/{order}/invoice/link', [$controller, 'regenerateInvoiceLink'])->name('orders.invoice.link');
        Route::post('orders/packing-slips/share', [$controller, 'bulkSharePackingSlips'])->name('orders.packing-slips.bulk-share');
        Route::post('orders/{order}/packing-slip/share', [$controller, 'sharePackingSlip'])->name('orders.packing-slip.share');
    });
    Route::get('orders/{order}/packing-slip', [OrderManagementController::class, 'slip'])->middleware('permission:commerce.orders.view')->name('orders.packing-slip');
    Route::get('orders/{order}/invoice/print', [OrderManagementController::class, 'invoicePrint'])->middleware('permission:commerce.orders.view')->name('orders.invoice.print');
    Route::get('orders/{order}/invoice', [OrderManagementController::class, 'invoice'])->middleware('permission:commerce.orders.view')->name('orders.invoice');
    Route::post('orders/{order}/payment-evidence', [OrderManagementController::class, 'updatePaymentEvidence'])->middleware('permission:commerce.orders.payments.manage')->name('orders.payment-evidence');
    Route::get('orders/{order}/receipt', [OrderManagementController::class, 'receipt'])->middleware('permission:commerce.orders.payments.view')->name('orders.receipt');
    Route::delete('orders', [CommerceController::class, 'bulkDestroyOrders'])->name('orders.bulk-destroy');
    Route::delete('orders/{order}', [CommerceController::class, 'destroyOrder'])->name('orders.destroy');
    Route::get('orders/{order}', [CommerceController::class, 'order'])->middleware('permission:commerce.orders.view')->name('orders.show');
    Route::put('orders/{order}/customer', [CommerceController::class, 'updateCustomer'])->middleware('permission:commerce.orders.customer.edit')->name('orders.customer.update');
    Route::put('orders/{order}/quote', [CommerceController::class, 'quote'])->middleware('permission:commerce.orders.update')->name('orders.quote');
    Route::put('orders/{order}/hold', [CommerceController::class, 'extendHold'])->middleware('permission:commerce.orders.update')->name('orders.hold');
    Route::put('orders/bulk-status', [CommerceController::class, 'bulkTransitionOrders'])->middleware('permission:commerce.orders.update')->name('orders.bulk-transition');
    Route::put('orders/{order}/status', [CommerceController::class, 'transition'])->middleware('permission:commerce.orders.update')->name('orders.transition');
    Route::put('orders/{order}/edit-requests/{editRequest}', [CommerceController::class, 'decideEditRequest'])->middleware('permission:commerce.orders.update')->name('orders.edit-requests.decide');
    Route::put('orders/{order}/shipment', [CommerceController::class, 'updateShipment'])->middleware('permission:commerce.orders.update')->name('orders.shipment');
    Route::post('orders/{order}/message', [CommerceController::class, 'sendMessage'])->middleware('permission:commerce.orders.update')->name('orders.message.send');
    Route::post('conversations/{conversation}/catalog', [CommerceController::class, 'sendCatalog'])->middleware('permission:commerce.catalog.manage')->name('conversations.catalog');
    Route::get('conversations/{conversation}/products', [CommerceController::class, 'conversationProducts'])->middleware('permission:commerce.products.view')->name('conversations.products');
    Route::post('conversations/{conversation}/product', [CommerceController::class, 'sendProduct'])->middleware('permission:commerce.catalog.manage')->name('conversations.product');
    Route::post('conversations/{conversation}/product-list', [CommerceController::class, 'sendProductList'])->middleware('permission:commerce.catalog.manage')->name('conversations.product-list');
    Route::post('conversations/{conversation}/product-video', [CommerceController::class, 'sendProductVideo'])->middleware('permission:commerce.catalog.manage')->name('conversations.product-video');
});

Route::prefix('commerce/storefront')->name('commerce.storefront.')->group(function (): void {
    $c = AdminController::class;
    Route::get('/', [$c, 'index'])->middleware('permission:commerce.storefront.settings|commerce.storefront.pages|commerce.storefront.marketing|commerce.storefront.domains|commerce.storefront.reviews|commerce.storefront.credentials')->name('index');
    Route::get('live', [$c, 'liveStudio'])->middleware('permission:commerce.storefront.settings|commerce.storefront.marketing')->name('live');
    Route::get('videos', [$c, 'videos'])->middleware('permission:commerce.storefront.settings|commerce.storefront.marketing')->name('videos');
    Route::get('live-settings', [$c, 'liveSettingsPage'])->middleware('permission:commerce.storefront.settings')->name('live-settings');
    Route::put('settings', [$c, 'settings'])->middleware('permission:commerce.storefront.settings')->name('settings');
    Route::post('upload-app', [$c, 'uploadApp'])->middleware('permission:commerce.storefront.settings')->name('upload-app');
    Route::put('tracking', [$c, 'tracking'])->middleware('permission:commerce.storefront.settings')->name('tracking');
    Route::put('chat-channels', [$c, 'chatChannels'])->middleware('permission:commerce.storefront.settings')->name('chat-channels');
    Route::post('pages', [$c, 'savePage'])->middleware('permission:commerce.storefront.pages')->name('pages.store');
    Route::get('pages/{id}', [$c, 'editor'])->middleware('permission:commerce.storefront.pages')->name('pages.edit');
    Route::put('pages/{id}', [$c, 'savePage'])->middleware('permission:commerce.storefront.pages')->name('pages.update');
    Route::delete('pages/{id}', [$c, 'deletePage'])->middleware('permission:commerce.storefront.pages')->name('pages.destroy');
    Route::post('pages/{id}/publish', [$c, 'publish'])->middleware('permission:commerce.storefront.pages')->name('pages.publish');
    Route::post('pages/{id}/preview', [$c, 'preview'])->middleware('permission:commerce.storefront.pages')->name('pages.preview');
    Route::post('sliders', [$c, 'slider'])->middleware('permission:commerce.storefront.marketing')->name('sliders.store');
    Route::put('sliders/{id}', [$c, 'slider'])->middleware('permission:commerce.storefront.marketing')->name('sliders.update');
    Route::put('menus', [$c, 'menu'])->middleware('permission:commerce.storefront.marketing')->name('menus');
    Route::post('domains', [$c, 'addDomain'])->middleware('permission:commerce.storefront.domains')->name('domains.store');
    Route::post('domains/{id}/verify', [$c, 'verifyDomain'])->middleware('permission:commerce.storefront.domains')->name('domains.verify');
    Route::post('domains/{id}/primary', [$c, 'primaryDomain'])->middleware('permission:commerce.storefront.domains')->name('domains.primary');
    Route::delete('domains/{id}', [$c, 'deleteDomain'])->middleware('permission:commerce.storefront.domains')->name('domains.delete');
    Route::post('coupons', [$c, 'coupon'])->middleware('permission:commerce.storefront.marketing')->name('coupons.store');
    Route::put('coupons/{id}', [$c, 'coupon'])->middleware('permission:commerce.storefront.marketing')->name('coupons.update');
    Route::post('coupons/{id}/toggle', [$c, 'toggleCoupon'])->middleware('permission:commerce.storefront.marketing')->name('coupons.toggle');
    Route::delete('coupons/{id}', [$c, 'deleteCoupon'])->middleware('permission:commerce.storefront.marketing')->name('coupons.delete');
    Route::put('reviews/{id}', [$c, 'review'])->middleware('permission:commerce.storefront.reviews')->name('reviews.update');
});

Route::prefix('commerce/storefront')->name('commerce.storefront.')->group(function (): void {
    $c = AdminController::class;
    Route::post('contents', [$c, 'content'])->middleware('permission:commerce.storefront.pages')->name('contents.store');
    Route::put('contents/{id}', [$c, 'content'])->middleware('permission:commerce.storefront.pages')->name('contents.update');
    Route::delete('contents/{id}', [$c, 'deleteContent'])->middleware('permission:commerce.storefront.pages')->name('contents.destroy');
    Route::post('contents/{id}/reply', [$c, 'replyInquiry'])->middleware('permission:commerce.storefront.pages')->name('contents.reply');
    Route::put('domains/{id}/handle', [$c, 'renameDomain'])->middleware('permission:commerce.storefront.domains')->name('domains.rename');
    Route::post('credentials/generate', [$c, 'generateCredentials'])->middleware('permission:commerce.storefront.credentials')->name('credentials.generate');
    Route::put('credentials', [$c, 'updateCredentials'])->middleware('permission:commerce.storefront.credentials')->name('credentials.update');
    Route::put('push', [$c, 'updatePush'])->middleware('permission:commerce.storefront.credentials')->name('push.update');
    Route::post('push/test', [$c, 'testPush'])->middleware('permission:commerce.storefront.credentials')->name('push.test');
    Route::put('live-settings', [$c, 'liveSettings'])->middleware('permission:commerce.storefront.settings')->name('live.settings');
    Route::post('live-settings/verify-facebook', [$c, 'verifyFacebookLive'])->middleware('permission:commerce.storefront.settings')->name('live.verify-facebook');
    Route::post('live-settings/facebook/connect', [$c, 'connectFacebookLive'])->middleware(['permission:commerce.storefront.settings', 'can:meta-social.manage'])->name('live.facebook.connect');
    Route::post('lives', [$c, 'storeLive'])->middleware('permission:commerce.storefront.marketing')->name('lives.store');
    Route::post('lives/{id}/toggle-slider', [$c, 'toggleLiveSlider'])->middleware('permission:commerce.storefront.marketing')->name('lives.toggle-slider');
    Route::delete('lives/{id}', [$c, 'deleteLive'])->middleware('permission:commerce.storefront.marketing')->name('lives.destroy');
});

Route::prefix('commerce/referrals')->name('commerce.referrals.')->group(function (): void {
    $c = ReferralAdminController::class;
    Route::middleware('permission:commerce.referrals.view')->group(function () use ($c): void {
        Route::get('/', [$c, 'index'])->name('index');
        Route::get('export', [$c, 'export'])->name('export');
        Route::get('customers', [$c, 'customers'])->name('customers');
    });
    Route::middleware('permission:commerce.referrals.manage')->group(function () use ($c): void {
        Route::put('settings', [$c, 'saveSettings'])->name('settings');
        Route::post('slabs', [$c, 'saveSlab'])->name('slabs.store');
        Route::put('slabs/{id}', [$c, 'saveSlab'])->name('slabs.update');
        Route::delete('slabs/{id}', [$c, 'deleteSlab'])->name('slabs.destroy');
        Route::post('rules', [$c, 'saveRule'])->name('rules.store');
        Route::put('rules/{id}', [$c, 'saveRule'])->name('rules.update');
        Route::delete('rules/{id}', [$c, 'deleteRule'])->name('rules.destroy');
        Route::post('wallets/adjust', [$c, 'adjustWallet'])->name('wallets.adjust');
        Route::put('cashins/{id}', [$c, 'updateCashin'])->name('cashins.update');
    });
});

Route::prefix('commerce/country-prices')->name('commerce.country-prices.')->group(function (): void {
    $c = CountryPriceController::class;
    Route::middleware('permission:commerce.products.view')->group(function () use ($c): void {
        Route::get('/', [$c, 'index'])->name('index');
        Route::get('{id}', [$c, 'show'])->whereNumber('id')->name('show');
    });
    Route::middleware('permission:commerce.products.manage')->group(function () use ($c): void {
        Route::post('/', [$c, 'store'])->name('store');
        Route::put('{id}', [$c, 'update'])->whereNumber('id')->name('update');
        Route::put('{id}/products', [$c, 'updateProducts'])->whereNumber('id')->name('products');
        Route::delete('{id}', [$c, 'destroy'])->whereNumber('id')->name('destroy');
    });
});

Route::prefix('commerce/badges')->name('commerce.badges.')->group(function (): void {
    $c = CustomerBadgeAdminController::class;
    Route::get('/', [$c, 'index'])->middleware('permission:commerce.badges.view')->name('index');
    Route::middleware('permission:commerce.badges.manage')->group(function () use ($c): void {
        Route::post('/', [$c, 'save'])->name('store');
        Route::put('{id}', [$c, 'save'])->whereNumber('id')->name('update');
        Route::post('{id}/toggle', [$c, 'toggle'])->whereNumber('id')->name('toggle');
        Route::delete('{id}', [$c, 'destroy'])->whereNumber('id')->name('destroy');
    });
});

Route::prefix('commerce/smart-fit')->name('commerce.smart-fit.')->controller(SmartFitAdminController::class)->group(function (): void {
    Route::middleware('permission:commerce.products.view')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('test', 'test')->name('test');
    });
    Route::middleware('permission:commerce.products.manage')->group(function (): void {
        Route::put('settings', 'settings')->name('settings');
        Route::put('rules', 'rules')->name('rules');
        Route::delete('rules', 'reset')->name('rules.reset');
        Route::post('products/{product}/adjust', 'adjust')->whereNumber('product')->name('adjust');
    });
});

Route::prefix('commerce/trend-lab')->name('commerce.trend-lab.')->controller(TrendLabAdminController::class)->group(function (): void {
    Route::middleware('permission:commerce.trend-lab.view')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('{id}', 'show')->whereNumber('id')->name('show');
    });
    Route::middleware('permission:commerce.trend-lab.manage')->group(function (): void {
        Route::put('settings', 'settings')->name('settings');
        Route::get('create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::put('{id}', 'update')->whereNumber('id')->name('update');
        Route::put('{id}/status', 'status')->whereNumber('id')->name('status');
        Route::post('{id}/updates', 'advance')->whereNumber('id')->middleware('throttle:30,1')->name('advance');
        Route::delete('{id}', 'destroy')->whereNumber('id')->name('destroy');
    });
});

Route::prefix('commerce/refunds')->name('commerce.refunds.')->group(function (): void {
    $c = RefundAdminController::class;
    Route::middleware('permission:commerce.refunds.view')->group(function () use ($c): void {
        Route::get('/', [$c, 'index'])->name('index');
        Route::get('{id}', [$c, 'show'])->whereNumber('id')->name('show');
    });
    Route::middleware('permission:commerce.refunds.manage')->group(function () use ($c): void {
        Route::put('settings', [$c, 'saveSettings'])->name('settings');
        Route::put('{id}', [$c, 'transition'])->whereNumber('id')->name('transition');
    });
});

Route::prefix('commerce/withdrawals')->name('commerce.withdrawals.')->group(function (): void {
    $c = WithdrawalAdminController::class;
    Route::middleware('permission:commerce.referrals.view')->group(function () use ($c): void {
        Route::get('/', [$c, 'index'])->name('index');
        Route::get('export', [$c, 'export'])->name('export');
    });
    Route::middleware('permission:commerce.referrals.manage')->group(function () use ($c): void {
        Route::put('schedule', [$c, 'saveSchedule'])->name('schedule');
        Route::put('{id}', [$c, 'update'])->whereNumber('id')->name('update');
    });
});

Route::prefix('commerce/receivers')->name('commerce.receivers.')->group(function (): void {
    $c = PaymentReceiverController::class;
    Route::middleware('permission:commerce.orders.payments.view')->group(function () use ($c): void {
        Route::get('/', [$c, 'index'])->name('index');
        Route::get('settlements/{settlement}/proof', [$c, 'settlementProof'])->name('settlements.proof');
    });
    Route::middleware('permission:commerce.orders.payments.manage')->group(function () use ($c): void {
        Route::post('/', [$c, 'store'])->name('store');
        Route::put('{receiver}', [$c, 'update'])->whereNumber('receiver')->name('update');
        Route::delete('{receiver}', [$c, 'destroy'])->whereNumber('receiver')->name('destroy');
        Route::put('entries/{entry}', [$c, 'decide'])->name('entries.decide');
        Route::put('entries/{entry}/assign', [$c, 'assign'])->name('entries.assign');
        Route::post('{receiver}/accounts', [$c, 'storeAccount'])->whereNumber('receiver')->name('accounts.store');
        Route::delete('{receiver}/accounts/{account}', [$c, 'destroyAccount'])->whereNumber(['receiver', 'account'])->name('accounts.destroy');
        Route::put('settlements/{settlement}/received', [$c, 'received'])->name('settlements.received');
    });
});
