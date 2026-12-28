{{-- Smart Fit: what "Find My Size" needs to know besides the chart. Left out of the form while there is no chart. --}}
@php
    $fitLabels = \App\Modules\Commerce\Storefront\Services\SmartFitService::labels();
    $fitShifts = range(-\App\Modules\Commerce\Storefront\Services\SmartFitService::MAX_SHIFT, \App\Modules\Commerce\Storefront\Services\SmartFitService::MAX_SHIFT, 0.5);
@endphp
<fieldset class="mt-6 border-t border-neutral-200 pt-6" x-show="sizeChart.columns.length > 0" :disabled="sizeChart.columns.length === 0">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h3 class="text-base font-bold text-neutral-900">{{ __('Find My Size') }}</h3>
            <p class="mt-0.5 text-xs text-neutral-500">{{ __('Customers enter their height and weight and get a size from this chart.') }}</p>
        </div>
        <x-forms.switch name="smart_fit[enabled]" :checked="$smartFit['enabled']" unchecked-value="0" :label="__('Show on this product')" />
    </div>

    @if(! $smartFit['store_enabled'])
        <p class="mt-4 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900">{{ __('Find My Size is switched off for your whole store.') }} <a href="{{ route('user.commerce.smart-fit.index') }}" class="font-semibold underline">{{ __('Open Smart Fit') }}</a></p>
    @endif
    @if($smartFit['has_chart'] && $smartFit['enabled'])
        @if($smartFit['issues'] !== [])
            <div class="mt-4 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900">
                <p class="font-semibold">{{ __('The button is hidden from customers until you fix this:') }}</p>
                <ul class="mt-1 list-disc space-y-0.5 pl-4">
                    @foreach(array_slice($smartFit['issues'], 0, 6) as $issue)
                        <li>{{ $issue }}</li>
                    @endforeach
                    @if(count($smartFit['issues']) > 6)
                        <li>{{ __('and :count more', ['count' => count($smartFit['issues']) - 6]) }}</li>
                    @endif
                </ul>
            </div>
        @else
            <p class="mt-4 rounded-md bg-green-50 px-3 py-2 text-xs font-medium text-green-800">{{ __('This chart is ready.') }}</p>
        @endif
    @endif
    <p class="mt-3 text-xs text-warning" x-show="sizeChartHas('smaller')">{{ __('A marked number is smaller than the size before it.') }}</p>
    <p class="mt-3 text-xs text-warning" x-show="sizeChartHas('number')">{{ __('A marked cell has no number in it.') }}</p>

    <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        <div>
            <label for="smart-fit-measured" class="text-xs font-semibold text-neutral-700">{{ __('How was this chart measured?') }}</label>
            <select id="smart-fit-measured" name="size_chart[measured]" class="form-input mt-1 w-full" x-model="sizeChart.measured">
                <option value="">{{ __('Choose') }}</option>
                @foreach($fitLabels['measured'] as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
            <p class="mt-1 text-xs text-neutral-500">{{ __('A flat chest of 22 inches is 44 inches all the way round.') }}</p>
        </div>
        <div>
            <label for="smart-fit-group" class="text-xs font-semibold text-neutral-700">{{ __('Who is it for?') }}</label>
            <select id="smart-fit-group" name="smart_fit[group]" class="form-input mt-1 w-full">
                @foreach($fitLabels['group'] as $key => $label)
                    <option value="{{ $key }}" @selected(old('smart_fit.group', $smartFit['group']) === $key)>{{ $label }}</option>
                @endforeach
            </select>
            @if($smartFit['guessed'])
                <p class="mt-1 text-xs text-neutral-500">{{ __('Filled in from the category. Check it before saving.') }}</p>
            @endif
        </div>
        <div>
            <label for="smart-fit-fit" class="text-xs font-semibold text-neutral-700">{{ __('How should it fit?') }}</label>
            <select id="smart-fit-fit" name="smart_fit[fit]" class="form-input mt-1 w-full">
                @foreach($fitLabels['fit'] as $key => $label)
                    <option value="{{ $key }}" @selected(old('smart_fit.fit', $smartFit['fit']) === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="smart-fit-stretch" class="text-xs font-semibold text-neutral-700">{{ __('Fabric stretch') }}</label>
            <select id="smart-fit-stretch" name="smart_fit[stretch]" class="form-input mt-1 w-full">
                @foreach($fitLabels['stretch'] as $key => $label)
                    <option value="{{ $key }}" @selected(old('smart_fit.stretch', $smartFit['stretch']) === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="smart-fit-shift" class="text-xs font-semibold text-neutral-700">{{ __('Adjust the suggested size') }}</label>
            <select id="smart-fit-shift" name="smart_fit[shift]" class="form-input mt-1 w-full">
                @foreach($fitShifts as $shift)
                    <option value="{{ $shift }}" @selected((float) old('smart_fit.shift', $smartFit['shift']) === (float) $shift)>{{ \App\Modules\Commerce\Storefront\Services\SmartFitService::shiftLabel($shift) }}</option>
                @endforeach
            </select>
            <p class="mt-1 text-xs text-neutral-500">{{ __('Choose bigger if this product runs small.') }}</p>
        </div>
        <div class="flex items-center">
            <x-forms.switch name="smart_fit[elastic_waist]" :checked="$smartFit['elastic_waist']" unchecked-value="0" :label="__('Elastic waistband')" />
        </div>
    </div>
</fieldset>
