<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Production ran the live sales migration before these columns were added to it. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['checkout_started_at', 'stuck_alerted_at'] as $column) {
            if (! Schema::hasColumn('commerce_live_sales_visitor_states', $column)) {
                Schema::table('commerce_live_sales_visitor_states', function (Blueprint $table) use ($column): void {
                    $table->timestamp($column)->nullable();
                });
            }
        }
        if (! Schema::hasColumn('commerce_live_sales_proposals', 'coupon_id')) {
            Schema::table('commerce_live_sales_proposals', function (Blueprint $table): void {
                $table->foreignId('coupon_id')->nullable()->index();
            });
        }
        if (! Schema::hasColumn('commerce_live_sales_proposals', 'discount_type')) {
            Schema::table('commerce_live_sales_proposals', function (Blueprint $table): void {
                $table->string('discount_type', 12)->nullable();
            });
        }
        if (! Schema::hasColumn('commerce_live_sales_proposals', 'discount_value')) {
            Schema::table('commerce_live_sales_proposals', function (Blueprint $table): void {
                $table->decimal('discount_value', 14, 4)->nullable();
            });
        }
    }

    /** The columns belong to the original migration, which drops them with its tables. */
    public function down(): void {}
};
