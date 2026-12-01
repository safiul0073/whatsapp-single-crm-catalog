<?php

namespace App\Modules\Manufacturing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sample extends Model
{
    public const REQUESTED = 'requested';

    public const FEE_PENDING = 'fee_pending';

    public const IN_PROGRESS = 'in_progress';

    public const DISPATCHED = 'dispatched';

    public const APPROVED = 'approved';

    public const CHANGES_REQUESTED = 'changes_requested';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::REQUESTED, self::FEE_PENDING, self::IN_PROGRESS, self::DISPATCHED, self::APPROVED, self::CHANGES_REQUESTED, self::CANCELLED];

    public const OPEN_STATUSES = [self::REQUESTED, self::FEE_PENDING, self::IN_PROGRESS, self::DISPATCHED];

    protected $table = 'mfg_samples';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['dispatched_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    public function inquiry(): BelongsTo
    {
        return $this->belongsTo(Inquiry::class);
    }

    public function media(): HasMany
    {
        return $this->hasMany(Media::class, 'owner_id')->where('owner_type', 'sample');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function confirmedPaidMinor(): int
    {
        return (int) $this->payments()->where('status', Payment::CONFIRMED)->sum('amount_minor');
    }
}
