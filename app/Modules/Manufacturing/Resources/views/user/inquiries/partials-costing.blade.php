    @can('manufacturing.costing.manage')
    <section class="card scroll-mt-20 p-4 sm:p-6" id="costing">
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
                <h2 class="heading-5">{{ __('Internal costing') }}</h2>
                <p class="mt-1 text-sm text-body">{{ __('Add up what the order costs you, then set your profit.') }}</p>
            </div>
            <span class="inline-flex items-center gap-1 rounded-sm bg-neutral-100 px-2 py-1 text-xs text-neutral-600"><i class="ph ph-lock-key"></i>{{ __('Never shown to the customer') }}</span>
        </div>
        <form method="POST" action="{{ route('user.manufacturing.inquiries.costings.store', $inquiry) }}" class="mt-5" x-data="mfgCostingEditor()"
            data-lines="{{ json_encode(array_values($costingLines)) }}"
            data-quantity="{{ old('quantity', $latestCosting?->quantity ?? $inquiry->total_qty) }}"
            data-margin="{{ old('margin_percent', $latestCosting?->margin_percent ?? \App\Modules\Manufacturing\Models\ManufacturingSetting::forWorkspace($inquiry->workspace_id)->default_margin_percent) }}">
            @csrf
            <div class="space-y-3 border-t border-border-soft pt-5">
                @include('manufacturing::user.inquiries.partials-step', ['number' => 1, 'title' => __('What does it cost you?'), 'hint' => __('One line for each cost. Tap a name to add it.')])
                <div class="space-y-3 sm:pl-9">
                    <div class="hidden gap-2 text-xs font-semibold text-neutral-600 md:grid md:grid-cols-[minmax(0,1.2fr)_minmax(0,1.5fr)_5rem_6rem_8rem_4.5rem_1.5rem]" aria-hidden="true">
                        <span>{{ __('Cost') }}</span><span>{{ __('Details') }}</span><span>{{ __('Quantity') }}</span><span>{{ __('Unit cost') }}</span><span>{{ __('Charged') }}</span><span class="text-right">{{ __('Total') }}</span><span></span>
                    </div>
                    <template x-for="(line, index) in lines" :key="line.key">
                        <div class="grid grid-cols-2 gap-2 rounded-md border border-border-default p-3 md:items-center md:border-0 md:p-0 md:grid-cols-[minmax(0,1.2fr)_minmax(0,1.5fr)_5rem_6rem_8rem_4.5rem_1.5rem]">
                            <label class="col-span-2 text-xs md:col-span-1">
                                <span class="font-semibold text-neutral-600 md:sr-only">{{ __('Cost') }}</span>
                                <select class="form-input form-input-sm" :name="`lines[${index}][category]`" x-model="line.category">
                                    @foreach ($categoryLabels as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="col-span-2 text-xs md:col-span-1">
                                <span class="font-semibold text-neutral-600 md:sr-only">{{ __('Details') }}</span>
                                <input type="text" maxlength="255" class="form-input form-input-sm" :name="`lines[${index}][description]`" x-model="line.description" placeholder="{{ __('Optional') }}">
                            </label>
                            <label class="text-xs">
                                <span class="font-semibold text-neutral-600 md:sr-only">{{ __('Quantity') }}</span>
                                <input type="number" min="0" step="0.001" class="form-input form-input-sm" :name="`lines[${index}][qty]`" x-model="line.qty" required>
                            </label>
                            <label class="text-xs">
                                <span class="font-semibold text-neutral-600 md:sr-only">{{ __('Unit cost') }}</span>
                                <input type="number" min="0" step="0.0001" class="form-input form-input-sm" :name="`lines[${index}][unit_cost]`" x-model="line.unit_cost" placeholder="0.00" required>
                            </label>
                            <label class="text-xs">
                                <span class="font-semibold text-neutral-600 md:sr-only">{{ __('Charged') }}</span>
                                <select class="form-input form-input-sm" :name="`lines[${index}][basis]`" x-model="line.basis">
                                    <option value="per_piece">{{ __('Per piece') }}</option>
                                    <option value="per_order">{{ __('Per order') }}</option>
                                </select>
                            </label>
                            <div class="flex items-end justify-between gap-2 md:contents">
                                <p class="py-2 text-right text-sm font-semibold tabular-nums text-title" x-text="lineTotal(line)"></p>
                                <button type="button" class="cursor-pointer py-2 text-right text-neutral-400 hover:text-error disabled:invisible" :disabled="lines.length === 1" @click="remove(index)" aria-label="{{ __('Remove line') }}"><i class="ph ph-trash text-base"></i></button>
                            </div>
                        </div>
                    </template>
                    <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Add a cost') }}">
                        @foreach ($categoryLabels as $value => $label)
                            <button type="button" class="inline-flex cursor-pointer items-center gap-1 rounded-full border border-border-default px-3 py-1 text-xs font-medium text-body hover:border-primary hover:text-primary" @click="add('{{ $value }}')" x-show="'{{ $value }}' === 'other' || !lines.some((line) => line.category === '{{ $value }}')"><i class="ph ph-plus" aria-hidden="true"></i>{{ $label }}</button>
                        @endforeach
                    </div>
                </div>
            </div>

            <div class="mt-6 space-y-3 border-t border-border-soft pt-5">
                @include('manufacturing::user.inquiries.partials-step', ['number' => 2, 'title' => __('How much profit do you want?')])
                <div class="grid grid-cols-2 gap-3 sm:pl-9 lg:grid-cols-4">
                    <label class="text-sm">
                        <span class="block text-xs font-semibold text-neutral-600">{{ __('Quantity (pcs)') }}</span>
                        <input type="number" min="1" name="quantity" x-model.number="quantity" class="form-input form-input-sm mt-1" required>
                    </label>
                    <label class="text-sm">
                        <span class="block text-xs font-semibold text-neutral-600">{{ __('Profit on top of cost (%)') }}</span>
                        <input type="number" min="0" max="500" step="0.01" name="margin_percent" x-model="margin" class="form-input form-input-sm mt-1" required>
                    </label>
                    <label class="col-span-2 text-sm">
                        <span class="block text-xs font-semibold text-neutral-600">{{ __('Internal notes') }}</span>
                        <input type="text" name="notes" maxlength="2000" class="form-input form-input-sm mt-1" value="{{ old('notes') }}" placeholder="{{ __('Supplier quotes, assumptions') }}">
                    </label>
                </div>
            </div>

            <div class="-mx-6 -mb-6 mt-6 flex flex-col gap-4 rounded-b-md border-t border-border-default bg-neutral-0 px-6 py-4 sm:sticky sm:bottom-0 sm:z-10 lg:flex-row lg:items-center lg:justify-between">
                <dl class="flex flex-wrap gap-x-6 gap-y-2" aria-live="polite">
                    <div><dt class="text-xs text-body">{{ __('Total cost') }}</dt><dd class="text-lg font-bold text-title"><span x-text="total()"></span> {{ $inquiry->currency }}</dd></div>
                    <div><dt class="text-xs text-body">{{ __('Cost per piece') }}</dt><dd class="text-lg font-bold text-title"><span x-text="unitCost()"></span></dd></div>
                    <div>
                        <dt class="text-xs text-body">{{ __('Selling price per piece') }}</dt>
                        <dd class="text-lg font-bold text-primary"><span x-text="unitPrice()"></span></dd>
                        @if ($inquiry->target_price_minor !== null)<dd class="text-xs text-body">{{ __('Customer target: :price', ['price' => $money($inquiry->target_price_minor)]) }}</dd>@endif
                    </div>
                </dl>
                <x-ui.button type="submit" size="sm" class="shrink-0">{{ __('Save costing') }}</x-ui.button>
            </div>
        </form>
    </section>
@endcan

@if ($costings->isNotEmpty() || ! auth()->user()->can('manufacturing.costing.manage'))
    <section class="card space-y-3 p-4 sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="heading-5">{{ __('Saved costings') }}</h2>
            @if ($latestCosting && $inquiry->isOpen())
                <a href="#quotation" class="inline-flex items-center gap-1 text-sm font-semibold text-primary hover:underline">{{ __('Write the quotation') }}<i class="ph ph-arrow-right"></i></a>
            @endif
        </div>
        @foreach ($costings as $costing)
            <details class="group rounded-md border border-border-default text-sm">
                <summary class="flex cursor-pointer flex-wrap items-center gap-x-5 gap-y-1 p-3">
                    <i class="ph ph-caret-right text-neutral-500 transition-transform group-open:rotate-90" aria-hidden="true"></i>
                    <span class="font-semibold text-title">{{ __('Version :version', ['version' => $costing->version]) }}</span>
                    @if ($loop->first)<x-ui.badge variant="success">{{ __('Latest') }}</x-ui.badge>@endif
                    <span class="text-body">{{ __('Cost :cost / pc', ['cost' => $money($costing->unit_cost_minor)]) }}</span>
                    <span class="text-body">{{ __('Margin :percent%', ['percent' => (float) $costing->margin_percent]) }}</span>
                    <span class="font-semibold text-title">{{ __('Price :price / pc', ['price' => $money($costing->unit_price_minor)]) }}</span>
                    <span class="ml-auto text-xs text-neutral-500">{{ $costing->author?->name ?? '—' }}, {{ $costing->created_at->local()->format('d M') }}</span>
                </summary>
                <div class="space-y-3 border-t border-border-soft p-3">
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[520px] border-collapse">
                            <thead>
                                <tr class="text-left text-xs text-neutral-500">
                                    <th scope="col" class="py-1 pr-3 font-semibold">{{ __('Category') }}</th>
                                    <th scope="col" class="py-1 pr-3 font-semibold">{{ __('Description') }}</th>
                                    <th scope="col" class="py-1 pr-3 text-right font-semibold">{{ __('Qty × unit cost') }}</th>
                                    <th scope="col" class="py-1 text-right font-semibold">{{ __('Amount') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border-soft">
                                @foreach ($costing->lines as $line)
                                    <tr>
                                        <td class="py-1.5 pr-3 text-title">{{ $categoryLabels[$line->category] ?? $line->category }}</td>
                                        <td class="py-1.5 pr-3 text-body">{{ $line->description ?: '—' }}</td>
                                        <td class="py-1.5 pr-3 text-right tabular-nums text-body">{{ (float) $line->qty }} × {{ $money($line->unit_cost_minor) }} {{ $line->basis === 'per_order' ? __('per order') : __('per piece') }}</td>
                                        <td class="py-1.5 text-right tabular-nums text-title">{{ $money($line->amount_minor) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr class="border-t border-border-default font-semibold text-title">
                                    <th scope="row" colspan="3" class="py-1.5 pr-3 text-left">{{ __('Total for :count pcs', ['count' => number_format($costing->quantity)]) }}</th>
                                    <td class="py-1.5 text-right tabular-nums">{{ $money($costing->total_cost_minor) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    @if ($costing->notes)<p class="whitespace-pre-line text-body">{{ $costing->notes }}</p>@endif
                </div>
            </details>
        @endforeach
        @if ($costings->isEmpty())
            <p class="text-sm text-body">{{ __('No costing was saved yet.') }}</p>
        @endif
    </section>
@endif
