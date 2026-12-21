<?php

namespace App\Modules\Manufacturing\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An exact amount staff asked the customer to pay. payment_id is the customer's latest answer.
 */
class PaymentRequest extends Model
{
    public const OPEN = 'open';

    public const SUBMITTED = 'submitted';

    public const PAID = 'paid';

    public const CANCELLED = 'cancelled';

    /** The amount due changed after the request was sent, so it can no longer be paid as asked. */
    public const OUTDATED = 'outdated';

    protected $table = 'mfg_payment_requests';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['method_ids' => 'array', 'due_date' => 'date', 'cancelled_at' => 'datetime'];
    }

    public function inquiry(): BelongsTo
    {
        return $this->belongsTo(Inquiry::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
