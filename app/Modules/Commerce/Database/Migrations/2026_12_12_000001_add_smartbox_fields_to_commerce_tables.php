<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('commerce_pack_templates') && ! Schema::hasColumn('commerce_pack_templates', 'packaging_weight_kg')) {
            Schema::table('commerce_pack_templates', function (Blueprint $table): void {
                $table->decimal('packaging_weight_kg', 8, 3)->nullable()->after('min_weight_kg');
            });
        }

        if (Schema::hasTable('commerce_products') && ! Schema::hasColumn('commerce_products', 'suggested_resale_price')) {
            Schema::table('commerce_products', function (Blueprint $table): void {
                $table->decimal('suggested_resale_price', 19, 4)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('commerce_pack_templates') && Schema::hasColumn('commerce_pack_templates', 'packaging_weight_kg')) {
            Schema::table('commerce_pack_templates', fn (Blueprint $table) => $table->dropColumn('packaging_weight_kg'));
        }
        if (Schema::hasTable('commerce_products') && Schema::hasColumn('commerce_products', 'suggested_resale_price')) {
            Schema::table('commerce_products', fn (Blueprint $table) => $table->dropColumn('suggested_resale_price'));
        }
    }
};
