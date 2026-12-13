<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
        if (! Schema::hasColumn('commerce_referral_settings', 'signup_milestone_tiers')) {
            Schema::table('commerce_referral_settings', function (Blueprint $table): void {
                $table->json('signup_milestone_tiers')->nullable();
            });
            DB::table('commerce_referral_settings')->whereNotNull('signup_milestone_count')->where('signup_milestone_count', '>', 0)->where('signup_milestone_reward', '>', 0)->orderBy('id')
                ->each(function (object $row): void {
                    DB::table('commerce_referral_settings')->where('id', $row->id)->update(['signup_milestone_tiers' => json_encode([['count' => (int) $row->signup_milestone_count, 'reward' => (string) $row->signup_milestone_reward]])]);
                });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('commerce_referral_settings', 'signup_milestone_tiers')) {
            Schema::table('commerce_referral_settings', function (Blueprint $table): void {
                $table->dropColumn('signup_milestone_tiers');
            });
        }
        if (Schema::hasColumn('commerce_referral_settings', 'signup_milestone_count')) {
            Schema::table('commerce_referral_settings', function (Blueprint $table): void {
                $table->dropColumn(['signup_milestone_count', 'signup_milestone_reward']);
            });
        }
    }
};
