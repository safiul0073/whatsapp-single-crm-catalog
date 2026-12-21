<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mfg_payment_requests', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('inquiry_id')->constrained('mfg_inquiries')->cascadeOnDelete();
            $t->foreignId('sample_id')->nullable()->constrained('mfg_samples')->cascadeOnDelete();
            $t->foreignId('payment_id')->nullable()->constrained('mfg_payments')->nullOnDelete();
            $t->string('purpose', 20);
            $t->unsignedBigInteger('amount_minor');
            $t->string('currency', 3);
            $t->string('note', 300)->nullable();
            $t->date('due_date')->nullable();
            $t->json('method_ids')->nullable();
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('cancelled_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mfg_payment_requests');
    }
};
