<?php

namespace App\Modules\Commerce\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class PaymentReceiver extends Authenticatable
{
    use HasApiTokens;

    protected $table = 'commerce_payment_receivers';

    protected $guarded = ['id'];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'active' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(ReceiverAccount::class, 'receiver_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(ReceiverEntry::class, 'receiver_id');
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(ReceiverSettlement::class, 'receiver_id');
    }
}
