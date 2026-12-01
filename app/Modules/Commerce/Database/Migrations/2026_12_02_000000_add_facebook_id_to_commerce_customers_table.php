<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('commerce_customers') && ! Schema::hasColumn('commerce_customers', 'facebook_id')) {
            Schema::table('commerce_customers', function (Blueprint $table): void {
                $table->string('facebook_id', 64)->nullable()->after('registered_at');
                $table->unique(['workspace_id', 'facebook_id']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('commerce_customers') && Schema::hasColumn('commerce_customers', 'facebook_id')) {
            Schema::table('commerce_customers', function (Blueprint $table): void {
                $table->dropUnique(['workspace_id', 'facebook_id']);
                $table->dropColumn('facebook_id');
            });
        }
    }
};
