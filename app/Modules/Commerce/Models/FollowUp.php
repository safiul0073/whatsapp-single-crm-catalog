<?php

namespace App\Modules\Commerce\Models;

use App\Modules\Contacts\Models\Contact;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FollowUp extends Model
{
    public const WORKING = 'working';

    public const SENT = 'sent';

    public const TASK = 'task';

    public const SKIPPED = 'skipped';

    protected $table = 'commerce_follow_ups';

    protected $fillable = ['workspace_id', 'order_id', 'contact_id', 'days', 'status', 'channel', 'reason'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withTrashed();
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function reasonLabel(): ?string
    {
        return match ($this->reason) {
            'ordered_again' => __('Ordered again'),
            'contacted_recently' => __('Already contacted that day'),
            'refused' => __('Asked not to be contacted'),
            'no_consent' => __('Has not agreed to offers'),
            'unreachable' => __('No channel reached them'),
            'step_is_task' => __('Personal contact by the team'),
            default => null,
        };
    }
}
