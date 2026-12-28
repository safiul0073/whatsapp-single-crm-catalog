<?php

use App\Modules\Chatbots\Http\Controllers\Api\Owner\OwnerChatbotController;
use App\Modules\Chatbots\Http\Controllers\Api\Owner\OwnerChatbotWidgetController;
use Illuminate\Support\Facades\Route;

Route::prefix('owner/workspaces/{workspace}/chatbots')->middleware(['owner.store', 'permission:chatbots.manage'])->name('owner.chatbots.')
    ->whereNumber(['workspace', 'chatbot', 'widget'])->group(function (): void {
        Route::controller(OwnerChatbotController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::get('create', 'create')->name('create');
            Route::post('persona', 'persona')->name('persona.generate');
            Route::get('channels', 'channels')->name('channel-ai.edit');
            Route::put('channels', 'updateChannels')->name('channel-ai.update');
            Route::get('{chatbot}', 'config')->name('config');
            Route::put('{chatbot}', 'update')->name('update');
            Route::patch('{chatbot}/toggle', 'toggle')->name('toggle');
            Route::delete('{chatbot}', 'destroy')->name('destroy');
            Route::post('{chatbot}/test', 'test')->name('test');
        });
        Route::controller(OwnerChatbotWidgetController::class)->prefix('widgets')->name('widgets.')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::put('{widget}', 'update')->name('update');
            Route::delete('{widget}', 'destroy')->name('destroy');
        });
    });
