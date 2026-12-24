<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commerce_live_sales_visitor_states', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->index();
            $table->foreignId('visitor_id')->unique();
            $table->foreignId('cart_id')->nullable();
            $table->string('current_path', 500)->nullable();
            $table->string('checkout_status', 20)->default('browsing');
            $table->foreignId('order_id')->nullable()->index();
            $table->timestamp('session_started_at');
            $table->timestamp('checkout_started_at')->nullable();
            $table->timestamp('stuck_alerted_at')->nullable();
            $table->timestamp('abandoned_alerted_at')->nullable();
            $table->timestamp('payment_alerted_at')->nullable();
            $table->timestamps();
            $table->index(['checkout_status', 'updated_at'], 'live_sales_states_status_idx');
        });

        Schema::create('commerce_live_sales_chats', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->index();
            $table->foreignId('visitor_id')->unique();
            $table->foreignId('agent_user_id')->nullable()->index();
            $table->string('status', 20)->default('open');
            $table->timestamp('agent_typing_at')->nullable();
            $table->timestamp('customer_typing_at')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
        });

        Schema::create('commerce_live_sales_proposals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->index();
            $table->foreignId('chat_id')->constrained('commerce_live_sales_chats')->cascadeOnDelete();
            $table->foreignId('visitor_id')->index();
            $table->foreignId('agent_user_id')->nullable()->index();
            $table->string('kind', 10);
            $table->string('token', 64)->unique();
            $table->json('items');
            $table->string('coupon_code')->nullable();
            $table->foreignId('coupon_id')->nullable()->index();
            $table->string('discount_type', 12)->nullable();
            $table->decimal('discount_value', 14, 4)->nullable();
            $table->text('note')->nullable();
            $table->json('shipping_address')->nullable();
            $table->string('currency', 3);
            $table->decimal('subtotal', 14, 4);
            $table->decimal('discount', 14, 4)->default(0);
            $table->decimal('total', 14, 4);
            $table->string('status', 20)->default('pending');
            $table->foreignId('cart_id')->nullable()->index();
            $table->foreignId('order_id')->nullable()->index();
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        Schema::create('commerce_live_sales_calls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->index();
            $table->foreignId('chat_id')->constrained('commerce_live_sales_chats')->cascadeOnDelete();
            $table->foreignId('visitor_id')->index();
            $table->foreignId('agent_user_id')->nullable()->index();
            $table->string('direction', 10);
            $table->string('media', 10);
            $table->string('status', 20)->default('ringing');
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->timestamps();
            $table->index(['workspace_id', 'created_at']);
        });

        Schema::create('commerce_live_sales_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('chat_id')->constrained('commerce_live_sales_chats')->cascadeOnDelete();
            $table->string('sender', 10);
            $table->foreignId('user_id')->nullable();
            $table->string('kind', 20)->default('text');
            $table->foreignId('proposal_id')->nullable();
            $table->json('meta')->nullable();
            $table->text('body');
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('seen_at')->nullable();
            $table->timestamps();
            $table->index(['chat_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commerce_live_sales_messages');
        Schema::dropIfExists('commerce_live_sales_calls');
        Schema::dropIfExists('commerce_live_sales_proposals');
        Schema::dropIfExists('commerce_live_sales_chats');
        Schema::dropIfExists('commerce_live_sales_visitor_states');
    }
};
