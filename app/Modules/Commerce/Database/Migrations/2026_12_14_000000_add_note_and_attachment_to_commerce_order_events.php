<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commerce_order_events', function (Blueprint $table): void {
            $table->text('note')->nullable()->after('label');
            $table->string('attachment')->nullable()->after('note');
        });
    }

    public function down(): void
    {
        Schema::table('commerce_order_events', function (Blueprint $table): void {
            $table->dropColumn(['note', 'attachment']);
        });
    }
};
