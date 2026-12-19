<div class="grid gap-3 sm:grid-cols-2">
    <div class="media-picker-wide sm:col-span-2">
        <x-media.picker name="media_id" accept="all" :value="$item?->media_id" :label="__('Photo or MP4 video')" :hint="__('Pick from your Media Library.')" />
    </div>
    <label class="block text-sm sm:col-span-2">
        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Caption') }}</span>
        <input type="text" name="caption" maxlength="200" value="{{ $item?->caption }}" class="form-input form-input-sm" placeholder="{{ __('e.g. Our cutting floor') }}">
    </label>
    <label class="block text-sm">
        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Category') }}</span>
        <select name="category" class="form-input form-input-sm">
            @foreach ($categories as $category)
                <option value="{{ $category }}" @selected(($item?->category ?? 'factory') === $category)>{{ __(ucfirst($category)) }}</option>
            @endforeach
        </select>
    </label>
    <label class="block text-sm">
        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Product type (optional)') }}</span>
        <select name="product_type_id" class="form-input form-input-sm">
            <option value="">{{ __('None') }}</option>
            @foreach ($productTypes as $type)
                <option value="{{ $type->id }}" @selected($item?->product_type_id === $type->id)>{{ $type->name }}</option>
            @endforeach
        </select>
    </label>
    <label class="block text-sm">
        <span class="mb-1 block text-xs font-semibold text-neutral-600">{{ __('Position') }}</span>
        <input type="number" min="0" name="position" value="{{ $item?->position ?? 0 }}" class="form-input form-input-sm">
    </label>
    <label class="flex items-center gap-2 text-sm sm:pt-5">
        <input type="hidden" name="active" value="0">
        <input type="checkbox" name="active" value="1" class="form-checkbox" @checked($item?->active ?? true)>
        <span>{{ __('Show on storefront') }}</span>
    </label>
</div>
