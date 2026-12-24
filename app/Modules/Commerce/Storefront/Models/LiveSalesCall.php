<?php

namespace App\Modules\Commerce\Storefront\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A voice or video call between a sales agent and a storefront visitor, made in the browser.
 */
class LiveSalesCall extends Model
{
    public const OUTBOUND = 'outbound';

    public const INBOUND = 'inbound';

    public const RINGING = 'ringing';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const MISSED = 'missed';

    public const ENDED = 'ended';

    /** Both browsers report in while they talk; a call neither has reported on this long is over. */
    public const SILENT_SECONDS = 90;

    protected $table = 'commerce_live_sales_calls';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'answered_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(StorefrontVisitor::class, 'visitor_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_user_id');
    }

    /** A ringing call nobody answered in time counts as missed, and one both sides left as ended. */
    public function effectiveStatus(): string
    {
        if ($this->status === self::RINGING && $this->created_at->lt(now()->subSeconds((int) config('commerce.live_sales.ring_seconds', 45)))) {
            return self::MISSED;
        }
        if ($this->status === self::ACCEPTED && $this->updated_at->lt(now()->subSeconds(self::SILENT_SECONDS))) {
            return self::ENDED;
        }

        return $this->status;
    }

    public function isLive(): bool
    {
        return in_array($this->effectiveStatus(), [self::RINGING, self::ACCEPTED], true);
    }
}
