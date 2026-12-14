<?php

namespace App\Modules\Shipping\Console;

use App\Modules\Shipping\Services\Rates\UpsZoneRateSync;
use Illuminate\Console\Command;

class SyncLiveShippingRates extends Command
{
    protected $signature = 'shipping:sync-live-rates {--workspace= : Only sync this workspace}';

    protected $description = 'Refresh storefront zone rates from the UPS Rating API for methods set to live UPS rates';

    public function handle(UpsZoneRateSync $sync): int
    {
        $workspace = $this->option('workspace') !== null ? (int) $this->option('workspace') : null;
        foreach ($sync->liveMethods($workspace) as $method) {
            $result = $sync->syncMethod($method);
            $this->line("{$method->name} (workspace {$method->workspace_id}): {$result['updated']} updated, {$result['failed']} failed");
        }

        return self::SUCCESS;
    }
}
