<?php

namespace App\Modules\Commerce\Storefront\Console;

use App\Modules\Commerce\Storefront\Models\CustomerBadge;
use App\Modules\Commerce\Storefront\Services\CustomerBadgeService;
use Illuminate\Console\Command;

class RecalculateCustomerBadges extends Command
{
    protected $signature = 'commerce:badges-recalculate {workspace? : Only this workspace}';

    protected $description = 'Give every customer the best badge they have earned (badges never move down)';

    public function handle(CustomerBadgeService $badges): int
    {
        $workspaces = $this->argument('workspace') !== null
            ? [(int) $this->argument('workspace')]
            : CustomerBadge::query()->where('active', true)->distinct()->pluck('workspace_id')->all();
        foreach ($workspaces as $workspace) {
            $badges->refreshWorkspace((int) $workspace);
            $this->info("Recalculated badges for workspace {$workspace}.");
        }

        return self::SUCCESS;
    }
}
