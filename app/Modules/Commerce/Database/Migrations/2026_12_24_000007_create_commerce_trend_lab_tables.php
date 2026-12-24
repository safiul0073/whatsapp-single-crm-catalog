<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commerce_trend_ideas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // Empty for a design the store itself puts up for voting.
            $table->foreignId('customer_id')->nullable()->constrained('commerce_customers')->nullOnDelete();
            $table->string('kind', 20);
            $table->string('title', 120);
            $table->text('description')->nullable();
            $table->string('color', 60)->nullable();
            $table->string('season', 20)->nullable();
            $table->unsignedSmallInteger('season_year')->nullable();
            $table->json('photos')->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('stage', 20)->default('collecting');
            $table->unsignedSmallInteger('pieces_per_set')->nullable();
            $table->foreignId('product_id')->nullable()->constrained('commerce_products')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'status', 'stage']);
        });

        // A customer's vote and the quantity they would buy. This is interest, never an order.
        Schema::create('commerce_trend_interests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('idea_id')->constrained('commerce_trend_ideas')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('commerce_customers')->cascadeOnDelete();
            $table->boolean('voted')->default(false);
            $table->unsignedInteger('sets')->nullable();
            $table->decimal('target_price', 14, 4)->nullable();
            $table->string('currency', 3)->nullable();
            $table->timestamps();
            $table->unique(['idea_id', 'customer_id']);
        });

        Schema::create('commerce_trend_updates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('idea_id')->constrained('commerce_trend_ideas')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('stage', 20);
            $table->string('message', 500)->nullable();
            $table->boolean('notified')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commerce_trend_updates');
        Schema::dropIfExists('commerce_trend_interests');
        Schema::dropIfExists('commerce_trend_ideas');
    }
};
