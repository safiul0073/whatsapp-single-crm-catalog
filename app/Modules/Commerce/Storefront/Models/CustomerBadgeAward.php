<?php

namespace App\Modules\Commerce\Storefront\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerBadgeAward extends Model
{
    protected $table = 'commerce_customer_badge_awards';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['current' => 'boolean', 'awarded_at' => 'datetime'];
    }

    public function badge(): BelongsTo
    {
        return $this->belongsTo(CustomerBadge::class, 'badge_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
