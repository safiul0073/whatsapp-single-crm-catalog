<?php

namespace App\Modules\Commerce\Storefront\Models;

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A cart offer or order summary a sales agent sends in live chat. The customer accepts it
 * (in chat or through its payment link), which loads it into their cart for checkout.
 */
class LiveSalesProposal extends Model
{
    public const KIND_CART = 'cart';

    public const KIND_ORDER = 'order';

    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    public const PERCENTAGE = 'percentage';

    public const FIXED = 'fixed';

    public const DECLINED = 'declined';

    public const ORDERED = 'ordered';

    protected $table = 'commerce_live_sales_proposals';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'shipping_address' => 'array',
            'subtotal' => 'decimal:4',
            'discount' => 'decimal:4',
            'total' => 'decimal:4',
            'discount_value' => 'decimal:4',
            'responded_at' => 'datetime',
            'expires_at' => 'datetime',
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

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function isOpen(): bool
    {
        return $this->status === self::PENDING && $this->expires_at->isFuture();
    }
}
