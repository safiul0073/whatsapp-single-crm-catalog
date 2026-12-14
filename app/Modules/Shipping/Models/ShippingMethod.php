<?php

namespace App\Modules\Shipping\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShippingMethod extends Model
{
    protected $table = 'shipping_methods';

    protected $fillable = [
        'workspace_id',
        'name',
        'code',
        'carrier',
        'type',
        'description',
        'estimated_delivery_min_days',
        'estimated_delivery_max_days',
        'is_active',
        'round_up_to_kg',
        'live_carrier_account_id',
        'live_service_code',
        'live_markup_percent',
        'live_markup_fixed',
        'live_synced_at',
        'live_sync_error',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'estimated_delivery_min_days' => 'integer',
            'estimated_delivery_max_days' => 'integer',
            'round_up_to_kg' => 'decimal:3',
            'live_markup_percent' => 'decimal:2',
            'live_markup_fixed' => 'decimal:4',
            'live_synced_at' => 'datetime',
        ];
    }

    public function rates(): HasMany
    {
        return $this->hasMany(ShippingRate::class, 'shipping_method_id');
    }

    public function liveCarrierAccount(): BelongsTo
    {
        return $this->belongsTo(CarrierAccount::class, 'live_carrier_account_id');
    }

    public function isLive(): bool
    {
        return $this->live_carrier_account_id !== null && filled($this->live_service_code);
    }
}
