@php
    $money = fn (?int $minor) => $minor === null ? '—' : \App\Modules\Commerce\Services\OrderMoney::decimal($minor, $precision).' '.$inquiry->currency;
    $kindLabels = ['design' => __('Design'), 'logo' => __('Logo'), 'reference' => __('Reference'), 'tech_pack' => __('Tech pack')];
    $categoryLabels = ['fabric' => __('Fabric'), 'trims' => __('Trims & accessories'), 'print' => __('Printing'), 'embroidery' => __('Embroidery'), 'making' => __('Cutting & making (CM)'), 'wash' => __('Washing / finishing'), 'packaging' => __('Packaging'), 'freight' => __('Freight'), 'overhead' => __('Overhead'), 'other' => __('Other')];
    $sizes = collect($inquiry->size_breakdown)->pluck('size')->unique()->values();
    $byColor = collect($inquiry->size_breakdown)->groupBy('color');
    $quotationStatusVariant = ['draft' => 'neutral', 'sent' => 'info', 'accepted' => 'success', 'rejected' => 'error', 'revision_requested' => 'warning', 'superseded' => 'neutral'];
    $costingLines = old('lines', $latestCosting?->lines->map(fn ($line) => ['category' => $line->category, 'description' => $line->description, 'basis' => $line->basis, 'qty' => (string) (float) $line->qty, 'unit_cost' => \App\Modules\Commerce\Services\OrderMoney::decimal($line->unit_cost_minor, $precision)])->all() ?? []);
    $quotationItems = old('items', $suggestedItems);
