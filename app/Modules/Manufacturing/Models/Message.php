<?php

namespace App\Modules\Manufacturing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Order-wise conversation between the customer and staff. Internal notes are staff-only.
 */
class Message extends Model
{
    protected $table = 'mfg_messages';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['internal' => 'boolean', 'read_at' => 'datetime'];
    }

    public function inquiry(): BelongsTo
    {
        return $this->belongsTo(Inquiry::class);
    }

    public function media(): HasMany
    {
        return $this->hasMany(Media::class, 'owner_id')->where('owner_type', 'message');
    }
}
