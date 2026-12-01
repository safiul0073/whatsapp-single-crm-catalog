<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Custom manufacturing phase 2: samples, the manufacturing order with its proforma and
 * purchase order, payments against them, order-wise messaging, production stages and
 * shipments. All new tables; nothing here touches commerce orders or the cart.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mfg_number_sequences', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->string('type', 20);
            $t->unsignedInteger('next_value')->default(1);
            $t->timestamps();
            $t->unique(['workspace_id', 'type']);
        });

        Schema::create('mfg_samples', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('inquiry_id')->constrained('mfg_inquiries')->cascadeOnDelete();
            $t->string('number', 40);
            $t->string('status', 30)->default('requested');
            $t->unsignedBigInteger('fee_minor')->default(0);
            $t->string('currency', 3);
            $t->text('request_notes')->nullable();
            $t->text('staff_note')->nullable();
            $t->text('customer_feedback')->nullable();
            $t->string('requested_by_type', 20);
            $t->string('courier', 120)->nullable();
            $t->string('tracking_number', 120)->nullable();
            $t->timestamp('dispatched_at')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->index(['inquiry_id', 'status']);
        });

        Schema::create('mfg_orders', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('inquiry_id')->unique()->constrained('mfg_inquiries')->cascadeOnDelete();
            $t->foreignId('quotation_id')->nullable()->constrained('mfg_quotations')->nullOnDelete();
            $t->string('number', 40);
            $t->string('proforma_number', 40);
            $t->string('po_number', 40);
            $t->string('customer_po_number', 80)->nullable();
            $t->string('status', 30)->default('awaiting_advance');
            $t->json('items');
            $t->string('currency', 3);
            $t->unsignedBigInteger('total_minor');
            $t->unsignedTinyInteger('advance_percent')->default(50);
            $t->unsignedBigInteger('advance_minor');
            $t->unsignedBigInteger('paid_minor')->default(0);
            $t->date('expected_ship_date')->nullable();
            $t->timestamp('production_started_at')->nullable();
            $t->timestamps();
            $t->unique(['workspace_id', 'number']);
            $t->index(['workspace_id', 'status']);
        });

        Schema::create('mfg_payments', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('inquiry_id')->constrained('mfg_inquiries')->cascadeOnDelete();
            $t->foreignId('order_id')->nullable()->constrained('mfg_orders')->cascadeOnDelete();
            $t->foreignId('sample_id')->nullable()->constrained('mfg_samples')->cascadeOnDelete();
            $t->string('purpose', 20);
            $t->unsignedBigInteger('amount_minor');
            $t->string('currency', 3);
            $t->string('method', 80)->nullable();
            $t->string('reference', 120)->nullable();
            $t->string('status', 20)->default('submitted');
            $t->uuid('submission_reference');
            $t->text('customer_note')->nullable();
            $t->text('staff_note')->nullable();
            $t->string('submitted_by_type', 20);
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
            $t->unique(['workspace_id', 'submission_reference']);
            $t->index(['inquiry_id', 'status']);
        });

        Schema::create('mfg_messages', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('inquiry_id')->constrained('mfg_inquiries')->cascadeOnDelete();
            $t->string('sender_type', 20);
            $t->unsignedBigInteger('sender_id')->nullable();
            $t->text('body')->nullable();
            $t->boolean('internal')->default(false);
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
            $t->index(['inquiry_id', 'id']);
        });

        Schema::create('mfg_production_stages', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('order_id')->constrained('mfg_orders')->cascadeOnDelete();
            $t->string('key', 30);
            $t->string('label', 80);
            $t->unsignedSmallInteger('position');
            $t->string('status', 20)->default('pending');
            $t->unsignedTinyInteger('progress')->default(0);
            $t->date('planned_start')->nullable();
            $t->date('planned_end')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->text('notes')->nullable();
            $t->boolean('customer_visible')->default(true);
            $t->timestamps();
            $t->unique(['order_id', 'key']);
        });

        Schema::create('mfg_shipments', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('order_id')->constrained('mfg_orders')->cascadeOnDelete();
            $t->string('carrier', 120);
            $t->string('tracking_number', 120)->nullable();
            $t->string('tracking_url', 500)->nullable();
            $t->unsignedInteger('cartons')->nullable();
            $t->text('notes')->nullable();
            $t->timestamp('shipped_at');
            $t->timestamp('delivered_at')->nullable();
            $t->timestamps();
        });

        Schema::create('mfg_media', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('inquiry_id')->constrained('mfg_inquiries')->cascadeOnDelete();
            $t->string('owner_type', 20);
            $t->unsignedBigInteger('owner_id');
            $t->string('kind', 20);
            $t->string('disk', 40);
            $t->string('path', 500);
            $t->string('original_name', 255);
            $t->string('mime', 120)->nullable();
            $t->unsignedBigInteger('size')->default(0);
            $t->boolean('customer_visible')->default(true);
            $t->string('uploaded_by_type', 20);
            $t->unsignedBigInteger('uploaded_by_id')->nullable();
            $t->timestamps();
            $t->index(['owner_type', 'owner_id']);
        });
    }

    public function down(): void
    {
        foreach (['mfg_media', 'mfg_shipments', 'mfg_production_stages', 'mfg_messages', 'mfg_payments', 'mfg_orders', 'mfg_samples', 'mfg_number_sequences'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
