@php($idea = $idea ?? null)
<div>
    <label class="form-label" for="title">{{ __('Title') }}</label>
    <input id="title" type="text" name="title" value="{{ old('title', $idea?->title) }}" required maxlength="120" class="form-input">
    @error('title')<p class="mt-1 text-xs text-error">{{ $message }}</p>@enderror
</div>
<div>
    <label class="form-label" for="description">{{ __('Description') }}</label>
    <textarea id="description" name="description" rows="4" maxlength="2000" class="form-input">{{ old('description', $idea?->description) }}</textarea>
    @error('description')<p class="mt-1 text-xs text-error">{{ $message }}</p>@enderror
</div>
<div class="grid gap-4 sm:grid-cols-2">
    <div>
        <label class="form-label" for="color">{{ __('Color') }}</label>
        <input id="color" type="text" name="color" value="{{ old('color', $idea?->color) }}" maxlength="60" class="form-input">
        @error('color')<p class="mt-1 text-xs text-error">{{ $message }}</p>@enderror
    </div>
    <div>
        <label class="form-label" for="pieces_per_set">{{ __('Pieces in one set') }}</label>
        <input id="pieces_per_set" type="number" name="pieces_per_set" value="{{ old('pieces_per_set', $idea?->pieces_per_set) }}" min="1" max="1000" class="form-input">
        <p class="mt-1 text-xs text-body">{{ __('Used to compare sets wanted with pieces ordered.') }}</p>
        @error('pieces_per_set')<p class="mt-1 text-xs text-error">{{ $message }}</p>@enderror
    </div>
    <div>
        <label class="form-label" for="season">{{ __('Season') }}</label>
        <select id="season" name="season" class="form-input">
            <option value="">{{ __('Any season') }}</option>
            @foreach(\App\Modules\Commerce\Storefront\Models\TrendIdea::seasonLabels() as $key => $label)
                <option value="{{ $key }}" @selected(old('season', $idea?->season) === $key)>{{ $label }}</option>
            @endforeach
        </select>
        @error('season')<p class="mt-1 text-xs text-error">{{ $message }}</p>@enderror
    </div>
    <div>
        <label class="form-label" for="season_year">{{ __('Year') }}</label>
        <input id="season_year" type="number" name="season_year" value="{{ old('season_year', $idea?->season_year) }}" min="2020" max="{{ now()->year + 3 }}" class="form-input">
        @error('season_year')<p class="mt-1 text-xs text-error">{{ $message }}</p>@enderror
    </div>
</div>
@if($idea && $idea->photos)
    <fieldset>
        <legend class="form-label">{{ __('Photos to keep') }}</legend>
        <div class="flex flex-wrap gap-3">
            @foreach($idea->photos as $i => $path)
                <label class="trend-keep">
                    <img src="{{ $idea->photoUrls()[$i] }}" alt="{{ __('Photo :number', ['number' => $i + 1]) }}" loading="lazy">
                    <span><input type="checkbox" name="keep_photos[]" value="{{ $path }}" checked> {{ __('Keep') }}</span>
                </label>
            @endforeach
        </div>
    </fieldset>
@endif
<div>
    <label class="form-label" for="photos">{{ __('Add photos') }}</label>
    <input id="photos" type="file" name="photos[]" multiple accept="image/jpeg,image/png,image/webp" class="form-input">
    <p class="mt-1 text-xs text-body">{{ __('Up to :count photos, 5 MB each.', ['count' => \App\Modules\Commerce\Storefront\Services\TrendLabService::MAX_PHOTOS]) }}</p>
    @foreach([...$errors->get('photos'), ...\Illuminate\Support\Arr::flatten($errors->get('photos.*'))] as $message)
        <p class="mt-1 text-xs text-error">{{ $message }}</p>
    @endforeach
</div>
