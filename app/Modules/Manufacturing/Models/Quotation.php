<?php

namespace App\Modules\Manufacturing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Quotation extends Model
{
    public const DRAFT = 'draft';

    public const SENT = 'sent';

    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    public const REVISION_REQUESTED = 'revision_requested';

    public const SUPERSEDED = 'superseded';

    public const STATUSES = [self::DRAFT, self::SENT, self::ACCEPTED, self::REJECTED, self::REVISION_REQUESTED, self::SUPERSEDED];

    protected $table = 'mfg_quotations';

    protected $guarded = ['id'];

    protected $hidden = ['costing_id'];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'valid_until' => 'date',
            'sent_at' => 'datetime',
            'responded_at' => 'datetime',
        ];
    }

    public function inquiry(): BelongsTo
    {
        return $this->belongsTo(Inquiry::class);
    }

    /**
     * Internal costing the quotation was priced from. Never load it on customer routes.
     */
    public function costing(): BelongsTo
    {
        return $this->belongsTo(Costing::class);
    }

    public function isExpired(): bool
    {
        return $this->valid_until !== null && $this->valid_until->endOfDay()->isPast();
    }

    public function awaitsCustomer(): bool
    {
        return $this->status === self::SENT && ! $this->isExpired();
    }
}
