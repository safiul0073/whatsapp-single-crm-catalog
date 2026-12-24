<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per visitor, product, step and day, so repeats never inflate the report.
        Schema::create('commerce_storefront_product_events', function (Blueprint $table): void {
            $table->foreignId('workspace_id');
            $table->foreignId('visitor_id');
            $table->foreignId('product_id');
            $table->string('event', 10);
            $table->date('happened_on');
            $table->primary(['visitor_id', 'product_id', 'event', 'happened_on'], 'product_events_primary');
            $table->index(['workspace_id', 'happened_on', 'event'], 'product_events_report_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commerce_storefront_product_events');
    }
};
