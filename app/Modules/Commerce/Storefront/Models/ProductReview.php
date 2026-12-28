<?php

namespace App\Modules\Commerce\Storefront\Models;

use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Storefront\Services\ProductRatingService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class ProductReview extends Model
{
    /** How the buyer says the product fitted. */
    public const FIT_FEEDBACK = ['too_small', 'true_to_size', 'too_large'];

    protected $table = 'commerce_product_reviews';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['rating' => 'integer', 'media' => 'array', 'fit_feedback_at' => 'datetime'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Public URLs of the attached photos and videos.
     *
     * @return list<array{type: string, url: string}>
     */
    public function mediaUrls(): array
    {
        return collect($this->media ?? [])
            ->filter(fn ($item): bool => is_array($item) && filled($item['path'] ?? null))
            ->map(fn (array $item): array => ['type' => ($item['type'] ?? 'image') === 'video' ? 'video' : 'image', 'url' => Storage::disk('public')->url($item['path'])])
            ->values()
            ->all();
    }

    protected static function booted(): void
    {
        static::deleted(static function (ProductReview $review): void {
            $paths = collect($review->media ?? [])->pluck('path')->filter()->all();
            if ($paths !== []) {
                Storage::disk('public')->delete($paths);
            }
        });

        $refresh = static function (ProductReview $review): void {
            app(ProductRatingService::class)->refresh((int) $review->workspace_id, (int) $review->product_id);
        };

        static::saved($refresh);
        static::deleted($refresh);
    }
}
