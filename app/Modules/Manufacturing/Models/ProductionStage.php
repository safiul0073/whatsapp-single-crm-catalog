<?php

namespace App\Modules\Manufacturing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductionStage extends Model
{
    public const DEFAULTS = [
        'fabric' => 'Fabric sourcing',
        'cutting' => 'Cutting',
        'printing' => 'Printing',
        'embroidery' => 'Embroidery',
        'sewing' => 'Sewing',
        'quality_control' => 'Quality control',
        'finishing' => 'Finishing',
        'packing' => 'Packing',
        'shipment' => 'Shipment',
    ];

    public const STATUSES = ['pending', 'in_progress', 'done', 'skipped'];

    protected $table = 'mfg_production_stages';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'planned_start' => 'date',
            'planned_end' => 'date',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'customer_visible' => 'boolean',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ManufacturingOrder::class, 'order_id');
    }

    public function media(): HasMany
    {
        return $this->hasMany(Media::class, 'owner_id')->where('owner_type', 'stage');
    }

    public function isOverdue(): bool
    {
        return $this->planned_end !== null && ! in_array($this->status, ['done', 'skipped'], true) && $this->planned_end->endOfDay()->isPast();
    }
}
