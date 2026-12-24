<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commerce_customer_badges', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $t->string('name', 60);
            $t->string('color', 7)->default('#9CA3AF');
            $t->string('icon', 30)->default('medal');
            $t->string('description', 500)->nullable();
            $t->unsignedInteger('rank');
            $t->string('match', 3)->default('any');
            $t->unsignedInteger('min_orders')->nullable();
            $t->decimal('min_spend', 14, 4)->nullable();
            $t->unsignedInteger('min_referrals')->nullable();
            $t->string('discount_type', 12)->default('none');
            $t->decimal('discount_value', 14, 4)->default(0);
            $t->decimal('max_discount', 14, 4)->nullable();
            $t->decimal('discount_min_order', 14, 4)->nullable();
            $t->boolean('free_shipping')->default(false);
            $t->decimal('free_shipping_min_order', 14, 4)->nullable();
            $t->string('applies_to', 10)->default('all');
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['workspace_id', 'rank']);
        });

        Schema::create('commerce_customer_badge_awards', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $t->foreignId('customer_id')->constrained('commerce_customers')->cascadeOnDelete();
            $t->foreignId('badge_id')->constrained('commerce_customer_badges')->cascadeOnDelete();
            $t->string('reason', 20);
            $t->boolean('current')->default(false);
            $t->timestamp('awarded_at');
            $t->timestamps();
            $t->index(['workspace_id', 'badge_id', 'current'], 'badge_awards_workspace_badge_current_idx');
            $t->index(['customer_id', 'current'], 'badge_awards_customer_current_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commerce_customer_badge_awards');
        Schema::dropIfExists('commerce_customer_badges');
    }
};
