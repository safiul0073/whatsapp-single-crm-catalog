<?php

namespace App\Modules\Commerce\Storefront\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerBadge extends Model
{
    protected $table = 'commerce_customer_badges';

    /** Icons a badge can use, as Phosphor icon names. The storefront maps the same names in customer-badge.tsx. */
    public const ICONS = [
        'medal', 'star', 'crown', 'sketch-logo', 'trophy', 'heart', 'fire', 'lightning', 'rocket', 'leaf', 'seal-check',
        'sparkle', 'gift', 'shield-check', 'handshake', 'storefront', 'sun', 'flower', 'users-three', 'shopping-bag', 'mountains', 'bird',
    ];

    protected $attributes = ['icon' => 'medal'];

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
