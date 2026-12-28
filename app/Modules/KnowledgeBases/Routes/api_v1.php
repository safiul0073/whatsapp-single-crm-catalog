<?php

use App\Modules\KnowledgeBases\Http\Controllers\Api\Owner\OwnerKnowledgeBaseController;
use Illuminate\Support\Facades\Route;

Route::prefix('owner/workspaces/{workspace}')->middleware(['owner.store', 'permission:chatbots.manage'])->name('owner.knowledge-bases.')->controller(OwnerKnowledgeBaseController::class)
    ->whereNumber(['workspace', 'knowledgeBase', 'source'])->group(function (): void {
        Route::get('knowledge-bases', 'index')->name('index');
        Route::post('knowledge-bases', 'store')->name('store');
        Route::post('knowledge-bases/refresh-defaults', 'refreshDefaults')->name('refresh-defaults');
        Route::get('knowledge-bases/{knowledgeBase}', 'show')->name('show');
        Route::put('knowledge-bases/{knowledgeBase}', 'update')->name('update');
        Route::delete('knowledge-bases/{knowledgeBase}', 'destroy')->name('destroy');
        Route::post('knowledge-bases/{knowledgeBase}/sources', 'storeSource')->name('sources.store');
        Route::post('knowledge-base-sources/{source}/reindex', 'reindexSource')->name('sources.reindex');
        Route::delete('knowledge-base-sources/{source}', 'destroySource')->name('sources.destroy');
    });
