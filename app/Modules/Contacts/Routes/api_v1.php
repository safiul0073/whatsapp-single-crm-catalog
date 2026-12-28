<?php

use App\Modules\Contacts\Http\Controllers\Api\Owner\OwnerContactController;
use App\Modules\Contacts\Http\Controllers\Api\Owner\OwnerContactGroupController;
use App\Modules\Contacts\Http\Controllers\Api\Owner\OwnerContactImportController;
use App\Modules\Contacts\Http\Controllers\Api\Owner\OwnerContactTagController;
use App\Modules\Contacts\Http\Controllers\User\ContactController;
use App\Modules\Contacts\Http\Controllers\User\ContactImportController;
use Illuminate\Support\Facades\Route;

Route::prefix('owner/workspaces/{workspace}')->middleware('owner.store')->whereNumber(['workspace', 'contact', 'group', 'tag', 'import'])->name('owner.')->group(function (): void {
    Route::prefix('contacts')->name('contacts.')->controller(OwnerContactController::class)->group(function (): void {
        Route::middleware('permission:contacts.view|contacts.assigned_only')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('export', [ContactController::class, 'export'])->name('export');
            Route::get('{contact}', 'show')->name('show');
        });
        Route::get('search', 'search')->middleware('permission:contacts.view|contacts.assigned_only|contacts.manage')->name('search');
        Route::middleware('permission:contacts.manage')->group(function (): void {
            Route::post('/', 'store')->name('store');
            Route::post('bulk/tag', 'bulkTag')->name('bulk.tag');
            Route::post('bulk/group', 'bulkGroup')->name('bulk.group');
            Route::delete('bulk', 'bulkDelete')->name('bulk.delete');
            Route::put('{contact}', 'update')->name('update');
            Route::delete('{contact}', 'destroy')->name('destroy');
        });
    });

    Route::middleware('permission:contacts.manage')->group(function (): void {
        Route::prefix('groups')->name('groups.')->controller(OwnerContactGroupController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::get('{group}', 'preview')->name('preview');
            Route::put('{group}', 'update')->name('update');
            Route::delete('{group}', 'destroy')->name('destroy');
            Route::post('{group}/duplicate', 'duplicate')->name('duplicate');
            Route::post('{group}/contacts', 'attach')->name('contacts.attach');
            Route::delete('{group}/contacts/{contact}', 'detach')->name('contacts.detach');
        });
        Route::prefix('tags')->name('tags.')->controller(OwnerContactTagController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::put('{tag}', 'update')->name('update');
            Route::delete('{tag}', 'destroy')->name('destroy');
        });
        Route::prefix('imports')->name('imports.')->controller(OwnerContactImportController::class)->group(function (): void {
            Route::get('/', 'history')->name('history');
            Route::post('/', 'upload')->name('upload');
            Route::post('sheets', [ContactImportController::class, 'sheets'])->name('sheets');
            Route::post('{import}/process', 'process')->name('process');
            Route::get('{import}', 'show')->name('show');
        });
    });
});
