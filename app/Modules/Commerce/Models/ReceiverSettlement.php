<?php

namespace App\Modules\Commerce\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReceiverSettlement extends Model
{
    public const STATUSES = ['sent', 'received'];

    protected $table = 'commerce_receiver_settlements';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'received_at' => 'datetime',
        ];
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(PaymentReceiver::class, 'receiver_id');
    }
}
