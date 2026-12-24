<?php

namespace App\Modules\Commerce\Storefront\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrendUpdate extends Model
{
    protected $table = 'commerce_trend_updates';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['notified' => 'boolean'];
    }

    public function idea(): BelongsTo
    {
        return $this->belongsTo(TrendIdea::class, 'idea_id');
    }
}
