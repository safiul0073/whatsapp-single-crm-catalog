<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commerce_live_sales_assists', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->index();
            $table->foreignId('visitor_id')->index();
            $table->foreignId('agent_user_id')->nullable()->index();
            $table->string('status', 12)->default('invited');
            $table->json('selection')->nullable();
            $table->json('snapshot')->nullable();
            $table->json('events')->nullable();
            $table->string('ended_by', 10)->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commerce_live_sales_assists');
    }
};
