<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Custom garment manufacturing (B2B). Kept apart from the ready-made catalog, cart and
 * checkout: nothing here references commerce orders. Costing tables are internal only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mfg_settings', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('workspace_id')->unique()->constrained()->cascadeOnDelete();
            $t->boolean('enabled')->default(false);
            $t->string('inquiry_prefix', 12)->default('MFG-');
            $t->string('quotation_prefix', 12)->default('QT-');
            $t->unsignedTinyInteger('number_digits')->default(5);
            $t->unsignedInteger('next_inquiry_sequence')->default(1);
            $t->unsignedInteger('next_quotation_sequence')->default(1);
            $t->decimal('default_margin_percent', 6, 2)->default(25);
            $t->unsignedInteger('default_min_qty')->default(100);
            $t->unsignedSmallInteger('quotation_valid_days')->default(15);
            $t->json('options')->nullable();
            $t->timestamps();
        });

        Schema::create('mfg_product_types', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->string('description', 500)->nullable();
            $t->string('image', 500)->nullable();
            $t->unsignedInteger('min_qty')->default(100);
            $t->json('fabrics')->nullable();
            $t->json('gsm_options')->nullable();
            $t->boolean('active')->default(true);
            $t->unsignedInteger('position')->default(0);
            $t->timestamps();
            $t->index(['workspace_id', 'active', 'position']);
        });

        Schema::create('mfg_inquiries', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->uuid('submission_reference');
            $t->unsignedBigInteger('customer_id')->nullable()->index();
            $t->unsignedBigInteger('contact_id')->nullable()->index();
            $t->foreignId('product_type_id')->nullable()->constrained('mfg_product_types')->nullOnDelete();
            $t->string('product_name', 160);
            $t->string('fabric', 120)->nullable();
            $t->unsignedSmallInteger('gsm')->nullable();
            $t->json('colors')->nullable();
            $t->json('size_breakdown');
            $t->unsignedInteger('total_qty');
            $t->json('customization')->nullable();
            $t->unsignedBigInteger('target_price_minor')->nullable();
            $t->string('currency', 3);
            $t->date('required_by')->nullable();
            $t->string('delivery_destination', 500)->nullable();
            $t->text('notes')->nullable();
            $t->string('status', 30)->default('submitted');
            $t->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('assigned_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['workspace_id', 'number']);
            $t->unique(['workspace_id', 'submission_reference']);
            $t->index(['workspace_id', 'status']);
            $t->index(['workspace_id', 'assigned_to']);
        });

        Schema::create('mfg_inquiry_files', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('inquiry_id')->constrained('mfg_inquiries')->cascadeOnDelete();
            $t->string('kind', 20);
            $t->string('disk', 40);
            $t->string('path', 500);
            $t->string('original_name', 255);
            $t->string('mime', 120)->nullable();
            $t->unsignedBigInteger('size')->default(0);
            $t->string('uploaded_by_type', 20);
            $t->unsignedBigInteger('uploaded_by_id')->nullable();
            $t->timestamps();
        });

        Schema::create('mfg_costings', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('inquiry_id')->constrained('mfg_inquiries')->cascadeOnDelete();
            $t->unsignedInteger('version');
            $t->unsignedInteger('quantity');
            $t->unsignedBigInteger('total_cost_minor')->default(0);
            $t->unsignedBigInteger('unit_cost_minor')->default(0);
            $t->decimal('margin_percent', 6, 2)->default(0);
            $t->unsignedBigInteger('unit_price_minor')->default(0);
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['inquiry_id', 'version']);
        });

        Schema::create('mfg_costing_lines', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('costing_id')->constrained('mfg_costings')->cascadeOnDelete();
            $t->string('category', 20);
            $t->string('description', 255)->nullable();
            $t->string('basis', 10)->default('per_piece');
            $t->decimal('qty', 12, 3)->default(1);
            $t->unsignedBigInteger('unit_cost_minor')->default(0);
            $t->unsignedBigInteger('amount_minor')->default(0);
            $t->unsignedInteger('position')->default(0);
            $t->timestamps();
        });

        Schema::create('mfg_quotations', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('inquiry_id')->constrained('mfg_inquiries')->cascadeOnDelete();
            $t->string('number', 40);
            $t->unsignedInteger('version');
            $t->foreignId('costing_id')->nullable()->constrained('mfg_costings')->nullOnDelete();
            $t->json('items');
            $t->unsignedBigInteger('subtotal_minor')->default(0);
            $t->unsignedBigInteger('discount_minor')->default(0);
            $t->unsignedBigInteger('total_minor')->default(0);
            $t->string('currency', 3);
            $t->date('valid_until')->nullable();
            $t->unsignedSmallInteger('lead_time_days')->nullable();
            $t->text('terms')->nullable();
            $t->string('status', 30)->default('draft');
            $t->text('customer_note')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('responded_at')->nullable();
            $t->timestamps();
            $t->unique(['inquiry_id', 'version']);
            $t->index('number');
        });

        Schema::create('mfg_events', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('inquiry_id')->constrained('mfg_inquiries')->cascadeOnDelete();
            $t->string('key', 60);
            $t->string('label', 255);
            $t->string('visibility', 10)->default('customer');
            $t->string('actor_type', 20)->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->json('meta')->nullable();
            $t->timestamps();
            $t->index(['inquiry_id', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['mfg_events', 'mfg_quotations', 'mfg_costing_lines', 'mfg_costings', 'mfg_inquiry_files', 'mfg_inquiries', 'mfg_product_types', 'mfg_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
