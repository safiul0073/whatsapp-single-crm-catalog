<?php

use App\Modules\Crm\Http\Controllers\Api\Owner\OwnerCrmController;
use Illuminate\Support\Facades\Route;

Route::prefix('owner/workspaces/{workspace}/crm')->middleware('owner.store')->name('owner.crm.')->controller(OwnerCrmController::class)
    ->whereNumber(['workspace', 'lead', 'contact', 'task', 'pipeline', 'stage'])->group(function (): void {
        Route::middleware('permission:crm.view')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('leads/{lead}', 'show')->name('leads.show');
        });
        Route::middleware('permission:crm.manage')->group(function (): void {
            Route::post('leads', 'storeLead')->name('leads.store');
            Route::put('leads/{lead}/stage', 'moveLead')->name('leads.stage');
            Route::put('leads/{lead}/assign', 'assignLead')->name('leads.assign');
            Route::post('leads/{lead}/notes', 'addNote')->name('leads.notes.store');
            Route::post('leads/{lead}/won', 'markWon')->name('leads.won');
            Route::post('leads/{lead}/lost', 'markLost')->name('leads.lost');
            Route::post('contacts/{contact}/notes', 'addContactNote')->name('contacts.notes.store');
            Route::post('tasks', 'storeTask')->name('tasks.create');
            Route::post('tasks/{task}/complete', 'completeTask')->name('tasks.complete');
            Route::post('tasks/{task}/cancel', 'cancelTask')->name('tasks.cancel');
            Route::post('pipelines', 'storePipeline')->name('pipelines.store');
            Route::put('pipelines/{pipeline}', 'updatePipeline')->name('pipelines.update');
            Route::delete('pipelines/{pipeline}', 'destroyPipeline')->name('pipelines.destroy');
            Route::post('pipelines/{pipeline}/stages', 'storeStage')->name('stages.store');
            Route::put('stages/{stage}', 'updateStage')->name('stages.update');
            Route::delete('stages/{stage}', 'destroyStage')->name('stages.destroy');
        });
    });
