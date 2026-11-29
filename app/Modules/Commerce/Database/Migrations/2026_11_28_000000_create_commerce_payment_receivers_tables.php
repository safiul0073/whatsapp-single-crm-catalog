<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payment receivers are the people whose personal accounts (Zelle, Venmo, Cash App, Remitly, ...) collect customer payments.
 * Accounts are never shown on the storefront: the owner shares one privately and the customer types the receiver name
 * with their receipt. A matching account links the receipt to its receiver; otherwise the owner assigns it.
 * Confirmed receipts add to the receiver's balance and settlements record the money handed over to the owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commerce_payment_receivers', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $t->string('name', 120);
            $t->string('username', 60);
            $t->string('phone', 40)->nullable();
            $t->string('password');
            $t->boolean('active')->default(true);
            $t->timestamp('last_login_at')->nullable();
            $t->timestamps();
            $t->unique(['workspace_id', 'username'], 'commerce_payment_receivers_username_unique');
        });

        Schema::create('commerce_receiver_accounts', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $t->foreignId('receiver_id')->constrained('commerce_payment_receivers')->cascadeOnDelete();
            $t->string('service', 100);
            $t->string('account_name', 120);
            $t->string('normalized_name', 120);
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->index(['workspace_id', 'normalized_name'], 'commerce_receiver_accounts_name_index');
        });

        Schema::create('commerce_receiver_entries', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $t->foreignId('receiver_id')->nullable()->constrained('commerce_payment_receivers')->nullOnDelete();
            $t->foreignId('order_id')->constrained('commerce_orders')->cascadeOnDelete();
            $t->string('payment_method_id', 60);
            $t->string('payment_method_name', 100);
            $t->string('receiver_name', 120)->nullable();
            $t->bigInteger('amount_minor');
            $t->string('currency', 3);
            $t->string('transaction_id', 150)->nullable();
            $t->string('status', 20)->default('pending');
            $t->string('decided_by_type', 20)->nullable();
            $t->unsignedBigInteger('decided_by_id')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('note', 500)->nullable();
            $t->timestamps();
            $t->unique('order_id', 'commerce_receiver_entries_order_unique');
            $t->index(['workspace_id', 'status'], 'commerce_receiver_entries_status_index');
            $t->index(['receiver_id', 'status'], 'commerce_receiver_entries_receiver_status_index');
        });

        Schema::create('commerce_receiver_settlements', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $t->foreignId('receiver_id')->constrained('commerce_payment_receivers')->cascadeOnDelete();
            $t->bigInteger('amount_minor');
            $t->string('currency', 3);
            $t->string('method', 100);
            $t->string('reference', 150)->nullable();
            $t->string('proof_path')->nullable();
            $t->string('note', 500)->nullable();
            $t->string('status', 20)->default('sent');
            $t->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('received_at')->nullable();
            $t->timestamps();
            $t->index(['workspace_id', 'status'], 'commerce_receiver_settlements_status_index');
            $t->index(['receiver_id', 'status'], 'commerce_receiver_settlements_receiver_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commerce_receiver_settlements');
        Schema::dropIfExists('commerce_receiver_entries');
        Schema::dropIfExists('commerce_receiver_accounts');
        Schema::dropIfExists('commerce_payment_receivers');
    }
};