@endphp
<x-layouts.user :title="$inquiry->number">
    <div class="space-y-6">
        <header class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
            <div class="min-w-0">
                <a href="{{ route('user.manufacturing.inquiries.index') }}" class="text-sm text-primary hover:underline">← {{ __('Inquiries') }}</a>
                <div class="mt-1 flex flex-wrap items-center gap-3">
                    <h1 class="heading-3 text-title font-bold">{{ $inquiry->number }}</h1>
                    @include('manufacturing::user.partials-status-badge', ['status' => $inquiry->status, 'label' => $statusLabel])
                </div>
                <p class="mt-1 text-sm text-body">
                    {{ $inquiry->product_name }} · {{ number_format($inquiry->total_qty) }} {{ __('pcs') }}
                    · {{ __('Received :date', ['date' => $inquiry->created_at->format('d M Y, H:i')]) }}
                </p>
            </div>
            <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap">
                @if ($merchandisers->isNotEmpty())
                    <form method="POST" action="{{ route('user.manufacturing.inquiries.assign', $inquiry) }}" class="flex gap-2">
                        @csrf
                        @method('PUT')
                        <select name="assigned_to" class="form-input h-9 text-sm" aria-label="{{ __('Merchandiser') }}">
                            <option value="">{{ __('Unassigned') }}</option>
                            @foreach ($merchandisers as $member)
                                <option value="{{ $member->id }}" @selected($inquiry->assigned_to === $member->id)>{{ $member->name }}</option>
                            @endforeach
                        </select>
                        <x-ui.button type="submit" size="sm" variant="outline">{{ __('Assign') }}</x-ui.button>
                    </form>
                @else
                    <p class="text-sm text-body">{{ __('Merchandiser: :name', ['name' => $inquiry->assignee?->name ?? __('Unassigned')]) }}</p>
                @endif
                @can('manufacturing.inquiries.manage')
                    @if ($staffStatuses !== [])
                        <form method="POST" action="{{ route('user.manufacturing.inquiries.status', $inquiry) }}" class="flex gap-2">
                            @csrf
                            @method('PUT')
                            <select name="status" class="form-input h-9 text-sm" aria-label="{{ __('Move to') }}">
                                @foreach ($staffStatuses as $option)
                                    <option value="{{ $option }}">{{ __('Move to: :status', ['status' => str_replace('_', ' ', $option)]) }}</option>
                                @endforeach
                            </select>
                            <x-ui.button type="submit" size="sm" variant="outline">{{ __('Update') }}</x-ui.button>
                        </form>
                    @endif
                @endcan
            </div>
        </header>

        @if ($errors->any())
            <div class="card border-error p-4 text-sm text-error">
                <ul class="list-disc pl-5 space-y-1">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="grid gap-6 xl:grid-cols-3">
            <div class="space-y-6 xl:col-span-2">
                <section class="card p-4 sm:p-5 space-y-4">
                    <h2 class="heading-5">{{ __('Specification') }}</h2>
                    <dl class="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                        <div><dt class="text-xs uppercase tracking-wider text-neutral-500">{{ __('Customer') }}</dt><dd class="text-title">{{ $inquiry->contact?->name ?? __('Customer') }} · {{ $inquiry->contact?->phone ?? $inquiry->customer?->verified_phone }}</dd></div>
                        <div><dt class="text-xs uppercase tracking-wider text-neutral-500">{{ __('Product') }}</dt><dd class="text-title">{{ $inquiry->product_name }}</dd></div>
                        <div><dt class="text-xs uppercase tracking-wider text-neutral-500">{{ __('Fabric') }}</dt><dd class="text-title">{{ $inquiry->fabric ?: '—' }}</dd></div>
                        <div><dt class="text-xs uppercase tracking-wider text-neutral-500">{{ __('GSM') }}</dt><dd class="text-title">{{ $inquiry->gsm ?: '—' }}</dd></div>
                        <div><dt class="text-xs uppercase tracking-wider text-neutral-500">{{ __('Target price / pc') }}</dt><dd class="text-title">{{ $money($inquiry->target_price_minor) }}</dd></div>
                        <div><dt class="text-xs uppercase tracking-wider text-neutral-500">{{ __('Required by') }}</dt><dd class="text-title">{{ $inquiry->required_by?->format('d M Y') ?? '—' }}</dd></div>
                        <div class="sm:col-span-2"><dt class="text-xs uppercase tracking-wider text-neutral-500">{{ __('Delivery') }}</dt><dd class="text-title whitespace-pre-line">{{ $inquiry->delivery_destination ?: '—' }}</dd></div>
                        @if ($inquiry->notes)
                            <div class="sm:col-span-2"><dt class="text-xs uppercase tracking-wider text-neutral-500">{{ __('Notes') }}</dt><dd class="text-title whitespace-pre-line">{{ $inquiry->notes }}</dd></div>
                        @endif
                    </dl>

                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[420px] text-sm border-collapse">
                            <thead>
                                <tr class="border-b border-border-soft text-xs font-semibold uppercase tracking-wider text-neutral-600">
                                    <th class="py-2 px-3 text-left">{{ __('Colour') }}</th>
                                    @foreach ($sizes as $size)
                                        <th class="py-2 px-3 text-right">{{ $size }}</th>
                                    @endforeach
                                    <th class="py-2 px-3 text-right">{{ __('Total') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border-soft">
                                @foreach ($byColor as $color => $rows)
                                    <tr>
                                        <td class="py-2 px-3 text-title">{{ $color }}</td>
                                        @foreach ($sizes as $size)
                                            <td class="py-2 px-3 text-right">{{ $rows->firstWhere('size', $size)['qty'] ?? '—' }}</td>
                                        @endforeach
                                        <td class="py-2 px-3 text-right font-semibold">{{ number_format($rows->sum('qty')) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @if (! empty($inquiry->customization))
                        <div>
                            <h3 class="text-xs font-semibold uppercase tracking-wider text-neutral-500">{{ __('Customisation') }}</h3>
                            <ul class="mt-2 space-y-1 text-sm">
                                @foreach ($inquiry->customization as $item)
                                    <li><span class="font-semibold text-title">{{ ucwords(str_replace('_', ' ', $item['type'] ?? '')) }}</span>@if (! empty($item['placement'])) · {{ $item['placement'] }}@endif @if (! empty($item['notes']))<span class="text-body"> — {{ $item['notes'] }}</span>@endif</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </section>

                @if ($canSeeCosting)
                    <section class="card p-4 sm:p-5 space-y-4" id="costing">
                        <div class="flex items-center gap-2">
                            <i class="ph ph-lock-key text-lg text-primary"></i>
                            <h2 class="heading-5">{{ __('Internal costing') }}</h2>
                            <span class="text-xs text-body">{{ __('Confidential. Never shown to the customer.') }}</span>
                        </div>

                        @if ($costings->isNotEmpty())
                            <div class="overflow-x-auto">
                                <table class="w-full min-w-[560px] text-sm border-collapse">
                                    <thead>
                                        <tr class="border-b border-border-soft text-xs font-semibold uppercase tracking-wider text-neutral-600">
                                            <th class="py-2 px-3 text-left">{{ __('Version') }}</th>
                                            <th class="py-2 px-3 text-right">{{ __('Total cost') }}</th>
                                            <th class="py-2 px-3 text-right">{{ __('Cost / pc') }}</th>
                                            <th class="py-2 px-3 text-right">{{ __('Margin') }}</th>
                                            <th class="py-2 px-3 text-right">{{ __('Price / pc') }}</th>
                                            <th class="py-2 px-3 text-left">{{ __('By') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-border-soft">
                                        @foreach ($costings as $costing)
                                            <tr>
                                                <td class="py-2 px-3">v{{ $costing->version }} · {{ number_format($costing->quantity) }} {{ __('pcs') }}</td>
                                                <td class="py-2 px-3 text-right">{{ $money($costing->total_cost_minor) }}</td>
                                                <td class="py-2 px-3 text-right">{{ $money($costing->unit_cost_minor) }}</td>
                                                <td class="py-2 px-3 text-right">{{ $costing->margin_percent }}%</td>
                                                <td class="py-2 px-3 text-right font-semibold">{{ $money($costing->unit_price_minor) }}</td>
                                                <td class="py-2 px-3 text-body">{{ $costing->author?->name ?? '—' }} · {{ $costing->created_at->format('d M') }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif

                        @can('manufacturing.costing.manage')
                            <form method="POST" action="{{ route('user.manufacturing.inquiries.costings.store', $inquiry) }}" class="space-y-3" x-data="mfgCostingEditor()"
                                data-lines="{{ json_encode(array_values($costingLines)) }}"
                                data-quantity="{{ old('quantity', $latestCosting?->quantity ?? $inquiry->total_qty) }}"
                                data-margin="{{ old('margin_percent', $latestCosting?->margin_percent ?? \App\Modules\Manufacturing\Models\ManufacturingSetting::forWorkspace($inquiry->workspace_id)->default_margin_percent) }}">
                                @csrf
                                <div class="grid gap-3 sm:grid-cols-3">
                                    <label class="text-sm">
                                        <span class="block text-xs font-semibold text-neutral-600">{{ __('Quantity (pcs)') }}</span>
                                        <input type="number" min="1" name="quantity" x-model.number="quantity" class="form-input w-full" required>
                                    </label>
                                    <label class="text-sm">
                                        <span class="block text-xs font-semibold text-neutral-600">{{ __('Margin %') }}</span>
                                        <input type="number" min="0" max="500" step="0.01" name="margin_percent" x-model="margin" class="form-input w-full" required>
                                    </label>
                                    <div class="text-sm">
                                        <span class="block text-xs font-semibold text-neutral-600">{{ __('Estimate') }}</span>
                                        <p class="pt-2 text-title"><span x-text="unitCost()"></span> → <strong x-text="unitPrice()"></strong> {{ $inquiry->currency }} / {{ __('pc') }}</p>
                                    </div>
                                </div>

                                <div class="space-y-2">
                                    <template x-for="(line, index) in lines" :key="line.key">
                                        <div class="grid grid-cols-2 gap-2 rounded-xl border border-border-soft p-3 md:grid-cols-12 md:items-end md:border-0 md:p-0">
                                            <label class="col-span-2 md:col-span-2 text-xs">
                                                <span class="md:sr-only">{{ __('Category') }}</span>
                                                <select class="form-input w-full text-sm" :name="`lines[${index}][category]`" x-model="line.category">
                                                    @foreach ($categoryLabels as $value => $label)
                                                        <option value="{{ $value }}">{{ $label }}</option>
                                                    @endforeach
                                                </select>
                                            </label>
                                            <label class="col-span-2 md:col-span-4 text-xs">
                                                <span class="md:sr-only">{{ __('Description') }}</span>
                                                <input type="text" maxlength="255" class="form-input w-full text-sm" :name="`lines[${index}][description]`" x-model="line.description" placeholder="{{ __('e.g. 0.22 kg combed cotton per piece') }}">
                                            </label>
                                            <label class="text-xs md:col-span-2">
                                                <span class="md:sr-only">{{ __('Basis') }}</span>
                                                <select class="form-input w-full text-sm" :name="`lines[${index}][basis]`" x-model="line.basis">
                                                    <option value="per_piece">{{ __('Per piece') }}</option>
                                                    <option value="per_order">{{ __('Per order') }}</option>
                                                </select>
                                            </label>
                                            <label class="text-xs md:col-span-1">
                                                <span class="md:sr-only">{{ __('Qty') }}</span>
                                                <input type="number" min="0" step="0.001" class="form-input w-full text-sm" :name="`lines[${index}][qty]`" x-model="line.qty" aria-label="{{ __('Consumption') }}" required>
                                            </label>
                                            <label class="text-xs md:col-span-1">
                                                <span class="md:sr-only">{{ __('Unit cost') }}</span>
                                                <input type="number" min="0" step="0.0001" class="form-input w-full text-sm" :name="`lines[${index}][unit_cost]`" x-model="line.unit_cost" aria-label="{{ __('Unit cost') }}" required>
                                            </label>
                                            <p class="text-right text-sm text-title md:col-span-1 md:pb-2" x-text="lineTotal(line)"></p>
                                            <button type="button" class="text-right text-error md:col-span-1 md:pb-2" @click="remove(index)" aria-label="{{ __('Remove line') }}"><i class="ph ph-trash"></i></button>
                                        </div>
                                    </template>
                                </div>
                                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                    <x-ui.button type="button" size="sm" variant="outline" @click="add()">
                                        <i class="ph ph-plus text-base"></i>
                                        <span>{{ __('Add cost line') }}</span>
                                    </x-ui.button>
                                    <p class="text-sm text-title">{{ __('Total cost') }}: <strong x-text="total()"></strong> {{ $inquiry->currency }}</p>
                                </div>
                                <textarea name="notes" rows="2" maxlength="2000" class="form-input w-full text-sm" placeholder="{{ __('Internal notes (supplier quotes, assumptions)') }}">{{ old('notes') }}</textarea>
                                <x-ui.button type="submit" size="sm">{{ __('Save costing as new version') }}</x-ui.button>
                            </form>
                        @endcan
                    </section>
                @endif

                <section class="card p-4 sm:p-5 space-y-4" id="quotation">
                    <h2 class="heading-5">{{ __('Quotations') }}</h2>
                    @foreach ($inquiry->quotations->where('status', '!=', 'draft') as $quotation)
                        <div class="rounded-xl border border-border-soft p-3 text-sm">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="font-semibold text-title">{{ $quotation->number }} · v{{ $quotation->version }}</p>
                                <div class="flex items-center gap-2">
                                    <x-ui.badge :variant="$quotationStatusVariant[$quotation->status] ?? 'neutral'">{{ __(ucfirst(str_replace('_', ' ', $quotation->status))) }}</x-ui.badge>
                                    <a class="text-primary hover:underline" href="{{ route('user.manufacturing.inquiries.quotations.pdf', [$inquiry, $quotation]) }}" target="_blank" rel="noopener">{{ __('PDF') }}</a>
                                </div>
                            </div>
                            <p class="mt-1 text-body">{{ __('Total :total · valid until :date', ['total' => $money($quotation->total_minor), 'date' => $quotation->valid_until?->format('d M Y') ?? '—']) }}</p>
                            @if ($quotation->customer_note)
                                <p class="mt-2 rounded-lg bg-neutral-50 p-2 text-title"><span class="font-semibold">{{ __('Customer:') }}</span> {{ $quotation->customer_note }}</p>
                            @endif
                        </div>
                    @endforeach

                    @can('manufacturing.quotations.manage')
                        @if ($inquiry->isOpen() || $inquiry->status === 'rejected')
                            <form method="POST" action="{{ $draft ? route('user.manufacturing.inquiries.quotations.update', [$inquiry, $draft]) : route('user.manufacturing.inquiries.quotations.store', $inquiry) }}" class="space-y-3" x-data="mfgQuotationEditor()"
                                data-items="{{ json_encode(array_values($quotationItems)) }}"
                                data-discount="{{ old('discount', $draft ? \App\Modules\Commerce\Services\OrderMoney::decimal($draft->discount_minor, $precision) : '') }}">
                                @csrf
                                @if ($draft) @method('PUT') @endif
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <h3 class="text-sm font-semibold text-title">{{ $draft ? __('Draft :number', ['number' => $draft->number]) : __('New quotation') }}</h3>
                                    @if ($canSeeCosting && $latestCosting)
                                        <input type="hidden" name="costing_id" value="{{ $latestCosting->id }}">
                                        <button type="button" class="text-xs text-primary hover:underline" @click="applyPrice('{{ \App\Modules\Commerce\Services\OrderMoney::decimal($latestCosting->unit_price_minor, $precision) }}')">{{ __('Use costing v:version price', ['version' => $latestCosting->version]) }}</button>
                                    @endif
                                </div>
                                <template x-for="(item, index) in items" :key="item.key">
                                    <div class="grid grid-cols-2 gap-2 rounded-xl border border-border-soft p-3 md:grid-cols-12 md:items-end md:border-0 md:p-0">
                                        <input type="text" maxlength="255" class="col-span-2 form-input w-full text-sm md:col-span-6" :name="`items[${index}][description]`" x-model="item.description" aria-label="{{ __('Description') }}" required>
                                        <input type="number" min="1" class="form-input w-full text-sm md:col-span-2" :name="`items[${index}][quantity]`" x-model="item.quantity" aria-label="{{ __('Quantity') }}" required>
                                        <input type="number" min="0" step="0.01" class="form-input w-full text-sm md:col-span-2" :name="`items[${index}][unit_price]`" x-model="item.unit_price" aria-label="{{ __('Unit price') }}" required>
                                        <p class="text-right text-sm text-title md:col-span-1 md:pb-2" x-text="lineTotal(item)"></p>
                                        <button type="button" class="text-right text-error md:col-span-1 md:pb-2" @click="remove(index)" aria-label="{{ __('Remove line') }}"><i class="ph ph-trash"></i></button>
                                    </div>
                                </template>
                                <x-ui.button type="button" size="sm" variant="outline" @click="add()">
                                    <i class="ph ph-plus text-base"></i>
                                    <span>{{ __('Add line') }}</span>
                                </x-ui.button>
                                <div class="grid gap-3 sm:grid-cols-3">
                                    <label class="text-sm">
                                        <span class="block text-xs font-semibold text-neutral-600">{{ __('Discount') }}</span>
                                        <input type="number" min="0" step="0.01" name="discount" x-model="discount" class="form-input w-full">
                                    </label>
                                    <label class="text-sm">
                                        <span class="block text-xs font-semibold text-neutral-600">{{ __('Valid until') }}</span>
                                        <input type="date" name="valid_until" value="{{ old('valid_until', $draft?->valid_until?->toDateString() ?? now()->addDays(\App\Modules\Manufacturing\Models\ManufacturingSetting::forWorkspace($inquiry->workspace_id)->quotation_valid_days)->toDateString()) }}" class="form-input w-full" required>
                                    </label>
                                    <label class="text-sm">
                                        <span class="block text-xs font-semibold text-neutral-600">{{ __('Lead time (days)') }}</span>
                                        <input type="number" min="1" max="730" name="lead_time_days" value="{{ old('lead_time_days', $draft?->lead_time_days) }}" class="form-input w-full">
                                    </label>
                                </div>
                                <textarea name="terms" rows="3" maxlength="5000" class="form-input w-full text-sm" placeholder="{{ __('Terms: payment schedule, sampling, delivery (shown to the customer)') }}">{{ old('terms', $draft?->terms) }}</textarea>
                                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                    <p class="text-sm text-title">{{ __('Subtotal') }} <span x-text="subtotal()"></span> · {{ __('Total') }} <strong x-text="total()"></strong> {{ $inquiry->currency }}</p>
                                    <x-ui.button type="submit" size="sm" variant="outline">{{ $draft ? __('Update draft') : __('Save draft') }}</x-ui.button>
                                </div>
                            </form>
                            @if ($draft)
                                <div class="flex flex-wrap items-center gap-2">
                                    <a class="text-sm text-primary hover:underline" href="{{ route('user.manufacturing.inquiries.quotations.pdf', [$inquiry, $draft]) }}" target="_blank" rel="noopener">{{ __('Preview PDF') }}</a>
                                    <form method="POST" action="{{ route('user.manufacturing.inquiries.quotations.send', [$inquiry, $draft]) }}">
                                        @csrf
                                        <x-ui.button type="submit" size="sm">
                                            <i class="ph ph-paper-plane-tilt text-base"></i>
                                            <span>{{ __('Send :number to customer', ['number' => $draft->number]) }}</span>
                                        </x-ui.button>
                                    </form>
                                </div>
                            @endif
                        @endif
                    @endcan
                </section>

                @include('manufacturing::user.inquiries.partials-workflow')
            </div>

            <aside class="space-y-6">
                <section class="card p-4 sm:p-5 space-y-3">
                    <h2 class="heading-5">{{ __('Files') }}</h2>
                    <ul class="divide-y divide-border-soft text-sm">
                        @forelse ($inquiry->files as $file)
                            <li class="flex items-center justify-between gap-2 py-2">
                                <a href="{{ route('user.manufacturing.inquiries.files.show', [$inquiry, $file->id]) }}" class="min-w-0 truncate text-primary hover:underline">
                                    <span class="text-xs uppercase text-neutral-500">{{ $kindLabels[$file->kind] ?? $file->kind }}</span>
                                    {{ $file->original_name }}
                                </a>
                                @can('manufacturing.inquiries.manage')
                                    <form method="POST" action="{{ route('user.manufacturing.inquiries.files.destroy', [$inquiry, $file->id]) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="text-error" aria-label="{{ __('Remove file') }}"><i class="ph ph-trash"></i></button>
                                    </form>
                                @endcan
                            </li>
                        @empty
                            <li class="py-3 text-body">{{ __('No files yet.') }}</li>
                        @endforelse
                    </ul>
                    @can('manufacturing.inquiries.manage')
                        <form method="POST" action="{{ route('user.manufacturing.inquiries.files.store', $inquiry) }}" enctype="multipart/form-data" class="space-y-2">
                            @csrf
                            <select name="kind" class="form-input w-full text-sm" aria-label="{{ __('File type') }}">
                                @foreach ($kindLabels as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <input type="file" name="files[]" multiple class="form-input w-full text-sm" aria-label="{{ __('Files') }}" required>
                            <x-ui.button type="submit" size="sm" variant="outline">{{ __('Upload') }}</x-ui.button>
                        </form>
                    @endcan
                </section>

                <section class="card p-4 sm:p-5 space-y-3">
                    <h2 class="heading-5">{{ __('Timeline') }}</h2>
                    <ol class="space-y-3 text-sm">
                        @foreach ($inquiry->events as $event)
                            <li class="flex gap-3">
                                <i class="ph {{ $event->visibility === 'internal' ? 'ph-lock-simple text-neutral-400' : 'ph-circle text-primary' }} mt-0.5"></i>
                                <div>
                                    <p class="text-title">{{ $event->label }}</p>
                                    <p class="text-xs text-body">{{ $event->created_at->format('d M Y, H:i') }}@if ($event->visibility === 'internal') · {{ __('internal') }}@endif @if (! empty($event->meta['note'])) · {{ $event->meta['note'] }}@endif</p>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                </section>
            </aside>
        </div>
    </div>
</x-layouts.user>
