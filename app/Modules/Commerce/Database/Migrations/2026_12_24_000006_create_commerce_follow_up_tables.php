<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commerce_follow_up_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('first_channel', 20)->default('whatsapp');
            $table->foreignId('whatsapp_template_id')->nullable();
            $table->boolean('task_when_unreachable')->default(true);
            $table->json('steps')->nullable();
            $table->timestamps();
        });

        // One row per order and step: the unique key is what stops a customer hearing the same thing twice.
        Schema::create('commerce_follow_ups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('commerce_orders')->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable();
            $table->unsignedSmallInteger('days');
            $table->string('status', 20);
            $table->string('channel', 20)->nullable();
            $table->string('reason', 40)->nullable();
            $table->timestamps();
            $table->unique(['order_id', 'days']);
            $table->index(['workspace_id', 'created_at']);
            $table->index(['contact_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commerce_follow_ups');
        Schema::dropIfExists('commerce_follow_up_settings');
    }
};
