@php
    $canEditFabric = $canSeeCosting && auth()->user()->can('manufacturing.costing.manage');
    $fabricOld = old('garment') !== null;
    $fabricValue = fn (string $key, mixed $value): mixed => $fabricOld ? old($key, '') : $value;
    $fabricSizeIndex = collect($fabricResult['sizes'])->pluck('size')->flip();
    $fabricDetails = $fabricPlan->details ?? [];
    $fabricMethods = [
        'measure' => ['icon' => 'ph-ruler', 'label' => __('Measurements'), 'hint' => __('Best for T-shirts, hoodies, pants, shirts and skirts. Measure one size M; other sizes are worked out from it.')],
        'panels' => ['icon' => 'ph-puzzle-piece', 'label' => __('Pattern pieces'), 'hint' => __('Best for caps, bags, aprons and special designs. List every piece you cut for one size M, with seam allowance.')],
        'marker' => ['icon' => 'ph-scissors', 'label' => __('Cutting marker'), 'hint' => __('The most exact, for bulk cutting. The marker already includes the gaps between pieces, so set wastage below to 3 to 5%.')],
        'sample' => ['icon' => 'ph-scales', 'label' => __('Sample weight'), 'hint' => __('Best when a sample is ready. Weigh one finished size M without trims.')],
    ];
    $fabricFormulas = [
        'top' => __('(A + C + 10) × (B + 4) × 2'),
        'set_in' => __('Body (A + 8) × (B + 6) × 2, plus sleeves (C + 8) × (2 × D + 4) × 2'),
        'bottom' => __('(A + 10) × (B + 4) × 4'),
        'skirt' => __('(A + 8) × (B + 4) × 2'),
        'circle' => __('Square around the full circle: (2 × (A + 3 + B ÷ 3.14))²'),
        'flat' => __('A × B'),
    ];
    $fabricConfig = [
        'starters' => ['front' => __('Front'), 'back' => __('Back'), 'sleeve' => __('Sleeve')],
        'garments' => $garmentOptions,
        'sizes' => collect($fabricResult['sizes'])->map(fn (array $size): array => ['size' => $size['size'], 'qty' => $size['qty'], 'step' => $size['step']])->all(),
        'rows' => collect($inquiry->size_breakdown)->map(fn (array $row): array => ['color' => (string) ($row['color'] ?? ''), 'size' => $fabricSizeIndex[(string) ($row['size'] ?? '')], 'qty' => (int) $row['qty']])->all(),
        'overrides' => collect($fabricResult['sizes'])->map(fn (array $size, int $index): mixed => $fabricOld ? old("overrides.$index.value", '') : ($size['overridden'] ? $size['per_piece'] : ''))->all(),
        'plan' => [
            'method' => $fabricValue('method', $fabricPlan->method),
            'panels' => $fabricOld ? array_values((array) old('panels', [])) : ($fabricDetails['panels'] ?? []),
            ...collect(['sleeve_width_cm', 'marker_length_cm', 'marker_pieces', 'sample_weight_g', 'cut_loss_percent', 'grade_percent'])->mapWithKeys(fn (string $key): array => [$key => $fabricValue($key, $fabricDetails[$key] ?? '')])->all(),
            'garment' => $fabricValue('garment', $fabricPlan->garment),
            'gsm' => $fabricValue('gsm', $fabricPlan->gsm),
            'unit' => $fabricValue('unit', $fabricPlan->unit),
            'length_cm' => $fabricValue('length_cm', $fabricPlan->length_cm),
            'width_cm' => $fabricValue('width_cm', $fabricPlan->width_cm),
            'sleeve_cm' => $fabricValue('sleeve_cm', $fabricPlan->sleeve_cm),
            'extra_percent' => $fabricValue('extra_percent', $fabricPlan->extra_percent),
            'wastage_percent' => $fabricValue('wastage_percent', $fabricPlan->wastage_percent),
            'fabric_width_cm' => $fabricValue('fabric_width_cm', $fabricPlan->fabric_width_cm),
            'price' => $canSeeCosting ? $fabricValue('price', $fabricPlan->price_minor === null ? '' : \App\Modules\Commerce\Services\OrderMoney::decimal($fabricPlan->price_minor, $precision)) : '',
        ],
    ];
