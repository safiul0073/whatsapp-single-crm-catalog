<?php

namespace App\Modules\Commerce\Storefront\Models;

use Illuminate\Database\Eloquent\Model;

class ReferralSetting extends Model
{
    protected $table = 'commerce_referral_settings';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'cashin_enabled' => 'boolean', 'cashin_methods' => 'array', 'max_redeem_percent' => 'integer', 'max_referrals_per_customer' => 'integer', 'signup_milestone_count' => 'integer', 'signup_milestone_tiers' => 'array', 'refunds_enabled' => 'boolean', 'withdrawal_weekly_day' => 'integer', 'withdrawal_monthly_day' => 'integer'];
    }

    /**
     * Login bonus tiers sorted by friend count. The last tier repeats at every multiple of its count.
     * Falls back to the older single repeating bonus.
     *
     * @return list<array{count: int, reward: string}>
     */
    public function milestoneTiers(): array
    {
        $tiers = $this->signup_milestone_tiers;
        if (! is_array($tiers)) {
            $tiers = [['count' => $this->signup_milestone_count, 'reward' => $this->signup_milestone_reward]];
        }
        $clean = [];
        foreach ($tiers as $tier) {
            $count = (int) ($tier['count'] ?? 0);
            if ($count >= 1 && (float) ($tier['reward'] ?? 0) > 0) {
                $clean[$count] = ['count' => $count, 'reward' => (string) $tier['reward']];
            }
        }
        ksort($clean);

        return array_values($clean);
    }
}
