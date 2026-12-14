<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('shipping_methods') && ! Schema::hasColumn('shipping_methods', 'live_carrier_account_id')) {
            Schema::table('shipping_methods', function (Blueprint $table): void {
                $table->foreignId('live_carrier_account_id')->nullable()->after('round_up_to_kg')
                    ->constrained('shipping_carrier_accounts')->nullOnDelete();
                $table->string('live_service_code', 10)->nullable()->after('live_carrier_account_id');
                $table->decimal('live_markup_percent', 6, 2)->nullable()->after('live_service_code');
                $table->decimal('live_markup_fixed', 19, 4)->nullable()->after('live_markup_percent');
                $table->timestamp('live_synced_at')->nullable()->after('live_markup_fixed');
                $table->string('live_sync_error', 255)->nullable()->after('live_synced_at');
            });
        }

        if (Schema::hasTable('shipping_zones') && ! Schema::hasColumn('shipping_zones', 'quote_country_code')) {
            Schema::table('shipping_zones', function (Blueprint $table): void {
                $table->string('quote_country_code', 2)->nullable()->after('extra_charge');
                $table->string('quote_postal_code', 20)->nullable()->after('quote_country_code');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('shipping_methods', 'live_carrier_account_id')) {
            Schema::table('shipping_methods', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('live_carrier_account_id');
                $table->dropColumn(['live_service_code', 'live_markup_percent', 'live_markup_fixed', 'live_synced_at', 'live_sync_error']);
            });
        }
        if (Schema::hasColumn('shipping_zones', 'quote_country_code')) {
            Schema::table('shipping_zones', fn (Blueprint $table) => $table->dropColumn(['quote_country_code', 'quote_postal_code']));
        }
    }
};
