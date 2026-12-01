<div class="grid gap-3 sm:grid-cols-2">
    <label class="text-sm">
        <span class="block text-xs font-semibold text-neutral-600">{{ __('Name') }}</span>
        <input type="text" name="name" maxlength="120" value="{{ $type?->name }}" class="form-input w-full" placeholder="{{ __('e.g. Oversized T-shirt') }}" required>
    </label>
    <label class="text-sm">
        <span class="block text-xs font-semibold text-neutral-600">{{ __('Minimum order (pcs)') }}</span>
        <input type="number" min="1" name="min_qty" value="{{ $type?->min_qty ?? 100 }}" class="form-input w-full" required>
    </label>
    <label class="text-sm sm:col-span-2">
        <span class="block text-xs font-semibold text-neutral-600">{{ __('Description') }}</span>
        <input type="text" name="description" maxlength="500" value="{{ $type?->description }}" class="form-input w-full">
    </label>
    <label class="text-sm sm:col-span-2">
        <span class="block text-xs font-semibold text-neutral-600">{{ __('Image URL') }}</span>
        <input type="text" name="image" maxlength="500" value="{{ $type?->image }}" class="form-input w-full" placeholder="https://…">
    </label>
    <label class="text-sm">
        <span class="block text-xs font-semibold text-neutral-600">{{ __('Fabrics (comma separated, blank = all)') }}</span>
        <input type="text" name="fabrics" value="{{ implode(', ', (array) $type?->fabrics) }}" class="form-input w-full">
    </label>
    <label class="text-sm">
        <span class="block text-xs font-semibold text-neutral-600">{{ __('GSM (comma separated, blank = all)') }}</span>
        <input type="text" name="gsm_options" value="{{ implode(', ', (array) $type?->gsm_options) }}" class="form-input w-full">
    </label>
    <label class="text-sm">
        <span class="block text-xs font-semibold text-neutral-600">{{ __('Position') }}</span>
        <input type="number" min="0" name="position" value="{{ $type?->position ?? 0 }}" class="form-input w-full">
    </label>
    <label class="flex items-center gap-2 text-sm sm:pt-5">
        <input type="hidden" name="active" value="0">
        <input type="checkbox" name="active" value="1" class="form-checkbox" @checked($type?->active ?? true)>
        <span>{{ __('Show to customers') }}</span>
    </label>
</div>
