<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fabric consumption of one inquiry: how the garment is measured, what is planned and what
 * the cutting floor really received and used. Internal only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mfg_fabric_plans', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('inquiry_id')->unique()->constrained('mfg_inquiries')->cascadeOnDelete();
            $t->string('garment', 30);
            $t->string('method', 20)->default('measure');
            $t->string('fabric', 120)->nullable();
            $t->unsignedSmallInteger('gsm')->nullable();
            $t->string('unit', 2)->default('kg');
            $t->decimal('length_cm', 6, 1);
            $t->decimal('width_cm', 6, 1);
            $t->decimal('sleeve_cm', 6, 1)->default(0);
            $t->decimal('extra_percent', 5, 1)->default(0);
            $t->decimal('wastage_percent', 5, 1)->default(0);
            $t->decimal('fabric_width_cm', 6, 1)->default(150);
            $t->unsignedBigInteger('price_minor')->nullable();
            $t->string('currency', 3);
            $t->json('details')->nullable();
            $t->json('overrides')->nullable();
            $t->json('actuals')->nullable();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['workspace_id', 'garment']);
            $t->index(['workspace_id', 'fabric']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mfg_fabric_plans');
    }
};
