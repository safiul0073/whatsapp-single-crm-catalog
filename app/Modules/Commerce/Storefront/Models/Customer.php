<?php

namespace App\Modules\Commerce\Storefront\Models;

use App\Modules\Commerce\Models\Order;
use App\Modules\Contacts\Models\Contact;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class Customer extends Authenticatable
{
    use HasApiTokens;

    protected $table = 'commerce_customers';

    protected $guarded = ['id'];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'verified_at' => 'datetime',
            'registered_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** True only while the verified number is still the one on the contact. */
    public function hasVerifiedPhone(): bool
    {
        return $this->verified_at !== null && $this->verified_phone !== null && $this->verified_phone === $this->contact?->phone;
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'contact_id', 'contact_id');
    }

    public function badgeAwards(): HasMany
    {
        return $this->hasMany(CustomerBadgeAward::class, 'customer_id');
    }

    public function currentBadgeAward(): HasOne
    {
        return $this->hasOne(CustomerBadgeAward::class, 'customer_id')->where('current', true);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class, 'customer_id');
    }

    public function bodyProfile(): HasOne
    {
        return $this->hasOne(CustomerBodyProfile::class, 'customer_id');
    }

    public function channelLabel(): string
    {
        return match ($this->source) {
            'mobile_app' => __('Mobile App'),
            'admin' => __('Added by staff'),
            default => __('Storefront'),
        };
    }

    public function channelIcon(): string
    {
        return match ($this->source) {
            'mobile_app' => 'ph-device-mobile',
            'admin' => 'ph-user-plus',
            default => 'ph-globe',
        };
    }
}
