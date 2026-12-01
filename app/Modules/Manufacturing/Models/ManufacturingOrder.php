<?php

namespace App\Modules\Manufacturing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The bulk order created when a customer accepts a quotation. Not a commerce order.
 */
class ManufacturingOrder extends Model
{
    public const AWAITING_ADVANCE = 'awaiting_advance';

    public const IN_PRODUCTION = 'in_production';

    public const READY_TO_SHIP = 'ready_to_ship';

    public const SHIPPED = 'shipped';

    public const DELIVERED = 'delivered';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::AWAITING_ADVANCE, self::IN_PRODUCTION, self::READY_TO_SHIP, self::SHIPPED, self::DELIVERED, self::CANCELLED];

    protected $table = 'mfg_orders';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'expected_ship_date' => 'date',
            'production_started_at' => 'datetime',
        ];
    }

    public function inquiry(): BelongsTo
    {
        return $this->belongsTo(Inquiry::class);
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function stages(): HasMany
    {
        return $this->hasMany(ProductionStage::class, 'order_id')->orderBy('position');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'order_id');
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class, 'order_id')->latest('shipped_at');
    }

    public function balanceMinor(): int
    {
        return max(0, (int) $this->total_minor - (int) $this->paid_minor);
    }

    public function advanceDueMinor(): int
    {
        return max(0, (int) $this->advance_minor - (int) $this->paid_minor);
    }

    public function advancePaid(): bool
    {
        return (int) $this->paid_minor >= (int) $this->advance_minor;
    }

    public function fullyPaid(): bool
    {
        return (int) $this->paid_minor >= (int) $this->total_minor;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::AWAITING_ADVANCE => __('Awaiting advance payment'),
            self::IN_PRODUCTION => __('In production'),
            self::READY_TO_SHIP => __('Ready to ship'),
            self::SHIPPED => __('Shipped'),
            self::DELIVERED => __('Delivered'),
            self::CANCELLED => __('Cancelled'),
            default => ucfirst(str_replace('_', ' ', (string) $this->status)),
        };
    }
}
