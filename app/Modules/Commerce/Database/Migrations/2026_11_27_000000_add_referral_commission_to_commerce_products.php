<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('commerce_products', 'referral_commission_type')) {
            Schema::table('commerce_products', function (Blueprint $table): void {
                $table->string('referral_commission_type', 10)->nullable();
                $table->decimal('referral_commission_value', 19, 4)->nullable();
            });
        }

        if (! Schema::hasColumn('commerce_referral_transactions', 'breakdown')) {
            Schema::table('commerce_referral_transactions', function (Blueprint $table): void {
                $table->json('breakdown')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('commerce_products', 'referral_commission_type')) {
            Schema::table('commerce_products', function (Blueprint $table): void {
                $table->dropColumn(['referral_commission_type', 'referral_commission_value']);
            });
        }

        if (Schema::hasColumn('commerce_referral_transactions', 'breakdown')) {
            Schema::table('commerce_referral_transactions', function (Blueprint $table): void {
                $table->dropColumn('breakdown');
            });
        }
    }
};
