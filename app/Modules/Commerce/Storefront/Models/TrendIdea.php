<?php

namespace App\Modules\Commerce\Storefront\Models;

use App\Modules\Commerce\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A style, color or season wish from a customer, or a design the store puts up for voting.
 */
class TrendIdea extends Model
{
    public const PENDING = 'pending';

    public const PUBLISHED = 'published';

    public const HIDDEN = 'hidden';

    /** What a customer can suggest. */
    public const KINDS = ['style', 'color', 'season'];

    /** The store's own upcoming design. */
    public const DESIGN = 'design';

    public const SEASONS = ['spring', 'summer', 'autumn', 'winter'];

    public const STAGES = ['collecting', 'review', 'sample', 'preorder', 'production', 'ready'];

    /** Stages in which customers can still vote and say how much they would buy. */
    public const OPEN_STAGES = ['collecting', 'review', 'sample', 'preorder'];

    protected $table = 'commerce_trend_ideas';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['photos' => 'array', 'season_year' => 'integer', 'pieces_per_set' => 'integer', 'published_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::deleted(static function (TrendIdea $idea): void {
            Storage::disk('public')->delete($idea->photos ?? []);
        });
    }

    /**
     * @return array<string, string>
     */
    public static function stageLabels(): array
    {
        return [
            'collecting' => __('Collecting Interest'),
            'review' => __('Under Review'),
            'sample' => __('Sample Development'),
            'preorder' => __('Pre-Order Open'),
            'production' => __('In Production'),
            'ready' => __('Ready to Order'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function kindLabels(): array
    {
        return ['style' => __('New style'), 'color' => __('New color'), 'season' => __('Upcoming season'), self::DESIGN => __('Our design')];
    }

    /**
     * @return array<string, string>
     */
    public static function seasonLabels(): array
    {
        return ['spring' => __('Spring'), 'summer' => __('Summer'), 'autumn' => __('Autumn'), 'winter' => __('Winter')];
    }

    public function isOpen(): bool
    {
        return $this->status === self::PUBLISHED && in_array($this->stage, self::OPEN_STAGES, true);
    }

    /**
     * @return list<string>
     */
    public function photoUrls(): array
    {
        return array_map(fn (string $path): string => Storage::disk('public')->url($path), array_values($this->photos ?? []));
    }

    /** First name only: the rest of a customer's name must not reach the public pages. */
    public function suggestedBy(): ?string
    {
        return Str::of((string) $this->customer?->contact?->name)->trim()->before(' ')->limit(30, '')->value() ?: null;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function interests(): HasMany
    {
        return $this->hasMany(TrendInterest::class, 'idea_id');
    }

    public function updates(): HasMany
    {
        return $this->hasMany(TrendUpdate::class, 'idea_id');
    }
}
