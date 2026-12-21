@php
    $specIcons = ['Fit' => 'ph-t-shirt', 'Finishing' => 'ph-sparkle', 'Sample' => 'ph-scissors', 'Packing' => 'ph-package', 'Shipping' => 'ph-truck'];
    $brandingIcons = ['screen_print' => 'ph-paint-roller', 'dtf_print' => 'ph-printer', 'sublimation' => 'ph-drop', 'embroidery' => 'ph-needle', 'woven_label' => 'ph-tag-simple', 'hang_tag' => 'ph-tag', 'custom_packaging' => 'ph-gift'];
    $brandingLabels = ['dtf_print' => __('DTF print')];
    $specs = [
        ['icon' => 'ph-coat-hanger', 'label' => __('Product'), 'value' => $inquiry->product_name],
        ['icon' => 'ph-grid-nine', 'label' => __('Fabric'), 'value' => $inquiry->fabric],
        ['icon' => 'ph-scales', 'label' => __('Fabric weight'), 'value' => $inquiry->gsm ? $inquiry->gsm.' GSM' : null],
        ...array_map(fn (array $row): array => ['icon' => $specIcons[$row['label']] ?? 'ph-dot-outline', 'label' => __($row['label']), 'value' => $row['value']], $notes['specs']),
    ];
@endphp
<section class="card scroll-mt-20 space-y-6 p-4 sm:p-6" id="request">
    <h2 class="heading-5">{{ __('What the customer wants') }}</h2>

    <dl class="grid grid-cols-2 gap-3 lg:grid-cols-3">
        @foreach ($specs as $spec)
            <div class="flex items-start gap-3 rounded-md bg-neutral-50 p-3">
                <i class="ph {{ $spec['icon'] }} mt-0.5 hidden text-xl text-primary sm:block"></i>
                <div class="min-w-0">
                    <dt class="text-xs text-neutral-500">{{ $spec['label'] }}</dt>
                    <dd class="break-words text-sm font-semibold {{ $spec['value'] ? 'text-title' : 'text-neutral-400' }}">{{ $spec['value'] ?: __('Not given') }}</dd>
                </div>
            </div>
        @endforeach
    </dl>

    <div>
        <h3 class="text-sm font-semibold text-title">{{ __('Colours and sizes') }}</h3>
        <div class="mt-2 overflow-x-auto rounded-md border border-border-default">
            <table class="w-full min-w-max border-collapse text-sm">
                <thead>
                    <tr class="bg-neutral-50 text-xs font-semibold text-neutral-600">
                        <th scope="col" class="px-3 py-2.5 text-left">{{ __('Colour') }}</th>
                        @foreach ($sizes as $size)
                            <th scope="col" class="px-3 py-2.5 text-right">{{ $size ?: __('One size') }}</th>
                        @endforeach
                        <th scope="col" class="px-3 py-2.5 text-right">{{ __('Total') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border-soft">
                    @foreach ($byColor as $color => $rows)
                        <tr>
                            <th scope="row" class="px-3 py-2.5 text-left font-medium text-title">
                                <span class="flex items-center gap-2">
                                    @if ($swatches[$color] ?? null)
                                        <svg class="h-4 w-4 shrink-0 rounded-full border border-border-strong" viewBox="0 0 16 16" aria-hidden="true"><rect width="16" height="16" fill="{{ $swatches[$color] }}" /></svg>
                                    @else
                                        <i class="ph ph-palette text-base text-neutral-400" aria-hidden="true"></i>
                                    @endif
                                    {{ $color ?: __('Any colour') }}
                                </span>
                            </th>
                            @foreach ($sizes as $size)
                                @php $qty = (int) $rows->where('size', $size)->sum('qty'); @endphp
                                <td class="px-3 py-2.5 text-right tabular-nums {{ $qty ? 'text-title' : 'text-neutral-400' }}">{{ $qty ? number_format($qty) : '—' }}</td>
                            @endforeach
                            <td class="px-3 py-2.5 text-right font-semibold tabular-nums text-title">{{ number_format($rows->sum('qty')) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                @if ($byColor->count() > 1)
                    <tfoot>
                        <tr class="border-t border-border-default bg-neutral-50 font-semibold text-title">
                            <th scope="row" class="px-3 py-2.5 text-left">{{ __('All colours') }}</th>
                            @foreach ($sizes as $size)
                                <td class="px-3 py-2.5 text-right tabular-nums">{{ number_format(collect($inquiry->size_breakdown)->where('size', $size)->sum('qty')) }}</td>
                            @endforeach
                            <td class="px-3 py-2.5 text-right tabular-nums">{{ number_format($inquiry->total_qty) }}</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </div>

    <div class="grid gap-6 lg:grid-cols-2">
        <div>
            <h3 class="text-sm font-semibold text-title">{{ __('Branding') }}</h3>
            <ul class="mt-2 space-y-2 text-sm">
                @forelse ($inquiry->customization ?? [] as $item)
                    <li class="flex items-start gap-3 rounded-md border border-border-default p-3">
                        <i class="ph {{ $brandingIcons[$item['type'] ?? ''] ?? 'ph-paint-brush' }} mt-0.5 text-xl text-primary"></i>
                        <div class="min-w-0">
                            <p class="font-semibold text-title">{{ $brandingLabels[$item['type'] ?? ''] ?? __(ucfirst(str_replace('_', ' ', $item['type'] ?? ''))) }}</p>
                            <p class="text-xs text-body">{{ __('Position: :place', ['place' => ($item['placement'] ?? '') ?: __('not given')]) }}</p>
                            @if (! empty($item['notes']))<p class="mt-1 whitespace-pre-line text-body">{{ $item['notes'] }}</p>@endif
                        </div>
                    </li>
                @empty
                    <li class="text-body">{{ __('No printing, embroidery or labels asked for.') }}</li>
                @endforelse
            </ul>
        </div>
        <div>
            <h3 class="text-sm font-semibold text-title">{{ __('Special requests') }}</h3>
            @if ($notes['requests'] !== [])
                <ul class="mt-2 space-y-2 text-sm">
                    @foreach ($notes['requests'] as $item)
                        <li class="flex items-start gap-2 text-title"><i class="ph-fill ph-check-circle mt-0.5 text-base text-primary"></i>{{ $item }}</li>
                    @endforeach
                </ul>
            @endif
            @if ($notes['text'] !== '')
                <blockquote class="mt-3 whitespace-pre-line rounded-md bg-neutral-50 p-3 text-sm text-title">{{ $notes['text'] }}</blockquote>
            @endif
            @if ($notes['requests'] === [] && $notes['text'] === '')
                <p class="mt-2 text-sm text-body">{{ __('The customer added no notes.') }}</p>
            @endif
        </div>
    </div>
</section>
