<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What a contact chose per channel. Empty means they have not said, so the contact's opt-in status decides.
        Schema::create('contact_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contact_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('email')->nullable();
            $table->boolean('whatsapp')->nullable();
            $table->boolean('app')->nullable();
            $table->string('source', 30);
            $table->foreignId('changed_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_preferences');
    }
};
