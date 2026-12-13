<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('commerce_product_reviews') && ! Schema::hasColumn('commerce_product_reviews', 'media')) {
            Schema::table('commerce_product_reviews', function (Blueprint $table): void {
                $table->json('media')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('commerce_product_reviews') && Schema::hasColumn('commerce_product_reviews', 'media')) {
            Schema::table('commerce_product_reviews', function (Blueprint $table): void {
                $table->dropColumn('media');
            });
        }
    }
};
