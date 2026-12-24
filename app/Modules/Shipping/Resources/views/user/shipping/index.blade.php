<x-layouts.user>
    <x-slot:title>
        {{ __('Shipping Zones & Rates') }}
    </x-slot:title>

    <div class="px-4 sm:px-6 lg:px-8 py-8 w-full max-w-9xl mx-auto">
        <div class="sm:flex sm:justify-between sm:items-center mb-8">
            <div class="mb-4 sm:mb-0">
                <h1 class="text-2xl md:text-3xl text-neutral-800 font-bold">{{ __('Shipping Zones') }}</h1>
                <p class="text-sm text-neutral-500 mt-1">{{ __('Manage regions and the rates customers pay for shipping.') }}</p>
            </div>
            <div class="grid grid-flow-col sm:auto-cols-max justify-start sm:justify-end gap-2">
                <x-ui.button tag="a" href="{{ route('user.shipping.rate-sheets.create') }}" variant="outline">
                    <i class="ph ph-upload-simple"></i>
                    <span>{{ __('Upload rate sheet') }}</span>
                </x-ui.button>
                <x-ui.button tag="a" href="{{ route('user.shipping.zones.create') }}" variant="primary">
                    <i class="ph ph-plus"></i>
                    <span>{{ __('Create Zone') }}</span>
                </x-ui.button>
            </div>
        </div>
        @include('shipping::user.management.partials.section-tabs', ['section' => 'storefront'])

        @foreach($liveMethods as $liveMethod)
            <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-md border {{ $liveMethod->live_sync_error ? 'border-amber-300 bg-amber-50' : 'border-emerald-200 bg-emerald-50' }} px-4 py-3">
                <div class="text-sm">
                    <span class="font-semibold text-neutral-800">{{ $liveMethod->name }}</span>
                    <span class="ml-2 rounded-full bg-white px-2 py-0.5 text-xs font-medium text-emerald-700">{{ __('Live · UPS') }}</span>
                    <span class="ml-2 text-neutral-600">{{ $liveMethod->live_synced_at ? __('Synced :time', ['time' => $liveMethod->live_synced_at->diffForHumans()]) : __('Not synced yet') }}</span>
                    @if($liveMethod->live_sync_error)
                        <p class="mt-1 text-xs text-amber-800">{{ $liveMethod->live_sync_error }}</p>
                    @endif
                </div>
                <form action="{{ route('user.shipping.methods.sync-live', $liveMethod) }}" method="POST">
                    @csrf
                    <x-ui.button type="submit" variant="outline">
                        <i class="ph ph-arrows-clockwise"></i>
                        <span>{{ __('Sync now') }}</span>
                    </x-ui.button>
                </form>
            </div>
        @endforeach

        <div class="bg-white shadow-xs rounded-md border border-neutral-200">
            @forelse($zones as $zone)
                <div class="p-5 border-b border-neutral-200 last:border-b-0">
                    <div class="flex items-center justify-between">
                        <div>
                            <h2 class="text-lg font-semibold text-neutral-800">{{ $zone->name }}</h2>
                            <p class="text-sm text-neutral-500 mt-0.5">
                                {{ $zone->countries->pluck('country_code')->join(', ') ?: __('No countries assigned') }}
                            </p>
                        </div>
                        <x-ui.button tag="a" href="{{ route('user.shipping.zones.edit', $zone) }}" variant="outline" size="sm">
                            {{ __('Edit Zone') }}
                        </x-ui.button>
                    </div>

                    @if($zone->is_active && $zone->rates->contains('is_sample', true) && ! $zone->rates->contains(fn ($rate) => $rate->is_active && ! $rate->is_sample))
                        <div class="mt-4 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                            {{ __('Customers cannot check out to these countries: all rates here are samples. Open Edit Zone to use them at checkout.') }}
                        </div>
                    @endif

                    <div class="mt-4">
                        <table class="w-full text-left text-sm text-neutral-600">
                            <thead class="bg-neutral-50 border-y border-neutral-200">
                                <tr>
                                    <th class="py-2 px-4 font-semibold">{{ __('Method') }}</th>
                                    <th class="py-2 px-4 font-semibold">{{ __('Weight Range') }}</th>
                                    <th class="py-2 px-4 font-semibold">{{ __('Price') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($zone->rates as $rate)
                                    <tr class="border-b border-neutral-100 last:border-b-0">
                                        <td class="py-2 px-4">{{ $rate->method->name ?? 'Standard' }}@if($rate->method?->live_carrier_account_id) <span class="ml-1 text-xs font-medium text-emerald-700">{{ __('Live') }}</span>@endif @if($rate->is_sample) <span class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 text-[11px] font-semibold text-amber-800">{{ __('Sample') }}</span>@endif</td>
                                        <td class="py-2 px-4">
                                            {{ (float) $rate->min_weight_kg }} kg - {{ $rate->max_weight_kg ? (float) $rate->max_weight_kg . ' kg' : 'and up' }}
                                        </td>
                                        <td class="py-2 px-4 font-semibold">${{ number_format($rate->price, 2) }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="3" class="py-4 px-4 text-center text-neutral-500">{{ __('No rates configured for this zone.') }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            @empty
                <div class="p-8 text-center">
                    <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-neutral-100 mb-4">
                        <i class="ph ph-globe text-2xl text-neutral-500"></i>
                    </div>
                    <h2 class="text-lg font-semibold text-neutral-800">{{ __('No Shipping Zones') }}</h2>
                    <p class="text-sm text-neutral-500 mt-1 max-w-sm mx-auto">{{ __('Create a shipping zone to configure where you ship to and how much to charge.') }}</p>
                </div>
            @endforelse
        </div>
    </div>
</x-layouts.user>
