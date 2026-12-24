<?php

namespace App\Modules\Commerce\Storefront\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One "order together" session: the store asks, and only after the shopper agrees does the team
 * see what they are choosing. Either side can stop it.
 */
class LiveSalesAssist extends Model
{
    public const INVITED = 'invited';

    public const ACTIVE = 'active';

    public const DECLINED = 'declined';

    public const ENDED = 'ended';

    /** An invitation nobody answered goes away by itself. */
    public const INVITE_MINUTES = 10;

    /** Sharing stops when the shopper has been away this long. */
    public const IDLE_MINUTES = 30;

    protected $table = 'commerce_live_sales_assists';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'selection' => 'array',
            'snapshot' => 'array',
            'events' => 'array',
            'responded_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(StorefrontVisitor::class, 'visitor_id');
    }

    public function effectiveStatus(): string
    {
        return match (true) {
            $this->status === self::INVITED && $this->created_at->lt(now()->subMinutes(self::INVITE_MINUTES)),
            $this->status === self::ACTIVE && $this->updated_at->lt(now()->subMinutes(self::IDLE_MINUTES)) => self::ENDED,
            default => $this->status,
        };
    }
}
