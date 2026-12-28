<?php

use App\Modules\Campaigns\Http\Controllers\Api\Owner\OwnerCampaignController;
use Illuminate\Support\Facades\Route;

Route::prefix('owner/workspaces/{workspace}/campaigns')->middleware('owner.store')->name('owner.campaigns.')->controller(OwnerCampaignController::class)
    ->whereNumber(['workspace', 'campaign'])->group(function (): void {
        Route::middleware('permission:campaigns.view')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('{campaign}/report', 'report')->name('report');
            Route::get('{campaign}/export', 'export')->name('export');
        });
        Route::middleware('permission:campaigns.create')->group(function (): void {
            Route::get('create', 'create')->name('create');
            Route::post('audience', 'audience')->name('audience');
            Route::post('doctor', 'doctor')->name('doctor');
            Route::post('/', 'store')->name('store');
        });
        Route::middleware('permission:campaigns.manage')->group(function (): void {
            Route::get('{campaign}/edit', 'edit')->name('edit');
            Route::put('{campaign}', 'update')->name('update');
            Route::delete('{campaign}', 'destroy')->name('destroy');
            Route::post('{campaign}/pause', 'pause')->name('pause');
            Route::post('{campaign}/resume', 'resume')->name('resume');
            Route::post('{campaign}/cancel', 'cancel')->name('cancel');
            Route::post('{campaign}/duplicate', 'duplicate')->name('duplicate');
            Route::post('{campaign}/re-run', 'reRun')->name('re-run');
        });
    });
