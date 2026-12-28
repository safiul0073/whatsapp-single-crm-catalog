<?php

use App\Modules\Inbox\Http\Controllers\Api\MobileInboxController;
use App\Modules\Inbox\Http\Controllers\Api\Owner\OwnerInboxController;
use App\Modules\Workspaces\Http\Middleware\ResolveMobileWorkspace;
use Illuminate\Support\Facades\Route;

Route::prefix('mobile/workspaces/{workspace}/inbox')->middleware(['auth:sanctum', ResolveMobileWorkspace::class])->group(function (): void {
    Route::get('conversations', [MobileInboxController::class, 'index']);
    Route::get('conversations/{conversation}', [MobileInboxController::class, 'show']);
    Route::post('conversations/{conversation}/read', [MobileInboxController::class, 'markRead']);
    Route::post('conversations/{conversation}/messages', [MobileInboxController::class, 'store']);
    Route::post('conversations/{conversation}/ai-reply', [MobileInboxController::class, 'aiReply']);
    Route::post('conversations/{conversation}/ai-pause', [MobileInboxController::class, 'aiPause']);
    Route::post('conversations/{conversation}/messenger-offers', [MobileInboxController::class, 'messengerOffers']);
});

Route::prefix('owner/workspaces/{workspace}/inbox')->middleware('owner.store')->whereNumber(['workspace', 'conversation', 'contact'])->name('owner.inbox.')->group(function (): void {
    Route::middleware('permission:inbox.view|inbox.assigned_only')->group(function (): void {
        Route::get('conversations', [MobileInboxController::class, 'index'])->name('conversations');
        Route::get('conversations/{conversation}', [MobileInboxController::class, 'show'])->name('conversations.show');
        Route::post('conversations/{conversation}/read', [MobileInboxController::class, 'markRead'])->name('conversations.read');
        Route::get('conversations/{conversation}/crm', [OwnerInboxController::class, 'crm'])->middleware('permission:crm.view')->name('conversations.crm');
        Route::post('contacts/{contact}/conversation', [OwnerInboxController::class, 'contactConversation'])->name('contacts.conversation');
        Route::post('contacts/{contact}/telegram-link', [OwnerInboxController::class, 'telegramLink'])->middleware('permission:contacts.view|contacts.assigned_only')->name('contacts.telegram-link');
    });
    Route::middleware('permission:inbox.reply')->group(function (): void {
        Route::post('conversations/{conversation}/messages', [MobileInboxController::class, 'store'])->middleware('throttle:60,1,owner.inbox.send')->name('conversations.messages.store');
        Route::post('conversations/{conversation}/ai-reply', [MobileInboxController::class, 'aiReply'])->middleware('throttle:20,1,owner.inbox.ai')->name('conversations.ai-reply');
        Route::post('conversations/{conversation}/ai-pause', [MobileInboxController::class, 'aiPause'])->name('conversations.ai-pause');
        Route::post('conversations/{conversation}/messenger-offers', [MobileInboxController::class, 'messengerOffers'])->name('conversations.messenger-offers');
        Route::post('conversations/{conversation}/automation', [OwnerInboxController::class, 'automation'])->name('conversations.automation');
    });
});
