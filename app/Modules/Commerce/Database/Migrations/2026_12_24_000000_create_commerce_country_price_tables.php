<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commerce_price_countries', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $t->char('country_code', 2);
            $t->decimal('retail_percent', 6, 2)->default(0);
            $t->decimal('wholesale_percent', 6, 2)->default(0);
            $t->timestamps();
            $t->unique(['workspace_id', 'country_code'], 'price_countries_workspace_country_unique');
        });

        Schema::create('commerce_product_country_prices', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('price_country_id')->constrained('commerce_price_countries')->cascadeOnDelete();
            $t->foreignId('product_id')->constrained('commerce_products')->cascadeOnDelete();
            $t->decimal('single_piece_price', 14, 4)->nullable();
            $t->decimal('wholesale_price', 14, 4)->nullable();
            $t->json('pack_prices')->nullable();
            $t->timestamps();
            $t->unique(['price_country_id', 'product_id'], 'product_country_prices_country_product_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commerce_product_country_prices');
        Schema::dropIfExists('commerce_price_countries');
    }
};
