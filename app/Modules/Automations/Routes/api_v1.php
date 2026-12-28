<?php

use App\Modules\Automations\Http\Controllers\Api\Owner\OwnerAutomationController;
use Illuminate\Support\Facades\Route;

Route::prefix('owner/workspaces/{workspace}/automations')->middleware(['owner.store', 'permission:automations.manage'])->name('owner.automations.')->controller(OwnerAutomationController::class)
    ->whereNumber(['workspace', 'automation'])->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('builder', 'builder')->name('builder');
        Route::post('generate', 'generate')->name('generate');
        Route::post('test-flow', 'testFlow')->name('test-flow');
        Route::get('{automation}/edit', 'edit')->name('edit');
        Route::put('{automation}', 'update')->name('update');
        Route::patch('{automation}/toggle', 'toggle')->name('toggle');
        Route::delete('{automation}', 'destroy')->name('destroy');
    });
