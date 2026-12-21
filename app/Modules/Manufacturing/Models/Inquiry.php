<?php

namespace App\Modules\Manufacturing\Models;

use App\Models\User;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Contacts\Models\Contact;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Inquiry extends Model
{
    use SoftDeletes;

    public const SUBMITTED = 'submitted';

    public const UNDER_REVIEW = 'under_review';

    public const COSTING = 'costing';

    public const QUOTED = 'quoted';

    public const REVISION_REQUESTED = 'revision_requested';

    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::SUBMITTED, self::UNDER_REVIEW, self::COSTING, self::QUOTED, self::REVISION_REQUESTED, self::ACCEPTED, self::REJECTED, self::CANCELLED];

    public const OPEN_STATUSES = [self::SUBMITTED, self::UNDER_REVIEW, self::COSTING, self::QUOTED, self::REVISION_REQUESTED];

    protected $table = 'mfg_inquiries';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'colors' => 'array',
            'size_breakdown' => 'array',
            'customization' => 'array',
            'required_by' => 'date',
            'assigned_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function productType(): BelongsTo
    {
        return $this->belongsTo(ProductType::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function files(): HasMany
    {
        return $this->hasMany(InquiryFile::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(InquiryEvent::class);
    }

    public function costings(): HasMany
    {
        return $this->hasMany(Costing::class);
    }

    public function fabricPlan(): HasOne
    {
        return $this->hasOne(FabricPlan::class);
    }

    public function latestCosting(): HasOne
    {
        return $this->hasOne(Costing::class)->latestOfMany('version');
    }

    public function quotations(): HasMany
    {
        return $this->hasMany(Quotation::class);
    }

    public function samples(): HasMany
    {
        return $this->hasMany(Sample::class)->latest('id');
    }

    public function order(): HasOne
    {
        return $this->hasOne(ManufacturingOrder::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function paymentRequests(): HasMany
    {
        return $this->hasMany(PaymentRequest::class)->latest('id');
    }

    /**
     * Limits the query to what a workspace member may see: everything with view_all,
     * otherwise only inquiries assigned to them.
     */
    public function scopeVisibleTo(Builder $query, User $user, int $workspaceId): Builder
    {
        $query->where('workspace_id', $workspaceId);

        return $user->can('manufacturing.inquiries.view_all') ? $query : $query->where('assigned_to', $user->id);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }
}
