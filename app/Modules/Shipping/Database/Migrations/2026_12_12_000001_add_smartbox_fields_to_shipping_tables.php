<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('shipping_rates') && ! Schema::hasColumn('shipping_rates', 'is_sample')) {
            Schema::table('shipping_rates', function (Blueprint $table): void {
                $table->boolean('is_sample')->default(false)->after('is_active');
            });
        }

        if (Schema::hasTable('shipping_zones') && ! Schema::hasColumn('shipping_zones', 'fuel_surcharge_percent')) {
            Schema::table('shipping_zones', function (Blueprint $table): void {
                $table->decimal('fuel_surcharge_percent', 6, 2)->nullable()->after('is_active');
                $table->decimal('extra_charge', 19, 4)->nullable()->after('fuel_surcharge_percent');
            });
        }

        if (Schema::hasTable('shipping_methods') && ! Schema::hasColumn('shipping_methods', 'round_up_to_kg')) {
            Schema::table('shipping_methods', function (Blueprint $table): void {
                $table->decimal('round_up_to_kg', 8, 3)->nullable()->after('estimated_delivery_max_days');
            });
        }
    }

    public function down(): void
    {
        foreach (['shipping_rates' => ['is_sample'], 'shipping_zones' => ['fuel_surcharge_percent', 'extra_charge'], 'shipping_methods' => ['round_up_to_kg']] as $table => $columns) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $columns[0])) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($columns));
            }
        }
    }
};
