<?php

namespace App\Modules\Manufacturing\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Internal production costing. Never serialised to customers.
 */
class Costing extends Model
{
    protected $table = 'mfg_costings';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['margin_percent' => 'decimal:2'];
    }

    public function inquiry(): BelongsTo
    {
        return $this->belongsTo(Inquiry::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(CostingLine::class)->orderBy('position');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
