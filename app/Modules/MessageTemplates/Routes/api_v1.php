<?php

use App\Modules\MessageTemplates\Http\Controllers\Api\Owner\OwnerMessageTemplateController;
use Illuminate\Support\Facades\Route;

Route::prefix('owner/workspaces/{workspace}/templates')->middleware(['owner.store', 'permission:templates.manage'])->name('owner.message-templates.')->controller(OwnerMessageTemplateController::class)
    ->whereNumber(['workspace', 'template'])->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::post('generate', 'generate')->name('generate');
        Route::post('sync', 'sync')->name('sync');
        Route::get('{template}/edit', 'edit')->name('edit');
        Route::put('{template}', 'update')->name('update');
        Route::delete('{template}', 'destroy')->name('destroy');
        Route::post('{template}/submit', 'submit')->name('submit');
    });
