<?php

namespace App\Modules\Commerce\Storefront\Models;

use App\Modules\Commerce\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LiveSalesVisitorState extends Model
{
    protected $table = 'commerce_live_sales_visitor_states';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['session_started_at' => 'datetime', 'checkout_started_at' => 'datetime', 'stuck_alerted_at' => 'datetime', 'abandoned_alerted_at' => 'datetime', 'payment_alerted_at' => 'datetime'];
    }

    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(StorefrontVisitor::class);
    }
}
