<?php

namespace App\Modules\Manufacturing\Providers;

use App\Modules\Shared\Support\BasePanelModuleProvider;
use Illuminate\Support\Facades\Route;

class ManufacturingServiceProvider extends BasePanelModuleProvider
{
    protected function bootModule(array $module): void
    {
        Route::middleware('api')->group(__DIR__.'/../Routes/storefront.php');
    }

    public function register(): void {}
}
