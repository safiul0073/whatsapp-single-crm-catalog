<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Custom manufacturing factory showcase: a public factory profile on the settings row and
 * a gallery of Media Library images and videos shown on the storefront.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('mfg_settings', 'profile')) {
            Schema::table('mfg_settings', function (Blueprint $t): void {
                $t->json('profile')->nullable()->after('options');
            });
        }

        if (! Schema::hasTable('mfg_gallery_items')) {
            Schema::create('mfg_gallery_items', function (Blueprint $t): void {
                $t->id();
                $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
                $t->foreignId('media_id')->constrained('media')->cascadeOnDelete();
                $t->foreignId('product_type_id')->nullable()->constrained('mfg_product_types')->nullOnDelete();
                $t->string('category', 40)->default('factory');
                $t->string('caption', 200)->nullable();
                $t->boolean('active')->default(true);
                $t->unsignedInteger('position')->default(0);
                $t->timestamps();
                $t->index(['workspace_id', 'active', 'position']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mfg_gallery_items');
        if (Schema::hasColumn('mfg_settings', 'profile')) {
            Schema::table('mfg_settings', function (Blueprint $t): void {
                $t->dropColumn('profile');
            });
        }
    }
};
