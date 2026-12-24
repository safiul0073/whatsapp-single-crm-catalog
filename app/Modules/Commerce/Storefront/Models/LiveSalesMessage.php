<?php

namespace App\Modules\Commerce\Storefront\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LiveSalesMessage extends Model
{
    public const AGENT = 'agent';

    public const CUSTOMER = 'customer';

    /** An email sent from the chat: part of the team's history, never shown in the customer's chat. */
    public const EMAIL = 'email';

    protected $table = 'commerce_live_sales_messages';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'delivered_at' => 'datetime',
            'seen_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(LiveSalesProposal::class, 'proposal_id');
    }

    public function chat(): BelongsTo
    {
        return $this->belongsTo(LiveSalesChat::class, 'chat_id');
    }
}
