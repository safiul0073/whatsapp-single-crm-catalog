<?php

use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Products created before selling modes existed were stored as "both"; they were always wholesale.
     */
    public function up(): void
    {
        $workspaceIds = DB::table('commerce_products')->where('selling_mode', 'both')->distinct()->pluck('workspace_id');

        DB::table('commerce_products')->where('selling_mode', 'both')->update(['selling_mode' => 'wholesale']);

        foreach ($workspaceIds as $workspaceId) {
            RevalidateStorefront::dispatch((int) $workspaceId, ['all']);
        }
    }

    /**
     * The previous "both" rows cannot be told apart once moved, so nothing is reverted.
     */
    public function down(): void {}
};
