@php
    $labels = \App\Modules\Commerce\Storefront\Services\SmartFitService::labels();
    $groups = \Illuminate\Support\Arr::only($labels['group'], \App\Modules\Commerce\Storefront\Http\Requests\SmartFitAdminRequest::RULE_GROUPS);
    $result = session('smart_fit_test');
@endphp
<div class="grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_22rem]">
    <div class="space-y-5">
        <form method="POST" action="{{ route('user.commerce.smart-fit.rules') }}" class="space-y-5">
            @csrf
            @method('PUT')
            <fieldset class="space-y-5" @disabled(! $canManage)>
                @foreach($groups as $group => $groupLabel)
                    <section class="card p-4">
                        <h2 class="text-base font-semibold text-title">{{ $groupLabel }}</h2>
                        <p class="mt-1 text-sm text-body">{{ __('Room the clothing has on top of the body, in cm all the way round.') }}@if($group === 'men') {{ __('Products for men and women use these too.') }}@endif</p>
                        <div class="mt-3 overflow-x-auto">
                            <table class="fit-table">
                                <thead>
                                    <tr>
                                        <th scope="col"></th>
                                        @foreach($labels['fit'] as $fitLabel)
                                            <th scope="col">{{ $fitLabel }}</th>
                                        @endforeach
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach(['chest', 'hip'] as $measurement)
                                        <tr>
                                            <th scope="row">{{ $labels['measurement'][$measurement] }}</th>
                                            @foreach($labels['fit'] as $fit => $fitLabel)
                                                <td><input type="number" step="0.5" class="form-input fit-number" name="rules[{{ $group }}][{{ $measurement }}][{{ $fit }}]" value="{{ old("rules.$group.$measurement.$fit", $settings['rules'][$group][$measurement][$fit]) }}" aria-label="{{ $groupLabel }}, {{ $labels['measurement'][$measurement] }}, {{ $fitLabel }}" required></td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @error("rules.$group.chest")<p class="form-error">{{ $message }}</p>@enderror
                        @error("rules.$group.hip")<p class="form-error">{{ $message }}</p>@enderror
                        <div class="mt-4 grid gap-4 sm:grid-cols-3">
                            <x-forms.input type="number" step="0.5" :id="'waist-'.$group" name="rules[{{ $group }}][waist]" :label="__('Trouser waist without elastic')" :value="old('rules.'.$group.'.waist', $settings['rules'][$group]['waist'])" />
                            <x-forms.input type="number" step="0.5" :id="'slim-'.$group" name="rules[{{ $group }}][preference][slim]" :label="__('Customer wants a slim fit')" :value="old('rules.'.$group.'.preference.slim', $settings['rules'][$group]['preference']['slim'])" />
                            <x-forms.input type="number" step="0.5" :id="'loose-'.$group" name="rules[{{ $group }}][preference][loose]" :label="__('Customer wants a loose fit')" :value="old('rules.'.$group.'.preference.loose', $settings['rules'][$group]['preference']['loose'])" />
                        </div>
                    </section>
                @endforeach

                <section class="card p-4">
                    <h2 class="text-base font-semibold text-title">{{ __('Fabric and waistband') }}</h2>
                    <p class="mt-1 text-sm text-body">{{ __('How much further the fabric can go, in percent.') }}</p>
                    <div class="mt-3 grid grid-cols-2 gap-4 sm:grid-cols-4">
                        @foreach($labels['stretch'] as $level => $label)
                            <x-forms.input type="number" step="1" :id="'stretch-'.$level" name="stretch[{{ $level }}]" :label="$label" :value="old('stretch.'.$level, $settings['stretch'][$level])" />
                        @endforeach
                    </div>
                    @error('stretch')<p class="form-error">{{ $message }}</p>@enderror
                    <div class="mt-4 grid gap-4 sm:grid-cols-2">
                        <x-forms.input type="number" step="1" id="elastic-relaxed" name="elastic_waist[relaxed_percent]" :label="__('Elastic waistband at rest, % of the body')" :value="old('elastic_waist.relaxed_percent', $settings['elastic_waist']['relaxed_percent'])" />
                        <x-forms.input type="number" step="1" id="elastic-stretch" name="elastic_waist[stretch_percent]" :label="__('Elastic waistband can open by, %')" :value="old('elastic_waist.stretch_percent', $settings['elastic_waist']['stretch_percent'])" />
                    </div>
                </section>

                <section class="card p-4">
                    <h2 class="text-base font-semibold text-title">{{ __('Buyer feedback') }}</h2>
                    <p class="mt-1 text-sm text-body">{{ __('When to suggest a change for a product. You always decide.') }}</p>
                    <div class="mt-3 grid gap-4 sm:grid-cols-2">
                        <x-forms.input type="number" id="feedback-replies" name="feedback[min_replies]" :label="__('Answers needed')" :value="old('feedback.min_replies', $settings['feedback']['min_replies'])" />
                        <x-forms.input type="number" id="feedback-percent" name="feedback[agree_percent]" :label="__('Share that must agree, %')" :value="old('feedback.agree_percent', $settings['feedback']['agree_percent'])" />
                    </div>
                </section>
                @if($canManage)
                    <button type="submit" class="btn btn-primary">{{ __('Save rules') }}</button>
                @endif
            </fieldset>
        </form>
        @if($canManage)
            <form method="POST" action="{{ route('user.commerce.smart-fit.rules.reset') }}" onsubmit="return confirm(@js(__('Go back to the original rules? Your changes on this page are lost.')))">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-soft-primary">{{ __('Back to the original rules') }}</button>
            </form>
        @endif
    </div>

    <section class="card p-4 xl:sticky xl:top-20" id="smart-fit-test">
        <h2 class="text-base font-semibold text-title">{{ __('Try it') }}</h2>
        <p class="mt-1 text-sm text-body">{{ __('Uses the saved rules. Nothing you type is kept.') }}</p>
        @if($products->isEmpty())
            <p class="mt-3 text-sm text-title">{{ __('No product is ready yet. Fix a size chart first.') }}</p>
        @else
            <form method="POST" action="{{ route('user.commerce.smart-fit.test') }}" class="mt-3 space-y-3">
                @csrf
                <div>
                    <label for="test-product" class="form-label">{{ __('Product') }}</label>
                    <select id="test-product" name="product_id" class="form-input w-full">
                        @foreach($products as $product)
                            <option value="{{ $product->id }}" @selected((int) old('product_id') === $product->id)>{{ $product->name }}</option>
                        @endforeach
                    </select>
                    @error('product_id')<p class="form-error">{{ $message }}</p>@enderror
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <x-forms.input type="number" step="0.1" id="test-height" name="height" :label="__('Height, cm')" />
                    <x-forms.input type="number" step="0.1" id="test-weight" name="weight" :label="__('Weight, kg')" />
                </div>
                <p class="text-xs text-body">{{ __('5 ft 10 in is 177.8 cm. 176 lb is 79.8 kg.') }}</p>
                @foreach(['group' => __('Man or woman'), 'body_type' => __('Body type'), 'preference' => __('Preferred fit')] as $field => $label)
                    @php $choices = $field === 'group' ? \Illuminate\Support\Arr::only($labels['group'], ['men', 'women']) : $labels[$field]; @endphp
                    <div>
                        <label for="test-{{ $field }}" class="form-label">{{ $label }}</label>
                        <select id="test-{{ $field }}" name="{{ $field }}" class="form-input w-full">
                            @foreach($choices as $key => $choice)
                                <option value="{{ $key }}" @selected(old($field, $field === 'group' ? 'men' : 'regular') === $key)>{{ $choice }}</option>
                            @endforeach
                        </select>
                    </div>
                @endforeach
                <div class="grid grid-cols-2 gap-3">
                    @foreach($labels['measurement'] as $field => $label)
                        <x-forms.input type="number" step="0.1" :id="'test-'.$field" :name="$field" :label="__(':part, cm (optional)', ['part' => $label])" />
                    @endforeach
                </div>
                <button type="submit" class="btn btn-primary w-full">{{ __('Find the size') }}</button>
            </form>
        @endif

        @if($result)
            <div class="mt-4 border-t border-border-soft pt-4" role="status">
                @if($result['status'] === 'needs_more')
                    <p class="text-sm text-title">{{ __('More is needed: :fields.', ['fields' => collect($result['fields'])->map(fn ($field) => $labels['measurement'][$field] ?? ['height' => __('Height'), 'weight' => __('Weight'), 'group' => __('Man or woman')][$field])->implode(', ')]) }}</p>
                @elseif($result['status'] === 'no_size')
                    <p class="text-sm text-title">{{ $result['reason'] === 'too_small' ? __('Every size is likely too small.') : __('Every size is likely too big.') }}</p>
                @else
                    <p class="text-sm text-body">{{ $result['status'] === 'between' ? __('Between two sizes') : __('Suggested size') }}</p>
                    <p class="text-2xl font-bold text-title">{{ implode(' / ', array_column($result['sizes'], 'size')) }}</p>
                    @foreach($result['sizes'] as $size)
                        <dl class="mt-3 text-sm">
                            @if(count($result['sizes']) > 1)<dt class="font-semibold text-title">{{ $size['size'] }}</dt>@endif
                            @foreach($size['fit'] as $part)
                                <div class="flex justify-between gap-3 text-body"><dt>{{ $labels['measurement'][$part['measurement']] }}, {{ $part['measured'] ? __('measured') : __('estimated') }} {{ $part['body_cm'] }} cm</dt><dd class="font-medium text-title">{{ $labels['feel'][$part['feel']] }}</dd></div>
                            @endforeach
                        </dl>
                    @endforeach
                @endif
            </div>
        @endif
    </section>
</div>
