<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('commerce_products', 'smart_fit')) {
            Schema::table('commerce_products', function (Blueprint $table): void {
                $table->json('smart_fit')->nullable();
            });
        }

        if (! Schema::hasColumn('commerce_product_reviews', 'fit_feedback')) {
            Schema::table('commerce_product_reviews', function (Blueprint $table): void {
                $table->string('fit_feedback', 20)->nullable();
                $table->string('fit_size', 80)->nullable();
                $table->timestamp('fit_feedback_at')->nullable();
            });
        }

        if (! Schema::hasTable('commerce_customer_body_profiles')) {
            Schema::create('commerce_customer_body_profiles', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
                $table->foreignId('customer_id')->unique()->constrained('commerce_customers')->cascadeOnDelete();
                // Encrypted: height, weight and measurements are nobody's business but the customer's.
                $table->text('measurements');
                $table->timestamp('consented_at');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        // The product and review columns belong to the original create migrations; fresh installs keep them.
        Schema::dropIfExists('commerce_customer_body_profiles');
    }
};
