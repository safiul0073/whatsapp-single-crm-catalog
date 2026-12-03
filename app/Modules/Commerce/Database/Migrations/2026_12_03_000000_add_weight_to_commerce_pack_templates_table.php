<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('commerce_pack_templates') || Schema::hasColumn('commerce_pack_templates', 'target_weight_kg')) {
            return;
        }

        Schema::table('commerce_pack_templates', function (Blueprint $table): void {
            $table->decimal('target_weight_kg', 8, 3)->nullable()->after('max_pieces');
            $table->decimal('weight_tolerance_kg', 8, 3)->default(0.5)->after('target_weight_kg');
        });
    }

    public function down(): void
    {
        // The columns belong to the original create migration; fresh installs keep them.
    }
};
