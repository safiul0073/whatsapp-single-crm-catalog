<?php

use App\Modules\AutoReplies\Http\Controllers\Api\Owner\OwnerAutoReplyController;
use Illuminate\Support\Facades\Route;

Route::prefix('owner/workspaces/{workspace}/auto-replies')->middleware(['owner.store', 'permission:automations.manage'])->name('owner.auto-replies.')->controller(OwnerAutoReplyController::class)
    ->whereNumber(['workspace', 'autoReply'])->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('create', 'create')->name('create');
        Route::post('files', 'upload')->name('files');
        Route::get('{autoReply}/edit', 'edit')->name('edit');
        Route::put('{autoReply}', 'update')->name('update');
        Route::patch('{autoReply}/toggle', 'toggle')->name('toggle');
        Route::delete('{autoReply}', 'destroy')->name('destroy');
    });
