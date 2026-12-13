<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('commerce_pack_templates') && ! Schema::hasColumn('commerce_pack_templates', 'max_weight_kg')) {
            Schema::table('commerce_pack_templates', function (Blueprint $table): void {
                $table->json('product_ids')->nullable()->change();
                $table->decimal('max_weight_kg', 8, 3)->nullable()->after('weight_tolerance_kg');
                $table->decimal('min_weight_kg', 8, 3)->nullable()->after('max_weight_kg');
            });

            DB::table('commerce_pack_templates')->whereNotNull('target_weight_kg')->update([
                'max_weight_kg' => DB::raw('target_weight_kg + weight_tolerance_kg'),
                'min_weight_kg' => DB::raw('CASE WHEN target_weight_kg > weight_tolerance_kg THEN target_weight_kg - weight_tolerance_kg ELSE NULL END'),
            ]);
        }

        if (Schema::hasTable('commerce_products') && ! Schema::hasColumn('commerce_products', 'retail_source_product_id')) {
            Schema::table('commerce_products', function (Blueprint $table): void {
                $table->foreignId('retail_source_product_id')->nullable()->after('primary_media_id')->constrained('commerce_products')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        // The columns belong to the original create migrations; fresh installs keep them.
    }
};
