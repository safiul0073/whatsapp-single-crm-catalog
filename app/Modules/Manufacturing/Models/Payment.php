<?php

namespace App\Modules\Manufacturing\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends Model
{
    public const SUBMITTED = 'submitted';

    public const CONFIRMED = 'confirmed';

    public const REJECTED = 'rejected';

    public const PURPOSES = ['advance', 'balance', 'sample'];

    /** Only on request: money outside the order total, such as extra shipping. */
    public const EXTRA = 'extra';

    protected $table = 'mfg_payments';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime'];
    }

    public static function purposeLabel(string $purpose): string
    {
        return match ($purpose) {
            'advance' => __('Advance payment'),
            'balance' => __('Balance payment'),
            'sample' => __('Sample fee'),
            self::EXTRA => __('Extra charge'),
            default => ucfirst($purpose),
        };
    }

    public function inquiry(): BelongsTo
    {
        return $this->belongsTo(Inquiry::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ManufacturingOrder::class, 'order_id');
    }

    public function sample(): BelongsTo
    {
        return $this->belongsTo(Sample::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function media(): HasMany
    {
        return $this->hasMany(Media::class, 'owner_id')->where('owner_type', 'payment');
    }
}
