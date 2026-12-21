<?php

namespace App\Modules\Manufacturing\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fabric consumption plan of one inquiry. Never serialised to customers.
 */
class FabricPlan extends Model
{
    public const UNITS = ['kg', 'm'];

    /** Garment measurements, pattern pieces, cutting marker or a weighed sample. */
    public const METHODS = ['measure', 'panels', 'marker', 'sample'];

    protected $table = 'mfg_fabric_plans';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'gsm' => 'integer',
            'length_cm' => 'float',
            'width_cm' => 'float',
            'sleeve_cm' => 'float',
            'extra_percent' => 'float',
            'wastage_percent' => 'float',
            'fabric_width_cm' => 'float',
            'price_minor' => 'integer',
            'details' => 'array',
            'overrides' => 'array',
            'actuals' => 'array',
        ];
    }

    public function inquiry(): BelongsTo
    {
        return $this->belongsTo(Inquiry::class);
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
