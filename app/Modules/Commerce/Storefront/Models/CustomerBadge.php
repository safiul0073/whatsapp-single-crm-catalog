<?php

namespace App\Modules\Commerce\Storefront\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerBadge extends Model
{
    protected $table = 'commerce_customer_badges';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'rank' => 'integer',
            'min_orders' => 'integer',
            'min_referrals' => 'integer',
            'free_shipping' => 'boolean',
            'active' => 'boolean',
        ];
    }

    public function awards(): HasMany
    {
        return $this->hasMany(CustomerBadgeAward::class, 'badge_id');
    }

    public function isStarting(): bool
    {
        return $this->min_orders === null && $this->min_spend === null && $this->min_referrals === null;
    }
}
