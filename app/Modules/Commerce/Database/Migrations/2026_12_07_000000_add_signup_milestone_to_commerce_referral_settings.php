<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('commerce_referral_settings', 'signup_milestone_count')) {
            Schema::table('commerce_referral_settings', function (Blueprint $table): void {
                $table->unsignedInteger('signup_milestone_count')->nullable();
                $table->decimal('signup_milestone_reward', 14, 4)->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('commerce_referral_settings', 'signup_milestone_count')) {
            Schema::table('commerce_referral_settings', function (Blueprint $table): void {
                $table->dropColumn(['signup_milestone_count', 'signup_milestone_reward']);
            });
        }
    }
};
