<?php

namespace App\Modules\Commerce\Storefront\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LiveSalesChat extends Model
{
    protected $table = 'commerce_live_sales_chats';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'agent_typing_at' => 'datetime',
            'customer_typing_at' => 'datetime',
            'last_message_at' => 'datetime',
        ];
    }

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(StorefrontVisitor::class, 'visitor_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(LiveSalesMessage::class, 'chat_id');
    }
}
