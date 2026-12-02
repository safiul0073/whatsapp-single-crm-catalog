<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commerce_checkout_submissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('customer_id')->nullable()->change();
        });
        Schema::table('commerce_coupon_usages', function (Blueprint $table): void {
            $table->unsignedBigInteger('customer_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        //
    }
};
