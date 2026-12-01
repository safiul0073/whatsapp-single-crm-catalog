<?php

namespace App\Modules\Manufacturing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Private files attached to samples, production stages, messages, payments, orders and
 * shipments. Always scoped to an inquiry so access checks stay simple.
 */
class Media extends Model
{
    public const OWNER_TYPES = ['sample', 'stage', 'message', 'payment', 'order', 'shipment'];

    protected $table = 'mfg_media';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['customer_visible' => 'boolean'];
    }

    public function inquiry(): BelongsTo
    {
        return $this->belongsTo(Inquiry::class);
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->mime, 'image/');
    }

    public function isVideo(): bool
    {
        return str_starts_with((string) $this->mime, 'video/');
    }
}
