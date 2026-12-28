<?php

use App\Modules\Workspaces\Http\Controllers\Api\MobileDeviceController;
use App\Modules\Workspaces\Http\Controllers\Api\MobileWorkspaceController;
use App\Modules\Workspaces\Http\Controllers\Api\Owner\OwnerStoreController;
use App\Modules\Workspaces\Http\Controllers\Api\Owner\OwnerTeamController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->get('mobile/workspaces', [MobileWorkspaceController::class, 'index']);
Route::middleware('auth:sanctum')->post('mobile/devices', [MobileDeviceController::class, 'store']);
Route::middleware('auth:sanctum')->delete('mobile/devices', [MobileDeviceController::class, 'destroy']);

Route::prefix('owner/workspaces')->name('owner.')->group(function (): void {
    Route::get('/', [OwnerStoreController::class, 'index'])->middleware('owner.account')->name('stores.index');
    Route::get('{workspace}', [OwnerStoreController::class, 'show'])->middleware('owner.store')->whereNumber('workspace')->name('stores.show');
});

Route::prefix('owner/workspaces/{workspace}/team')->name('owner.workspaces.team')->middleware(['owner.store', 'can:team.manage'])
    ->whereNumber(['workspace', 'member', 'invitation', 'role'])->controller(OwnerTeamController::class)->group(function (): void {
        Route::get('/', 'index');
        Route::post('/', 'store')->name('.store');
        Route::post('invite', 'invite')->middleware('throttle:30,1,owner.team.invite')->name('.invite');
        Route::post('invitations/{invitation}/resend', 'resendInvite')->middleware('throttle:10,1,owner.team.resend')->name('.invitations.resend');
        Route::delete('invitations/{invitation}', 'revokeInvite')->name('.invitations.revoke');
        Route::post('roles', 'storeRole')->name('.roles.store');
        Route::put('roles/{role}/permissions', 'updateRolePermissions')->name('.roles.permissions.update');
        Route::delete('roles/{role}', 'destroyRole')->name('.roles.destroy');
        Route::put('{member}', 'update')->name('.update');
        Route::delete('{member}', 'destroy')->name('.destroy');
    });
