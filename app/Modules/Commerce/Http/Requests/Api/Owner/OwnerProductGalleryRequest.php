<?php

namespace App\Modules\Commerce\Http\Requests\Api\Owner;

use App\Modules\Commerce\Http\Requests\ProductGalleryRequest;
use App\Modules\Commerce\Models\ProductMedia;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rule;

/** The product gallery from the owner web app: own uploads, plus photos already on the product whoever uploaded them. */
class OwnerProductGalleryRequest extends ProductGalleryRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $current = ProductMedia::query()->where('product_id', $this->route('product')?->id)->pluck('media_id')->all();

        return array_replace(parent::rules(), [
            'media.*.id' => ['required', 'integer', Rule::exists('media', 'id')->where(
                fn (Builder $query): Builder => $query->where(fn (Builder $query): Builder => $query->where('uploaded_by', $this->user()?->id)->orWhereIn('id', $current)),
            )],
        ]);
    }
}
