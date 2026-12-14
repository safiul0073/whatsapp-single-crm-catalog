{{-- Shared fields for the create and edit pages. Expects $method (nullable), $action, $upsAccounts, $upsServices. --}}
<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
    <div class="lg:col-span-2 space-y-6">
        <div class="bg-white shadow-xs rounded-md border border-neutral-200 p-6">
            <h2 class="text-lg font-semibold text-neutral-800 mb-4">{{ __('Method Details') }}</h2>
            <form action="{{ $action }}" method="POST" id="methodForm">
                @csrf
                @if($method)
                    @method('PUT')
                @endif

                <div class="space-y-6">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <div>
                            <label class="form-label font-semibold text-neutral-700" for="name">{{ __('Method Name') }} <span class="text-error">*</span></label>
                            <input id="name" type="text" maxlength="80" class="form-input w-full mt-1" name="name" value="{{ old('name', $method?->name) }}" placeholder="{{ __('e.g., Express Delivery') }}" required>
                            @error('name')<p class="form-hint text-error">{{ $message }}</p>@enderror
                        </div>

                        <div>
                            <label class="form-label font-semibold text-neutral-700" for="carrier">{{ __('Carrier (Optional)') }}</label>
                            <input id="carrier" type="text" maxlength="80" class="form-input w-full mt-1" name="carrier" value="{{ old('carrier', $method?->carrier) }}" placeholder="{{ __('e.g., FedEx, UPS, Local Courier') }}">
                            @error('carrier')<p class="form-hint text-error">{{ $message }}</p>@enderror
                        </div>
                    </div>

                    <div>
                        <label class="form-label font-semibold text-neutral-700" for="description">{{ __('Description (Optional)') }}</label>
                        <textarea id="description" name="description" maxlength="200" class="form-input text-sm min-h-20 w-full mt-1" rows="3" placeholder="{{ __('Briefly describe this shipping option to customers...') }}">{{ old('description', $method?->description) }}</textarea>
                        @error('description')<p class="form-hint text-error">{{ $message }}</p>@enderror
                    </div>
                </div>
            </form>
        </div>

        <div class="bg-white shadow-xs rounded-md border border-neutral-200 p-6">
            <h2 class="text-lg font-semibold text-neutral-800 mb-1">{{ __('Live UPS rates') }}</h2>
            <p class="text-sm text-neutral-500 mb-4">{{ __('Pick a UPS account to refresh this method\'s zone prices from UPS every day. Leave it on fixed prices to type prices yourself.') }}</p>
            @if($upsAccounts->isEmpty())
                <p class="mb-4 text-sm text-neutral-600">
                    {{ __('No UPS account yet.') }}
                    <a href="{{ route('user.shipping.carriers.index') }}" class="font-medium text-primary hover:underline">{{ __('Add one in Courier accounts') }}</a>
                </p>
            @endif
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <div>
                    <label class="form-label font-semibold text-neutral-700" for="live_carrier_account_id">{{ __('UPS account') }}</label>
                    <select id="live_carrier_account_id" name="live_carrier_account_id" class="form-input w-full mt-1" form="methodForm">
                        <option value="">{{ __('Fixed prices (no live sync)') }}</option>
                        @foreach($upsAccounts as $account)
                            <option value="{{ $account->id }}" @selected((string) old('live_carrier_account_id', $method?->live_carrier_account_id) === (string) $account->id)>{{ $account->name }} ({{ $account->environment }})</option>
                        @endforeach
                    </select>
                    @error('live_carrier_account_id')<p class="form-hint text-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label class="form-label font-semibold text-neutral-700" for="live_service_code">{{ __('UPS service') }}</label>
                    <select id="live_service_code" name="live_service_code" class="form-input w-full mt-1" form="methodForm">
                        <option value="">{{ __('Choose a service') }}</option>
                        @foreach($upsServices as $code => $label)
                            <option value="{{ $code }}" @selected((string) old('live_service_code', $method?->live_service_code) === (string) $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('live_service_code')<p class="form-hint text-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label class="form-label font-semibold text-neutral-700" for="live_markup_percent">{{ __('Markup (%)') }}</label>
                    <input id="live_markup_percent" type="number" step="0.01" min="0" max="500" class="form-input w-full mt-1" name="live_markup_percent" value="{{ old('live_markup_percent', $method?->live_markup_percent) }}" placeholder="0" form="methodForm">
                    @error('live_markup_percent')<p class="form-hint text-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label class="form-label font-semibold text-neutral-700" for="live_markup_fixed">{{ __('Markup (fixed amount)') }}</label>
                    <input id="live_markup_fixed" type="number" step="0.01" min="0" max="100000" class="form-input w-full mt-1" name="live_markup_fixed" value="{{ old('live_markup_fixed', $method?->live_markup_fixed) }}" placeholder="0" form="methodForm">
                    @error('live_markup_fixed')<p class="form-hint text-error">{{ $message }}</p>@enderror
                </div>
            </div>
        </div>
    </div>

    <div class="lg:col-span-1 space-y-6">
        <div class="bg-white shadow-xs rounded-md border border-neutral-200 p-6">
            <h3 class="text-md font-semibold text-neutral-800 mb-4">{{ __('Delivery Timeframe & Status') }}</h3>
            <div class="space-y-4">
                <div>
                    <label class="form-label font-semibold text-neutral-700" for="estimated_delivery_min_days">{{ __('Min Delivery Days') }}</label>
                    <input id="estimated_delivery_min_days" type="number" min="0" max="365" class="form-input w-full mt-1" name="estimated_delivery_min_days" value="{{ old('estimated_delivery_min_days', $method?->estimated_delivery_min_days) }}" placeholder="1" form="methodForm">
                    @error('estimated_delivery_min_days')<p class="form-hint text-error">{{ $message }}</p>@enderror
                </div>

                <div>
                    <label class="form-label font-semibold text-neutral-700" for="estimated_delivery_max_days">{{ __('Max Delivery Days') }}</label>
                    <input id="estimated_delivery_max_days" type="number" min="0" max="365" class="form-input w-full mt-1" name="estimated_delivery_max_days" value="{{ old('estimated_delivery_max_days', $method?->estimated_delivery_max_days) }}" placeholder="3" form="methodForm">
                    @error('estimated_delivery_max_days')<p class="form-hint text-error">{{ $message }}</p>@enderror
                </div>

                <div>
                    <label class="form-label font-semibold text-neutral-700" for="round_up_to_kg">{{ __('Bill weight in steps of (kg)') }}</label>
                    <input id="round_up_to_kg" type="number" step="0.001" min="0" max="100" class="form-input w-full mt-1" name="round_up_to_kg" value="{{ old('round_up_to_kg', $method?->round_up_to_kg) }}" placeholder="0.5" form="methodForm">
                    <p class="mt-1 text-xs text-neutral-500">{{ __('Chargeable weight is rounded up to this step (DHL uses 0.5 kg). Leave blank to bill the exact weight.') }}</p>
                    @error('round_up_to_kg')<p class="form-hint text-error">{{ $message }}</p>@enderror
                </div>

                <div class="pt-2 border-t border-neutral-100">
                    <input type="hidden" name="is_active" value="0" form="methodForm">
                    <label class="flex items-center gap-2 mt-2">
                        <input type="checkbox" name="is_active" value="1" class="form-checkbox" @checked(old('is_active', $method?->is_active ?? true)) form="methodForm">
                        <span class="text-sm font-medium text-neutral-700">{{ __('Method is active') }}</span>
                    </label>
                    <p class="mt-1 text-xs text-neutral-500">{{ __('Inactive methods are hidden at checkout and skipped by the UPS sync.') }}</p>
                </div>
            </div>
        </div>

        <div class="bg-white shadow-xs rounded-md border border-neutral-200 p-6 flex flex-col gap-3">
            <x-ui.button type="submit" variant="primary" class="w-full justify-center" form="methodForm">
                <i class="ph ph-check"></i>
                <span>{{ $method ? __('Update Method') : __('Save Method') }}</span>
            </x-ui.button>
            <x-ui.button tag="a" href="{{ route('user.shipping.methods.index') }}" variant="outline" class="w-full justify-center">
                {{ __('Cancel') }}
            </x-ui.button>
        </div>
    </div>
</div>
