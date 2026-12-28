<?php

use App\Modules\Leads\Http\Controllers\Api\Owner\OwnerLeadController;
use Illuminate\Support\Facades\Route;

Route::prefix('owner/workspaces/{workspace}/leads')->middleware('owner.store')->name('owner.leads.')->controller(OwnerLeadController::class)
    ->whereNumber(['workspace', 'lead'])->group(function (): void {
        Route::get('/', 'index')->middleware('permission:leads.view')->name('index');
        Route::middleware('permission:leads.manage')->group(function (): void {
            Route::post('bulk-convert', 'bulkConvert')->name('bulk-convert');
            Route::post('bulk-delete', 'bulkDelete')->name('bulk-delete');
            Route::post('generate', 'generate')->middleware('throttle:10,1,owner.leads.generate')->name('generate');
            Route::put('{lead}', 'update')->name('update');
            Route::delete('{lead}', 'destroy')->name('destroy');
            Route::post('{lead}/convert', 'convert')->name('convert');
            Route::post('{lead}/message', 'sendMessage')->middleware('throttle:30,1,owner.leads.message')->name('send-message');
        });
    });