@endphp
<section class="card scroll-mt-20 p-4 sm:p-6" id="fabric" x-data="mfgFabricPlan()" data-config="{{ json_encode($fabricConfig) }}">
    <div class="flex flex-wrap items-start justify-between gap-2">
        <div>
            <h2 class="heading-5">{{ __('Fabric needed') }}</h2>
            <p class="mt-1 text-sm text-body">{{ __('Already filled in from the inquiry. Check it, then use it in the costing.') }}</p>
        </div>
        @if ($fabricPlan->exists)
            <x-ui.badge variant="success">{{ __('Saved :date', ['date' => $fabricPlan->updated_at->local()->format('d M')]) }}@if ($fabricPlan->editor) · {{ $fabricPlan->editor->name }}@endif</x-ui.badge>
        @else
            <x-ui.badge variant="info">{{ __('Automatic estimate') }}</x-ui.badge>
        @endif
    </div>

    <form method="POST" action="{{ route('user.manufacturing.inquiries.fabric.update', $inquiry) }}" novalidate>
        @csrf
        @method('PUT')
        <fieldset class="min-w-0" @disabled(! $canEditFabric)>
            <legend class="sr-only">{{ __('Fabric needed') }}</legend>
            <input type="hidden" name="unit" :value="plan.unit">
            <input type="hidden" name="method" :value="plan.method">

            <div class="mt-5 space-y-3 border-t border-border-soft pt-5">
                @include('manufacturing::user.inquiries.partials-step', ['number' => 1, 'title' => __('What are you making?')])
                <div class="grid grid-cols-2 gap-3 sm:pl-9 lg:grid-cols-4">
                    <label class="col-span-2 text-sm">
                        <span class="block text-xs font-semibold text-neutral-600">{{ __('Garment') }}</span>
                        <select name="garment" class="form-input form-input-sm mt-1" x-model="plan.garment" @change="pickGarment()">
                            @foreach ($garmentOptions as $value => $option)
                                <option value="{{ $value }}">{{ $option['label'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="text-sm">
                        <span class="block text-xs font-semibold text-neutral-600">{{ __('Fabric weight (GSM)') }}</span>
                        <input type="number" name="gsm" min="30" max="1500" class="form-input form-input-sm mt-1" x-model="plan.gsm">
                    </label>
                    <label class="text-sm" x-show="needsWidth()">
                        <span class="block text-xs font-semibold text-neutral-600">{{ __('Fabric width (cm)') }}</span>
                        <input type="number" name="fabric_width_cm" min="30" max="400" step="0.1" class="form-input form-input-sm mt-1" x-model="plan.fabric_width_cm">
                    </label>
                </div>
                <p class="flex gap-2 text-sm text-warning sm:pl-9" x-cloak x-show="plan.garment === 'other'"><i class="ph ph-warning mt-0.5" aria-hidden="true"></i>{{ __('We could not tell the garment from the product name. Please choose it.') }}</p>
            </div>

            <div class="mt-6 space-y-3 border-t border-border-soft pt-5">
                @include('manufacturing::user.inquiries.partials-step', ['number' => 2, 'title' => __('How much fabric does one piece take?'), 'hint' => __('We picked the usual way for this garment. The figure on each button is its result for one size M.')])
                <div class="space-y-4 sm:pl-9">
                    <div class="grid grid-cols-2 gap-2 lg:grid-cols-4" role="group" aria-label="{{ __('How to work it out') }}">
                        @foreach ($fabricMethods as $value => $method)
                            <button type="button" class="flex cursor-pointer items-center gap-2 rounded-md border px-3 py-2 text-left" :class="plan.method === '{{ $value }}' ? 'border-primary bg-primary/5' : 'border-border-default hover:border-primary/50'" :aria-pressed="plan.method === '{{ $value }}'" @click="pickMethod('{{ $value }}')">
                                <i class="ph {{ $method['icon'] }} text-xl text-primary" aria-hidden="true"></i>
                                <span class="min-w-0">
                                    <span class="block text-xs font-semibold text-title">{{ $method['label'] }}</span>
                                    <span class="block text-xs tabular-nums text-body" x-text="methodResult('{{ $value }}')"></span>
                                </span>
                            </button>
                        @endforeach
                    </div>
                    <div class="space-y-4 rounded-md bg-neutral-50 p-4">
                        @foreach ($fabricMethods as $value => $method)
                            <p class="text-sm text-body" x-show="plan.method === '{{ $value }}'">{{ $method['hint'] }}</p>
                        @endforeach
                <div class="grid items-center gap-5 sm:grid-cols-[160px_minmax(0,1fr)]" x-show="plan.method === 'measure'">
                    <div class="mx-auto w-40 text-primary" aria-hidden="true">
                        <svg viewBox="0 0 160 140" fill="none" stroke="currentColor" stroke-width="2" x-show="hasSleeve()">
                            <path class="fill-primary/10" d="M58 16 32 26 12 58l18 12 12-16v72h76V54l12 16 18-12-20-32-26-10c-4 10-40 10-44 0Z" />
                            <path stroke-dasharray="4 3" d="M66 26v98M44 84h72M118 26l22 36" />
                            <g fill="currentColor" stroke="none" font-size="13" font-weight="700"><text x="71" y="112">A</text><text x="94" y="80">B</text><text x="134" y="34">C</text><text x="10" y="40" x-show="shape() === 'set_in'">D</text></g>
                            <path stroke-dasharray="4 3" d="m21 44 17 13" x-show="shape() === 'set_in'" />
                        </svg>
                        <svg viewBox="0 0 160 140" fill="none" stroke="currentColor" stroke-width="2" x-cloak x-show="shape() === 'bottom'">
                            <path class="fill-primary/10" d="M46 12h68l10 116H92L80 56l-12 72H36Z" />
                            <path stroke-dasharray="4 3" d="M30 12 20 128M42 62h36" />
                            <g fill="currentColor" stroke="none" font-size="13" font-weight="700"><text x="8" y="72">A</text><text x="54" y="58">B</text></g>
                        </svg>
                        <svg viewBox="0 0 160 140" fill="none" stroke="currentColor" stroke-width="2" x-cloak x-show="shape() === 'skirt'">
                            <path class="fill-primary/10" d="M54 14h52l12 34v78H42V48Z" />
                            <path stroke-dasharray="4 3" d="M54 20v104M43 56h74" />
                            <g fill="currentColor" stroke="none" font-size="13" font-weight="700"><text x="60" y="98">A</text><text x="94" y="52">B</text></g>
                        </svg>
                        <svg viewBox="0 0 160 140" fill="none" stroke="currentColor" stroke-width="2" x-cloak x-show="shape() === 'circle'">
                            <circle class="fill-primary/10" cx="80" cy="70" r="60" /><circle cx="80" cy="70" r="16" />
                            <path stroke-dasharray="4 3" d="M96 70h44" />
                            <g fill="currentColor" stroke="none" font-size="13" font-weight="700"><text x="112" y="64">A</text><text x="75" y="75">B</text></g>
                        </svg>
                        <svg viewBox="0 0 160 140" fill="none" stroke="currentColor" stroke-width="2" x-cloak x-show="shape() === 'flat'">
                            <rect class="fill-primary/10" x="36" y="20" width="88" height="100" rx="4" />
                            <path stroke-dasharray="4 3" d="M52 20v100M36 96h88" />
                            <g fill="currentColor" stroke="none" font-size="13" font-weight="700"><text x="57" y="62">A</text><text x="98" y="91">B</text></g>
                        </svg>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <label class="text-sm">
                            <span class="block text-xs font-semibold text-neutral-600"><span x-show="['top', 'set_in'].includes(shape())">{{ __('A · Body length (cm)') }}</span><span x-show="['bottom'].includes(shape())">{{ __('A · Outside leg (cm)') }}</span><span x-show="['skirt', 'circle'].includes(shape())">{{ __('A · Skirt length (cm)') }}</span><span x-show="['flat'].includes(shape())">{{ __('A · Length (cm)') }}</span></span>
                            <input type="number" name="length_cm" min="1" step="0.1" class="form-input form-input-sm mt-1" x-model="plan.length_cm">
                        </label>
                        <label class="text-sm">
                            <span class="block text-xs font-semibold text-neutral-600"><span x-show="['top', 'set_in'].includes(shape())">{{ __('B · Chest, laid flat (cm)') }}</span><span x-show="['bottom'].includes(shape())">{{ __('B · Thigh, laid flat (cm)') }}</span><span x-show="['skirt'].includes(shape())">{{ __('B · Hip, laid flat (cm)') }}</span><span x-show="['circle'].includes(shape())">{{ __('B · Waist, laid flat (cm)') }}</span><span x-show="['flat'].includes(shape())">{{ __('B · Width (cm)') }}</span></span>
                            <input type="number" name="width_cm" min="1" step="0.1" class="form-input form-input-sm mt-1" x-model="plan.width_cm">
                        </label>
                        <label class="text-sm" x-show="hasSleeve()">
                            <span class="block text-xs font-semibold text-neutral-600">{{ __('C · Sleeve length (cm)') }}</span>
                            <input type="number" name="sleeve_cm" min="0" step="0.1" class="form-input form-input-sm mt-1" x-model="plan.sleeve_cm">
                        </label>
                        <label class="text-sm" x-show="shape() === 'set_in'">
                            <span class="block text-xs font-semibold text-neutral-600">{{ __('D · Upper sleeve, laid flat (cm)') }}</span>
                            <input type="number" name="sleeve_width_cm" min="0" step="0.1" class="form-input form-input-sm mt-1" x-model="plan.sleeve_width_cm">
                        </label>
                        <label class="text-sm">
                            <span class="block text-xs font-semibold text-neutral-600">{{ __('Collar, rib, pockets (+%)') }}</span>
                            <input type="number" name="extra_percent" min="0" step="0.1" class="form-input form-input-sm mt-1" x-model="plan.extra_percent">
                        </label>
                    </div>
                </div>
                <div class="space-y-3" x-cloak x-show="plan.method === 'panels'">
                    <div class="grid grid-cols-[1fr_1fr_1fr_1.5rem] sm:grid-cols-[minmax(0,1fr)_5rem_5rem_5rem_1.5rem] items-center gap-2 text-xs font-semibold text-neutral-600" aria-hidden="true">
                        <span class="hidden sm:block">{{ __('Piece') }}</span><span>{{ __('Length cm') }}</span><span>{{ __('Width cm') }}</span><span>{{ __('How many') }}</span><span></span>
                    </div>
                    <template x-for="(panel, index) in plan.panels" :key="panel.key">
                        <div class="grid grid-cols-[1fr_1fr_1fr_1.5rem] sm:grid-cols-[minmax(0,1fr)_5rem_5rem_5rem_1.5rem] items-center gap-2">
                            <input type="text" maxlength="60" class="form-input form-input-sm col-span-4 sm:col-span-1" :name="`panels[${index}][name]`" x-model="panel.name" aria-label="{{ __('Piece') }}">
                            <input type="number" min="0" step="0.1" class="form-input form-input-sm" :name="`panels[${index}][length]`" x-model="panel.length" aria-label="{{ __('Length cm') }}">
                            <input type="number" min="0" step="0.1" class="form-input form-input-sm" :name="`panels[${index}][width]`" x-model="panel.width" aria-label="{{ __('Width cm') }}">
                            <input type="number" min="0" step="1" class="form-input form-input-sm" :name="`panels[${index}][count]`" x-model="panel.count" aria-label="{{ __('How many') }}">
                            <button type="button" class="text-error" @click="removePanel(index)" aria-label="{{ __('Remove piece') }}"><i class="ph ph-trash"></i></button>
                        </div>
                    </template>
                    <x-ui.button type="button" size="sm" variant="outline" @click="addPanel()"><i class="ph ph-plus text-base"></i><span>{{ __('Add piece') }}</span></x-ui.button>
                </div>
                <div x-cloak x-show="plan.method === 'marker'">
                    <div class="grid grid-cols-2 gap-3">
                        <label class="text-sm">
                            <span class="block text-xs font-semibold text-neutral-600">{{ __('Marker length (cm)') }}</span>
                            <input type="number" name="marker_length_cm" min="0" step="0.1" class="form-input form-input-sm mt-1" x-model="plan.marker_length_cm">
                        </label>
                        <label class="text-sm">
                            <span class="block text-xs font-semibold text-neutral-600">{{ __('Garments in one marker') }}</span>
                            <input type="number" name="marker_pieces" min="0" step="1" class="form-input form-input-sm mt-1" x-model="plan.marker_pieces">
                        </label>
                    </div>
                </div>
                <div x-cloak x-show="plan.method === 'sample'">
                    <div class="grid grid-cols-2 gap-3">
                        <label class="text-sm">
                            <span class="block text-xs font-semibold text-neutral-600">{{ __('Sample weight (g)') }}</span>
                            <input type="number" name="sample_weight_g" min="0" step="0.1" class="form-input form-input-sm mt-1" x-model="plan.sample_weight_g">
                        </label>
                        <label class="text-sm">
                            <span class="block text-xs font-semibold text-neutral-600">{{ __('Cut away as scraps (%)') }}</span>
                            <input type="number" name="cut_loss_percent" min="0" step="0.1" class="form-input form-input-sm mt-1" x-model="plan.cut_loss_percent">
                        </label>
                    </div>
                </div>
                <label class="flex flex-wrap items-center gap-2 text-sm text-body" x-cloak x-show="['panels', 'sample'].includes(plan.method)">
                    {{ __('Each bigger size needs') }}
                    <span class="w-20"><input type="number" name="grade_percent" min="0" max="30" step="0.1" class="form-input form-input-sm" x-model="plan.grade_percent"></span>
                    {{ __('% more fabric') }}
                </label>
                    <details class="text-xs text-body">
                        <summary class="w-fit cursor-pointer font-semibold text-primary hover:underline">{{ __('Show the formula') }}</summary>
                        <p class="mt-1">@foreach ($fabricFormulas as $shape => $formula)<span x-show="plan.method === 'measure' && shape() === '{{ $shape }}'">{{ $formula }}</span>@endforeach<span x-show="plan.method === 'panels'">{{ __('length × width × how many, added up for all pieces') }}</span><span x-show="plan.method === 'marker'">{{ __('marker length × fabric width ÷ garments in the marker. Every size gets the same average.') }}</span><span x-show="plan.method === 'sample'">{{ __('sample weight ÷ (100% − scraps)') }}</span> <span x-show="plan.method === 'measure' && shape() !== 'flat'">{{ __('The added centimetres are seams and hems.') }}</span></p>
                    </details>
                    </div>
                    <p class="flex gap-2 text-sm text-warning" x-cloak x-show="guessedSizes()"><i class="ph ph-warning mt-0.5" aria-hidden="true"></i><span>{{ __('Counted as size M, please check under “Fabric for each size”:') }} <span x-text="guessedSizes()"></span></span></p>
                    <details class="group rounded-md border border-border-default" @if (collect($fabricConfig['overrides'])->filter()->isNotEmpty()) open @endif>
                        <summary class="flex cursor-pointer items-center gap-2 p-3 text-sm font-semibold text-title">
                            <i class="ph ph-caret-right text-neutral-500 transition-transform group-open:rotate-90" aria-hidden="true"></i>
                            {{ __('Fabric for each size') }}
                            <span class="ml-auto text-xs font-normal text-body">{{ trans_choice(':count size|:count sizes', count($fabricResult['sizes'])) }}</span>
                        </summary>
                        <div class="space-y-2 border-t border-border-soft p-3">
                            @if ($canEditFabric)
                                <p class="text-xs text-body">{{ __('Know the real figure for a size? Type it over the estimate. Clear it to go back.') }}</p>
                            @endif
                    <div class="overflow-x-auto rounded-md border border-border-default">
                        <table class="w-full border-collapse text-sm">
                            <thead>
                                <tr class="bg-neutral-50 text-xs font-semibold text-neutral-600">
                                    <th scope="col" class="px-3 py-2.5 text-left">{{ __('Size') }}</th>
                                    <th scope="col" class="px-3 py-2.5 text-right">{{ __('Pieces') }}</th>
                                    <th scope="col" class="px-3 py-2.5 text-right">{{ __('Per piece') }} (<span x-text="plan.unit === 'm' ? 'cm' : 'g'"></span>)</th>
                                    <th scope="col" class="px-3 py-2.5 text-right">{{ __('With wastage') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border-soft">
                                @foreach ($fabricResult['sizes'] as $size)
                                    <tr>
                                        <th scope="row" class="px-3 py-2 text-left font-medium text-title">{{ $size['size'] ?: __('One size') }}</th>
                                        <td class="px-3 py-2 text-right tabular-nums text-body">{{ number_format($size['qty']) }}</td>
                                        <td class="px-3 py-2">
                                            <input type="hidden" name="overrides[{{ $loop->index }}][size]" value="{{ $size['size'] }}">
                                            <input type="number" name="overrides[{{ $loop->index }}][value]" min="0" max="20000" step="0.1" class="form-input form-input-sm ml-auto w-24 text-right" x-model="overrides[{{ $loop->index }}]" :placeholder="estimate(sizes[{{ $loop->index }}])" aria-label="{{ __('Fabric per piece for size :size', ['size' => $size['size'] ?: __('One size')]) }}">
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2 text-right font-semibold tabular-nums text-title"><span x-text="sizeTotal({{ $loop->index }})"></span> <span x-text="plan.unit"></span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                        </div>
                    </details>
                </div>
            </div>

            <div class="mt-6 space-y-3 border-t border-border-soft pt-5">
                @include('manufacturing::user.inquiries.partials-step', ['number' => 3, 'title' => __('How do you buy the fabric?')])
                <div class="grid grid-cols-2 gap-3 sm:pl-9 lg:grid-cols-4">
                    <div class="col-span-2 text-sm">
                        <span class="block text-xs font-semibold text-neutral-600">{{ __('Bought by') }}</span>
                        <div class="mt-1 grid grid-cols-2 gap-1 rounded-md bg-neutral-100 p-1" role="group" aria-label="{{ __('Bought by') }}">
                            @foreach (['kg' => __('Weight (kg)'), 'm' => __('Length (metres)')] as $value => $label)
                                <button type="button" class="cursor-pointer rounded-sm px-2 py-1 text-sm font-semibold" :class="plan.unit === '{{ $value }}' ? 'bg-neutral-0 text-title shadow-sm' : 'text-body'" :aria-pressed="plan.unit === '{{ $value }}'" @click="pickUnit('{{ $value }}')">{{ $label }}</button>
                            @endforeach
                        </div>
                    </div>
                    <label class="text-sm">
                        <span class="block text-xs font-semibold text-neutral-600">{{ __('Wastage %') }}</span>
                        <input type="number" name="wastage_percent" min="0" max="100" step="0.1" class="form-input form-input-sm mt-1" x-model="plan.wastage_percent">
                    </label>
                    @if ($canSeeCosting)
                        <label class="text-sm">
                            <span class="block text-xs font-semibold text-neutral-600">{{ __('Price per') }} <span x-text="plan.unit"></span> ({{ $inquiry->currency }})</span>
                            <input type="number" name="price" min="0" step="0.01" class="form-input form-input-sm mt-1" x-model="plan.price" placeholder="0.00">
                        </label>
                    @endif
                </div>
                @if (count($fabricResult['colors']) > 1)
                    <div class="sm:pl-9">
                        <p class="text-xs font-semibold text-neutral-600">{{ __('To buy, by colour') }}</p>
                        <ul class="mt-1 grid gap-x-6 text-sm sm:grid-cols-2">
                        @foreach ($fabricResult['colors'] as $color)
                            <li class="flex items-center justify-between gap-3 border-b border-border-soft py-2">
                                <span class="flex min-w-0 items-center gap-2 text-title">
                                    @if ($swatches[$color['color']] ?? null)
                                        <svg class="h-4 w-4 shrink-0 rounded-full border border-border-strong" viewBox="0 0 16 16" aria-hidden="true"><rect width="16" height="16" fill="{{ $swatches[$color['color']] }}" /></svg>
                                    @endif
                                    <span class="truncate">{{ $color['color'] ?: __('Any colour') }}</span>
                                </span>
                                <span class="whitespace-nowrap font-semibold tabular-nums text-title"><span x-text="colorTotal(colors()[{{ $loop->index }}])"></span> <span x-text="plan.unit"></span></span>
                            </li>
                        @endforeach
                        </ul>
                    </div>
                @endif
            </div>

            <div class="-mx-6 -mb-6 mt-6 flex flex-col gap-4 rounded-b-md border-t border-border-default bg-neutral-0 px-6 py-4 sm:sticky sm:bottom-0 sm:z-10 lg:flex-row lg:items-center lg:justify-between">
                <dl class="flex flex-wrap gap-x-6 gap-y-2" aria-live="polite" x-show="ready()">
                    <div>
                        <dt class="text-xs text-body">{{ __('Fabric to buy') }}</dt>
                        <dd class="text-lg font-bold text-primary"><span x-text="ready() ? buy() : '—'"></span> <span x-text="plan.unit"></span></dd>
                    </div>
                    <div>
                        <dt class="text-xs text-body">{{ __('Average per piece') }}</dt>
                        <dd class="text-lg font-bold text-title" x-text="ready() ? average() : '—'"></dd>
                    </div>
                    @if ($canSeeCosting)
                        <div>
                            <dt class="text-xs text-body">{{ __('Fabric cost') }}</dt>
                            <dd class="text-lg font-bold text-title" x-show="hasPrice()"><span x-text="ready() ? cost() : ''"></span> {{ $inquiry->currency }}</dd>
                            <dd class="text-sm leading-7 text-body" x-show="!hasPrice()">{{ __('Add a price') }}</dd>
                        </div>
                    @endif
                </dl>
                <p class="flex gap-2 text-sm text-warning" x-cloak x-show="!ready()"><i class="ph ph-warning mt-0.5" aria-hidden="true"></i>{{ __('Fill in the fabric weight and the empty fields in step 2 to see the total.') }}</p>
                @if ($canEditFabric)
                    <div class="flex shrink-0 flex-wrap gap-2">
                        <x-ui.button type="submit" size="sm" variant="outline">{{ __('Save') }}</x-ui.button>
                        <x-ui.button type="submit" size="sm" name="use_in_costing" value="1"><span>{{ __('Save and go to costing') }}</span><i class="ph ph-arrow-right text-base"></i></x-ui.button>
                    </div>
                @endif
            </div>
        </fieldset>
    </form>
</section>
