<?php

namespace App\Modules\Commerce\Storefront\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrendInterest extends Model
{
    protected $table = 'commerce_trend_interests';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['voted' => 'boolean', 'sets' => 'integer', 'target_price' => 'decimal:4'];
    }

    public function idea(): BelongsTo
    {
        return $this->belongsTo(TrendIdea::class, 'idea_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }
}
