<?php

namespace App\Modules\Commerce\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One payment account (for example a Cash App or Zelle account) that belongs to a receiver.
 * Customers type the account name with their receipt and it is matched through normalized_name.
 */
class ReceiverAccount extends Model
{
    protected $table = 'commerce_receiver_accounts';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saving(function (ReceiverAccount $account): void {
            $account->account_name = Str::squish($account->account_name);
            $account->normalized_name = self::normalize($account->account_name);
        });
    }

    public static function normalize(?string $name): string
    {
        return Str::of((string) $name)->lower()->replaceMatches('/[^\pL\pN]+/u', ' ')->squish()->limit(120, '')->toString();
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(PaymentReceiver::class, 'receiver_id');
    }
}
