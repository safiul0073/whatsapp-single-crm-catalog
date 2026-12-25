@php
    $sentQuotations = $inquiry->quotations->where('status', '!=', 'draft');
    $canQuote = auth()->user()->can('manufacturing.quotations.manage') && ($inquiry->isOpen() || $inquiry->status === 'rejected');
    // Nothing to write while the customer still has a live quotation in hand.
    $quoteFolded = ! $draft && $quotationItems === $suggestedItems && $sentQuotations->contains(fn ($quotation): bool => $quotation->status === 'accepted' || $quotation->awaitsCustomer());
@endphp
<div class="scroll-mt-20 space-y-6" id="quotation">
    @if ($canQuote && $draft)
        <section class="flex flex-col gap-3 rounded-md border border-primary/30 bg-primary/5 p-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="text-sm font-semibold text-title">{{ __('Draft :number is ready to send', ['number' => $draft->number]) }} · {{ $money($draft->total_minor) }}</p>
                <p class="text-sm text-body">{{ __('This sends the last saved draft. Save your changes below first.') }}</p>
            </div>
            <div class="flex shrink-0 flex-wrap items-center gap-2">
                <x-ui.button size="sm" variant="outline" href="{{ route('user.manufacturing.inquiries.quotations.pdf', [$inquiry, $draft]) }}" target="_blank" rel="noopener">{{ __('Preview PDF') }}</x-ui.button>
                    <form method="POST" action="{{ route('user.manufacturing.inquiries.quotations.send', [$inquiry, $draft]) }}">
                        @csrf
                        <x-ui.button type="submit" size="sm">
                            <i class="ph ph-paper-plane-tilt text-base"></i>
                            <span>{{ __('Send to customer') }}</span>
                        </x-ui.button>
                    </form>
            </div>
        </section>
    @endif

    @if ($sentQuotations->isNotEmpty() || ! $canQuote)
        <section class="card space-y-3 p-4 sm:p-6">
            <h2 class="heading-5">{{ __('Sent quotations') }}</h2>
    @foreach ($sentQuotations as $quotation)
        @php $expired = $quotation->status === 'sent' && $quotation->isExpired(); @endphp
        <details class="group rounded-md border border-border-default text-sm" @if ($loop->first) open @endif>
            <summary class="flex cursor-pointer flex-wrap items-center gap-x-3 gap-y-1 p-3">
                <i class="ph ph-caret-right text-neutral-500 transition-transform group-open:rotate-90" aria-hidden="true"></i>
                <span class="font-semibold text-title">{{ $quotation->number }}</span>
                <span class="text-xs text-body">{{ __('Version :version', ['version' => $quotation->version]) }}</span>
                <x-ui.badge :variant="$expired ? 'error' : ($quotationStatusVariant[$quotation->status] ?? 'neutral')">{{ $expired ? __('Expired') : __(ucfirst(str_replace('_', ' ', $quotation->status))) }}</x-ui.badge>
                <span class="ml-auto font-bold text-title">{{ $money($quotation->total_minor) }}</span>
            </summary>
            <div class="space-y-3 border-t border-border-soft p-3">
                @if ($quotation->customer_note)
                    <p class="rounded-md border border-warning/30 bg-warning/10 p-3 text-title"><span class="font-semibold">{{ __('Customer:') }}</span> {{ $quotation->customer_note }}</p>
                @endif
                <ul class="divide-y divide-border-soft">
                    @foreach ($quotation->items as $item)
                        <li class="flex flex-wrap items-baseline justify-between gap-x-4 py-1.5">
                            <span class="text-title">{{ $item['description'] }} <span class="text-body">· {{ number_format((int) $item['quantity']) }} × {{ $money((int) $item['unit_price_minor']) }}</span></span>
                            <span class="tabular-nums text-title">{{ $money((int) $item['line_total_minor']) }}</span>
                        </li>
                    @endforeach
                    @if ($quotation->discount_minor > 0)
                        <li class="flex justify-between gap-4 py-1.5 text-body"><span>{{ __('Discount') }}</span><span class="tabular-nums">−{{ $money($quotation->discount_minor) }}</span></li>
                    @endif
                </ul>
                <p class="text-xs text-body">
                    {{ __('Valid until :date', ['date' => $quotation->valid_until?->format('d M Y') ?? '—']) }}
                    @if ($quotation->lead_time_days) · {{ trans_choice('Lead time :count day|Lead time :count days', $quotation->lead_time_days) }}@endif
                    @if ($quotation->sent_at) · {{ __('Sent :date', ['date' => $quotation->sent_at->local()->format('d M Y, H:i')]) }}@endif
                    @if ($quotation->responded_at) · {{ __('Answered :date', ['date' => $quotation->responded_at->local()->format('d M Y, H:i')]) }}@endif
                </p>
                @if ($quotation->terms)<p class="whitespace-pre-line text-xs text-body">{{ $quotation->terms }}</p>@endif
                <a class="inline-flex items-center gap-1 text-primary hover:underline" href="{{ route('user.manufacturing.inquiries.quotations.pdf', [$inquiry, $quotation]) }}" target="_blank" rel="noopener"><i class="ph ph-file-pdf"></i>{{ __('Open PDF') }}</a>
            </div>
        </details>
    @endforeach
            @if ($sentQuotations->isEmpty())
                <p class="text-sm text-body">{{ __('No quotation was sent.') }}</p>
            @endif
        </section>
    @endif

    @if ($canQuote)
        <details class="card group p-4 sm:p-6" @if (! $quoteFolded) open @endif>
            <summary class="flex cursor-pointer items-center gap-3">
                <div class="min-w-0 flex-1">
                    <h2 class="heading-5">{{ $draft ? __('Edit draft :number', ['number' => $draft->number]) : ($sentQuotations->isEmpty() ? __('New quotation') : __('Write a new version')) }}</h2>
                    <p class="mt-1 text-sm text-body">{{ __('This is the price the customer will see.') }}</p>
                </div>
                <i class="ph ph-caret-down text-lg text-neutral-500 transition-transform group-open:rotate-180" aria-hidden="true"></i>
            </summary>
            <form method="POST" action="{{ $draft ? route('user.manufacturing.inquiries.quotations.update', [$inquiry, $draft]) : route('user.manufacturing.inquiries.quotations.store', $inquiry) }}" class="mt-5" x-data="mfgQuotationEditor()"
                data-items="{{ json_encode(array_values($quotationItems)) }}"
                data-discount="{{ old('discount', $draft ? \App\Modules\Commerce\Services\OrderMoney::decimal($draft->discount_minor, $precision) : '') }}">
                @csrf
                @if ($draft) @method('PUT') @endif
                <div class="space-y-3 border-t border-border-soft pt-5">
                    @include('manufacturing::user.inquiries.partials-step', ['number' => 1, 'title' => __('What are you offering, and at what price?')])
                    <div class="space-y-3 sm:pl-9">
                        @if ($canSeeCosting && $latestCosting)
                            <input type="hidden" name="costing_id" value="{{ $latestCosting->id }}">
                            <button type="button" class="inline-flex cursor-pointer items-center gap-2 rounded-md bg-primary/5 px-3 py-2 text-sm font-semibold text-primary hover:bg-primary/10" @click="applyPrice('{{ \App\Modules\Commerce\Services\OrderMoney::decimal($latestCosting->unit_price_minor, $precision) }}')"><i class="ph ph-calculator text-base" aria-hidden="true"></i>{{ __('Use the costing price: :price per piece', ['price' => $money($latestCosting->unit_price_minor)]) }}</button>
                        @endif
                        <div class="hidden gap-2 text-xs font-semibold text-neutral-600 md:grid md:grid-cols-[minmax(0,1fr)_7rem_8rem_6rem_1.5rem]" aria-hidden="true">
                            <span>{{ __('Description') }}</span><span>{{ __('Quantity') }}</span><span>{{ __('Unit price') }} ({{ $inquiry->currency }})</span><span class="text-right">{{ __('Total') }}</span><span></span>
                        </div>
                        <template x-for="(item, index) in items" :key="item.key">
                            <div class="grid grid-cols-2 gap-2 rounded-md border border-border-default p-3 md:items-center md:border-0 md:p-0 md:grid-cols-[minmax(0,1fr)_7rem_8rem_6rem_1.5rem]">
                                <label class="col-span-2 text-xs md:col-span-1">
                                    <span class="font-semibold text-neutral-600 md:sr-only">{{ __('Description') }}</span>
                                    <input type="text" maxlength="255" class="form-input form-input-sm" :name="`items[${index}][description]`" x-model="item.description" required>
                                </label>
                                <label class="text-xs">
                                    <span class="font-semibold text-neutral-600 md:sr-only">{{ __('Quantity') }}</span>
                                    <input type="number" min="1" class="form-input form-input-sm" :name="`items[${index}][quantity]`" x-model="item.quantity" required>
                                </label>
                                <label class="text-xs">
                                    <span class="font-semibold text-neutral-600 md:sr-only">{{ __('Unit price') }}</span>
                                    <input type="number" min="0" step="0.01" class="form-input form-input-sm" :name="`items[${index}][unit_price]`" x-model="item.unit_price" placeholder="0.00" required>
                                </label>
                                <div class="col-span-2 flex items-center justify-between gap-2 md:contents">
                                    <p class="text-right text-sm font-semibold tabular-nums text-title" x-text="lineTotal(item)"></p>
                                    <button type="button" class="cursor-pointer text-right text-neutral-400 hover:text-error disabled:invisible" :disabled="items.length === 1" @click="remove(index)" aria-label="{{ __('Remove line') }}"><i class="ph ph-trash text-base"></i></button>
                                </div>
                            </div>
                        </template>
                        <x-ui.button type="button" size="sm" variant="outline" @click="add()"><i class="ph ph-plus text-base"></i><span>{{ __('Add line') }}</span></x-ui.button>
                    </div>
                </div>

                <div class="mt-6 space-y-3 border-t border-border-soft pt-5">
                    @include('manufacturing::user.inquiries.partials-step', ['number' => 2, 'title' => __('Dates and discount')])
                <div class="grid gap-3 sm:grid-cols-3 sm:pl-9">
                    <label class="text-sm">
                        <span class="block text-xs font-semibold text-neutral-600">{{ __('Discount') }}</span>
                        <input type="number" min="0" step="0.01" name="discount" x-model="discount" class="form-input form-input-sm mt-1">
                    </label>
                    <label class="text-sm">
                        <span class="block text-xs font-semibold text-neutral-600">{{ __('Valid until') }}</span>
                        <input type="date" name="valid_until" value="{{ old('valid_until', $draft?->valid_until?->toDateString() ?? now()->addDays(\App\Modules\Manufacturing\Models\ManufacturingSetting::forWorkspace($inquiry->workspace_id)->quotation_valid_days)->toDateString()) }}" class="form-input form-input-sm mt-1" required>
                    </label>
                    <label class="text-sm">
                        <span class="block text-xs font-semibold text-neutral-600">{{ __('Lead time (days)') }}</span>
                        <input type="number" min="1" max="730" name="lead_time_days" value="{{ old('lead_time_days', $draft?->lead_time_days) }}" class="form-input form-input-sm mt-1">
                    </label>
                </div>
                </div>

                <div class="mt-6 space-y-3 border-t border-border-soft pt-5">
                    @include('manufacturing::user.inquiries.partials-step', ['number' => 3, 'title' => __('Terms'), 'hint' => __('Payment schedule, sampling and delivery. The customer sees this.')])
                    <div class="sm:pl-9">
                        <textarea name="terms" rows="3" maxlength="5000" class="form-input form-input-sm" aria-label="{{ __('Terms') }}">{{ old('terms', $draft?->terms) }}</textarea>
                    </div>
                </div>

                <div class="-mx-6 -mb-6 mt-6 flex items-center justify-between gap-4 rounded-b-md border-t border-border-default bg-neutral-0 px-6 py-4 sm:sticky sm:bottom-0 sm:z-10">
                    <dl class="flex flex-wrap gap-x-6 gap-y-2" aria-live="polite">
                        <div x-show="subtotal() !== total()"><dt class="text-xs text-body">{{ __('Subtotal') }}</dt><dd class="text-lg font-bold text-title" x-text="subtotal()"></dd></div>
                        <div><dt class="text-xs text-body">{{ __('Total') }}</dt><dd class="text-lg font-bold text-primary"><span x-text="total()"></span> {{ $inquiry->currency }}</dd></div>
                    </dl>
                    <x-ui.button type="submit" size="sm" class="shrink-0">{{ $draft ? __('Update draft') : __('Save draft') }}</x-ui.button>
                </div>
            </form>
        </details>
    @endif
</div>
