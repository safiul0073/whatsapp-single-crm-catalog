<x-layouts.user :title="__('Place order')">
    @php
        $contact = $cart->customer?->contact;
        $phone = $contact?->phone ?: $cart->customer?->verified_phone;
        $addresses = ($cart->customer?->addresses ?? collect())->sortByDesc('is_default')->values();
        $addressId = (string) (session()->hasOldInput() ? old('address_id') : $addresses->first()?->id);
        $country = old('shipping_address.country', $presence['country'] ?? '');
        $warningsByItem = collect($summary['warnings'])->groupBy(fn (array $w): string => (string) $w['item_id']);
        $money = fn ($amount): string => $summary['currency'].' '.number_format((float) $amount, $summary['precision']);
        $boxes = collect($summary['groups'])->filter(fn (array $g): bool => $g['type'] !== 'retail' && $g['items'] !== []);
        $singles = collect($summary['items'])->whereNotIn('group_id', $boxes->pluck('id'));
        $fields = [
            'name' => ['label' => __('Full name'), 'max' => 150, 'required' => true, 'default' => $contact?->name],
            'phone' => ['label' => __('Phone number'), 'max' => 32, 'required' => true, 'default' => $phone],
            'line1' => ['label' => __('Address'), 'max' => 255, 'required' => true, 'default' => ''],
            'line2' => ['label' => __('Apartment, floor (optional)'), 'max' => 255, 'required' => false, 'default' => ''],
            'city' => ['label' => __('City'), 'max' => 120, 'required' => true, 'default' => ''],
            'state' => ['label' => __('State or region (optional)'), 'max' => 120, 'required' => false, 'default' => ''],
            'postal_code' => ['label' => __('Postal code (optional)'), 'max' => 30, 'required' => false, 'default' => ''],
        ];
    @endphp
    <div class="space-y-5">
        <header>
            <a href="{{ route('user.commerce.carts.show', $cart) }}" class="text-xs font-semibold text-primary hover:underline"><i class="ph ph-arrow-left"></i> {{ __('Back to cart') }}</a>
            <h1 class="heading-3 font-bold text-title">{{ __('Place order for :name', ['name' => $contact?->name ?: __('this shopper')]) }}</h1>
            <p class="mt-1 text-sm text-body">{{ __('Place it only after the customer agrees. They get the normal order messages, and their cart becomes empty.') }}</p>
        </header>

        <form method="POST" action="{{ route('user.commerce.carts.order.store', $cart) }}" x-data="cartOrder({{ Js::from(['previewUrl' => route('user.commerce.carts.order.preview', $cart), 'addressId' => $addressId, 'shippingMethodId' => (string) old('shipping_method_id', '')]) }})" x-on:change="changed($event)" x-on:submit="submitting = true" class="grid grid-cols-1 items-start gap-5 lg:grid-cols-3">
            @csrf
            <div class="space-y-5 lg:col-span-2">
                <section class="card space-y-3">
                    <h2 class="text-sm font-semibold text-title">{{ __('Delivery address') }}</h2>
                    @if($addresses->isNotEmpty())
                        <label class="visitor-filter-label">
                            {{ __('Send to') }}
                            <select name="address_id" class="visitor-select w-full" x-model="addressId">
                                @foreach($addresses as $saved)
                                    <option value="{{ $saved->id }}">{{ collect([$saved->label, $saved->address['name'] ?? null, $saved->address['line1'] ?? null, $saved->address['city'] ?? null, $saved->address['country'] ?? null])->filter()->implode(' · ') }}</option>
                                @endforeach
                                <option value="">{{ __('Another address') }}</option>
                            </select>
                        </label>
                    @endif
                    <fieldset class="grid grid-cols-1 gap-3 sm:grid-cols-2" x-show="addressId === ''" :disabled="addressId !== ''">
                        @foreach($fields as $name => $field)
                            <label class="visitor-filter-label">
                                {{ $field['label'] }}
                                <input type="{{ $name === 'phone' ? 'tel' : 'text' }}" name="shipping_address[{{ $name }}]" value="{{ old('shipping_address.'.$name, $field['default']) }}" maxlength="{{ $field['max'] }}" class="form-input w-full" @required($field['required'])>
                                @error('shipping_address.'.$name)<span class="text-xs text-error">{{ $message }}</span>@enderror
                            </label>
                        @endforeach
                        <label class="visitor-filter-label">
                            {{ __('Country') }}
                            <select name="shipping_address[country]" class="visitor-select w-full" required>
                                <option value="">{{ __('Select country') }}</option>
                                @foreach($countries as $iso => $option)
                                    <option value="{{ $iso }}" @selected($country === $iso)>{{ $option['name'] }}</option>
                                @endforeach
                            </select>
                            @error('shipping_address.country')<span class="text-xs text-error">{{ $message }}</span>@enderror
                        </label>
                        @if(! $cart->customer)
                            <label class="visitor-filter-label">
                                {{ __('Email (optional)') }}
                                <input type="email" name="email" value="{{ old('email') }}" maxlength="255" class="form-input w-full">
                                @error('email')<span class="text-xs text-error">{{ $message }}</span>@enderror
                            </label>
                        @endif
                    </fieldset>
                </section>

                <section class="card space-y-3">
                    <h2 class="text-sm font-semibold text-title">{{ __('Items') }}</h2>
                    @foreach($boxes as $group)
                        @include('commerce::user.carts.partials.box')
                    @endforeach
                    @if($singles->isNotEmpty())
                        @include('commerce::user.carts.partials.lines', ['items' => $singles])
                    @endif
                </section>
            </div>

            <section class="card space-y-4">
                <h2 class="text-sm font-semibold text-title">{{ __('Shipping, payment and total') }}</h2>
                <label class="visitor-filter-label" x-show="preview?.shipping_options?.length">
                    {{ __('Shipping') }}
                    <select name="shipping_method_id" class="visitor-select w-full" x-model="shippingMethodId">
                        <template x-for="option in preview?.shipping_options ?? []" :key="option.id">
                            <option :value="String(option.id)" :selected="String(option.id) === shippingMethodId" x-text="option.name + ' — ' + option.currency + ' ' + option.price"></option>
                        </template>
                    </select>
                </label>
                <label class="visitor-filter-label">
                    {{ __('Payment') }}
                    <select name="payment_method_id" class="visitor-select w-full">
                        <option value="">{{ __('Customer pays later') }}</option>
                        @foreach($paymentMethods as $method)
                            <option value="{{ $method['id'] }}" @selected(old('payment_method_id') === (string) $method['id'])>{{ $method['name'] ?? $method['id'] }}</option>
                        @endforeach
                    </select>
                    @error('payment_method_id')<span class="text-xs text-error">{{ $message }}</span>@enderror
                </label>
                <p class="text-xs text-body">{{ __('The order waits for payment. Mark it as paid on the order page when the money arrives.') }}</p>

                <dl class="space-y-1 border-t border-border-soft pt-3 text-sm" x-show="preview">
                    <div class="flex justify-between"><dt class="text-body">{{ __('Subtotal') }}</dt><dd class="tabular-nums" x-text="money(preview?.subtotal)"></dd></div>
                    <template x-for="discount in preview?.discounts ?? []" :key="discount.label">
                        <div class="flex justify-between"><dt class="text-body" x-text="[discount.label, discount.reference].filter(Boolean).join(' · ')"></dt><dd class="tabular-nums" x-text="'− ' + money(discount.amount)"></dd></div>
                    </template>
                    <div class="flex justify-between"><dt class="text-body">{{ __('Shipping') }}</dt><dd class="tabular-nums" x-text="preview?.shipping_required ? money(preview?.shipping_amount) : @js(__('Included'))"></dd></div>
                    <div class="flex justify-between text-base font-semibold text-title"><dt>{{ __('Total') }}</dt><dd class="tabular-nums" x-text="money(preview?.total)"></dd></div>
                </dl>
                <p class="text-xs text-error" x-show="preview?.coupon_problem">{{ __('The coupon in this cart is not counted:') }} <span x-text="preview?.coupon_problem"></span></p>
                <p class="text-xs text-error" x-show="preview?.shipping_quote_required">{{ __('No shipping rate covers this address. Add a rate in Shipping, or use another address.') }}</p>
                <p class="text-xs text-error" role="alert" x-show="error" x-text="error"></p>
                <p class="text-xs text-body" x-show="!preview && !error && !loading">{{ __('Fill in the address to see the total.') }}</p>
                <p class="text-xs text-body" x-show="loading">{{ __('Checking the total…') }}</p>
                @if($errors->has('cart') || $errors->has('expected_total') || $errors->has('address_id') || $errors->has('groups') || $errors->has('shipping_method_id'))
                    <p class="text-sm text-error" role="alert">{{ collect(['cart', 'expected_total', 'address_id', 'groups', 'shipping_method_id'])->map(fn (string $key): string => $errors->first($key))->filter()->first() }}</p>
                @endif
                <input type="hidden" name="expected_total" :value="preview?.total ?? ''">
                <button type="submit" class="btn btn-primary w-full disabled:cursor-not-allowed disabled:opacity-50" :disabled="!ready()"><i class="ph ph-shopping-bag"></i> {{ __('Place order') }}</button>
            </section>
        </form>
    </div>
</x-layouts.user>
