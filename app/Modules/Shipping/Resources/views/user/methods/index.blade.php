<x-layouts.user>
    <x-slot:title>
        {{ __('Shipping Methods') }}
    </x-slot:title>

    <div class="px-4 sm:px-6 lg:px-8 py-8 w-full max-w-9xl mx-auto">
        <div class="mb-8 flex items-center justify-between">
            <div>
                <h1 class="text-2xl md:text-3xl text-neutral-800 font-bold mt-2">{{ __('Shipping Methods') }}</h1>
                <p class="text-sm text-neutral-500 mt-1">{{ __('Manage your delivery carriers, timelines, and shipping options.') }}</p>
            </div>
            <div class="grid grid-flow-col sm:auto-cols-max justify-start sm:justify-end gap-2">
                <x-ui.button tag="a" href="{{ route('user.shipping.methods.create') }}" variant="primary">
                    <i class="ph ph-plus"></i>
                    <span>{{ __('Add Method') }}</span>
                </x-ui.button>
            </div>
        </div>
        @include('shipping::user.management.partials.section-tabs', ['section' => 'storefront'])

        <div class="bg-white shadow-xs rounded-md border border-neutral-200">
            @if($methods->isEmpty())
                <div class="p-8 text-center text-neutral-500">
                    {{ __('No shipping methods found. Add one to get started.') }}
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm whitespace-nowrap">
                        <thead class="bg-neutral-50 text-neutral-500 border-b border-neutral-200">
                            <tr>
                                <th class="p-4 font-semibold">{{ __('Name') }}</th>
                                <th class="p-4 font-semibold">{{ __('Carrier') }}</th>
                                <th class="p-4 font-semibold">{{ __('Pricing') }}</th>
                                <th class="p-4 font-semibold">{{ __('Rates') }}</th>
                                <th class="p-4 font-semibold">{{ __('Est. Delivery') }}</th>
                                <th class="p-4 font-semibold">{{ __('Status') }}</th>
                                <th class="p-4 font-semibold text-right"><span class="sr-only">{{ __('Actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-100">
                            @foreach($methods as $method)
                                @php
                                    $min = $method->estimated_delivery_min_days;
                                    $max = $method->estimated_delivery_max_days;
                                @endphp
                                <tr class="hover:bg-neutral-50">
                                    <td class="p-4">
                                        <a href="{{ route('user.shipping.methods.edit', $method) }}" class="font-medium text-neutral-800 hover:text-primary">{{ $method->name }}</a>
                                        @if($method->description)
                                            <p class="text-xs text-neutral-500 truncate max-w-xs">{{ $method->description }}</p>
                                        @endif
                                    </td>
                                    <td class="p-4 text-neutral-600">{{ $method->carrier ?: '–' }}</td>
                                    <td class="p-4">
                                        @if($method->isLive())
                                            <span class="inline-flex items-center gap-1.5 py-1 px-2 rounded-md text-xs font-medium bg-success/10 text-success">
                                                <i class="ph ph-arrows-clockwise"></i>
                                                {{ __('Live · :service', ['service' => $upsServices[$method->live_service_code] ?? 'UPS']) }}
                                            </span>
                                            @if($method->live_sync_error)
                                                <p class="mt-1 text-xs text-error truncate max-w-xs">{{ $method->live_sync_error }}</p>
                                            @elseif($method->live_synced_at)
                                                <p class="mt-1 text-xs text-neutral-500">{{ __('Synced :time', ['time' => $method->live_synced_at->diffForHumans()]) }}</p>
                                            @else
                                                <p class="mt-1 text-xs text-neutral-500">{{ __('Not synced yet') }}</p>
                                            @endif
                                        @else
                                            <span class="text-neutral-600">{{ __('Fixed') }}</span>
                                        @endif
                                    </td>
                                    <td class="p-4 text-neutral-600">
                                        <a href="{{ route('user.shipping.index') }}" class="hover:text-primary">{{ trans_choice(':count rate|:count rates', $method->rates_count, ['count' => $method->rates_count]) }}</a>
                                    </td>
                                    <td class="p-4 text-neutral-600">
                                        @if($min !== null && $max !== null)
                                            {{ $min === $max ? trans_choice(':count day|:count days', $max, ['count' => $max]) : __(':min–:max days', ['min' => $min, 'max' => $max]) }}
                                        @elseif($max !== null)
                                            {{ trans_choice('Up to :count day|Up to :count days', $max, ['count' => $max]) }}
                                        @elseif($min !== null)
                                            {{ trans_choice('From :count day|From :count days', $min, ['count' => $min]) }}
                                        @else
                                            –
                                        @endif
                                    </td>
                                    <td class="p-4">
                                        @if($method->is_active)
                                            <span class="inline-flex items-center gap-1.5 py-1 px-2 rounded-md text-xs font-medium bg-success/10 text-success">{{ __('Active') }}</span>
                                        @else
                                            <span class="inline-flex items-center gap-1.5 py-1 px-2 rounded-md text-xs font-medium bg-neutral-100 text-neutral-600">{{ __('Inactive') }}</span>
                                        @endif
                                    </td>
                                    <td class="p-4">
                                        <div class="flex items-center justify-end gap-2">
                                            @if($method->isLive())
                                                <form action="{{ route('user.shipping.methods.sync-live', $method) }}" method="POST">
                                                    @csrf
                                                    <x-ui.button type="submit" variant="outline" size="sm">
                                                        <i class="ph ph-arrows-clockwise"></i>
                                                        <span>{{ __('Sync') }}</span>
                                                    </x-ui.button>
                                                </form>
                                            @endif
                                            <x-ui.button tag="a" href="{{ route('user.shipping.methods.edit', $method) }}" variant="outline" size="sm">
                                                {{ __('Edit') }}
                                            </x-ui.button>
                                            <form
                                                action="{{ route('user.shipping.methods.destroy', $method) }}"
                                                method="POST"
                                                data-confirm
                                                data-confirm-title="{{ __('Delete Shipping Method?') }}"
                                                data-confirm-message="{{ __('This also deletes its :count zone rate(s).', ['count' => $method->rates_count]) }}"
                                                data-confirm-button="{{ __('Delete Method') }}"
                                                data-confirm-variant="danger"
                                                data-confirm-icon="ph-trash"
                                            >
                                                @csrf
                                                @method('DELETE')
                                                <x-ui.button type="submit" variant="outline" size="sm" class="text-error" aria-label="{{ __('Delete :name', ['name' => $method->name]) }}">
                                                    <i class="ph ph-trash"></i>
                                                </x-ui.button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</x-layouts.user>
