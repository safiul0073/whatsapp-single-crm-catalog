<?php

namespace App\Modules\Manufacturing\Models;

use App\Modules\Media\Models\Media as LibraryMedia;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A public factory gallery photo or video, picked from the workspace's Media Library.
 */
class GalleryItem extends Model
{
    public const CATEGORIES = ['factory', 'production', 'products', 'team', 'quality'];

    protected $table = 'mfg_gallery_items';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(LibraryMedia::class, 'media_id');
    }

    public function productType(): BelongsTo
    {
        return $this->belongsTo(ProductType::class);
    }

    /**
     * @return array{id: int, kind: string, url: string, thumbnail: string, caption: ?string, category: string, product_type: ?array{id: int, name: string}}
     */
    public function toStorefront(): array
    {
        $isVideo = $this->media->type === 'video';

        return [
            'id' => $this->id,
            'kind' => $isVideo ? 'video' : 'image',
            'url' => $this->media->url,
            'thumbnail' => $isVideo ? $this->media->url : $this->media->variantUrl('large'),
            'caption' => $this->caption,
            'category' => $this->category,
            'product_type' => $this->productType ? ['id' => $this->productType->id, 'name' => $this->productType->name] : null,
        ];
    }
}
