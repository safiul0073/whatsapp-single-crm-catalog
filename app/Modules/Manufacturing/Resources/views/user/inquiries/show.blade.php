@php
    $money = fn (?int $minor) => $minor === null ? '—' : \App\Modules\Commerce\Services\OrderMoney::decimal($minor, $precision).' '.$inquiry->currency;
    $kindLabels = ['design' => __('Design'), 'logo' => __('Logo'), 'reference' => __('Reference'), 'tech_pack' => __('Tech pack')];
    $categoryLabels = ['fabric' => __('Fabric'), 'trims' => __('Trims & accessories'), 'print' => __('Printing'), 'embroidery' => __('Embroidery'), 'making' => __('Cutting & making (CM)'), 'wash' => __('Washing / finishing'), 'packaging' => __('Packaging'), 'freight' => __('Freight'), 'overhead' => __('Overhead'), 'other' => __('Other')];
    $sizes = collect($inquiry->size_breakdown)->pluck('size')->unique()->values();
    $byColor = collect($inquiry->size_breakdown)->groupBy('color');
    $quotationStatusVariant = ['draft' => 'neutral', 'sent' => 'info', 'accepted' => 'success', 'rejected' => 'error', 'revision_requested' => 'warning', 'superseded' => 'neutral'];
    $savedLines = $latestCosting?->lines->map(fn ($line) => ['category' => $line->category, 'description' => $line->description, 'basis' => $line->basis, 'qty' => (string) (float) $line->qty, 'unit_cost' => \App\Modules\Commerce\Services\OrderMoney::decimal($line->unit_cost_minor, $precision)])->all() ?? [];
    if ($fabricLine) {
        $fabricAt = collect($savedLines)->search(fn (array $line): bool => $line['category'] === 'fabric');
        $savedLines = $fabricAt === false ? [$fabricLine, ...$savedLines] : array_replace($savedLines, [$fabricAt => $fabricLine]);
    }
    $costingLines = old('lines', $savedLines);
    $quotationItems = old('items', $suggestedItems);
    $latestQuotation = $inquiry->quotations->first();
    $tabs = array_filter([
        'request' => ['icon' => 'ph-clipboard-text', 'label' => __('Request'), 'state' => number_format($inquiry->total_qty).' '.__('pcs'), 'done' => false],
        'fabric' => ['icon' => 'ph-scissors', 'label' => __('Fabric'), 'state' => ! $fabricResult['ready'] ? __('Needs details') : number_format($fabricResult['buy'], 1).' '.$fabricPlan->unit.($fabricPlan->exists ? '' : ' · '.__('estimate')), 'done' => $fabricPlan->exists],
        'costing' => $canSeeCosting ? ['icon' => 'ph-calculator', 'label' => __('Costing'), 'state' => $latestCosting ? $money($latestCosting->unit_price_minor).' / '.__('pc') : __('Not done'), 'done' => $latestCosting !== null] : null,
        'quotation' => ['icon' => 'ph-receipt', 'label' => __('Quotation'), 'state' => $latestQuotation ? __(ucfirst(str_replace('_', ' ', $latestQuotation->status))) : __('Not sent'), 'done' => $latestQuotation !== null && in_array($latestQuotation->status, ['sent', 'accepted'], true)],
        'samples' => ['icon' => 'ph-t-shirt', 'label' => __('Samples'), 'state' => $inquiry->samples->isEmpty() ? __('None') : __(ucfirst(str_replace('_', ' ', $inquiry->samples->sortByDesc('id')->first()->status))), 'done' => $inquiry->samples->contains('status', 'approved')],
    ]);
    // After a failed save, come back to the form that was being filled in.
    $openTab = match (true) {
        old('garment') !== null => 'fabric',
        old('lines') !== null => 'costing',
        old('items') !== null => 'quotation',
        old('fee') !== null || old('courier') !== null || old('tracking_number') !== null => 'samples',
        default => 'request',
    };
@endphp
<x-layouts.user :title="$inquiry->number">
    <div class="space-y-6">
        @include('manufacturing::user.inquiries.partials-hero')

        @if ($errors->any())
            <div class="card border-error p-4 text-sm text-error">
                <ul class="list-disc pl-5 space-y-1">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="grid items-start gap-6 xl:grid-cols-3">
            <div class="min-w-0 space-y-4 xl:col-span-2" x-data="mfgInquiryTabs()" data-tab="{{ $openTab }}" @hashchange.window="follow()">
                <nav class="flex relative scroll-mt-20 gap-1 scrollbar-hide overflow-x-auto rounded-md border border-border-default bg-neutral-0 p-1" aria-label="{{ __('Inquiry sections') }}" x-ref="tabs">
                    @foreach ($tabs as $key => $item)
                        <a href="#{{ $key }}" class="flex min-w-max flex-1 items-center gap-2 rounded-sm px-3 py-2" :class="tab === '{{ $key }}' ? 'bg-primary/10' : 'hover:bg-neutral-50'" :aria-current="tab === '{{ $key }}' ? 'true' : null">
                            <i class="{{ $item['done'] ? 'ph-fill ph-check-circle text-primary' : 'ph '.$item['icon'].' text-neutral-500' }} text-xl" aria-hidden="true"></i>
                            <span class="min-w-0">
                                <span class="block text-sm font-semibold" :class="tab === '{{ $key }}' ? 'text-primary' : 'text-title'">{{ $item['label'] }}</span>
                                <span class="block whitespace-nowrap text-xs text-body">{{ $item['state'] }}</span>
                            </span>
                        </a>
                    @endforeach
                </nav>

                <div class="space-y-6" data-panel="request" x-show="tab === 'request'" @if ($openTab !== 'request') x-cloak @endif>
                    @include('manufacturing::user.inquiries.partials-spec')
                    @include('manufacturing::user.inquiries.partials-files')
                    @if ($inquiry->isOpen())
                        <div class="flex justify-end">
                            <x-ui.button size="sm" href="#fabric"><span>{{ __('Next: check the fabric') }}</span><i class="ph ph-arrow-right text-base"></i></x-ui.button>
                        </div>
                    @endif
                </div>
                <div data-panel="fabric" x-show="tab === 'fabric'" @if ($openTab !== 'fabric') x-cloak @endif>
                    @include('manufacturing::user.inquiries.partials-fabric')
                </div>
                @if ($canSeeCosting)
                    <div class="space-y-6" data-panel="costing" x-show="tab === 'costing'" @if ($openTab !== 'costing') x-cloak @endif>
                        @include('manufacturing::user.inquiries.partials-costing')
                    </div>
                @endif
                <div data-panel="quotation" x-show="tab === 'quotation'" @if ($openTab !== 'quotation') x-cloak @endif>
                    @include('manufacturing::user.inquiries.partials-quotation')
                </div>
                <div data-panel="samples" x-show="tab === 'samples'" @if ($openTab !== 'samples') x-cloak @endif>
                    @include('manufacturing::user.inquiries.partials-workflow')
                </div>
            </div>

            <aside class="min-w-0 space-y-6">
                @if ($inquiry->order)
                    @include('manufacturing::user.inquiries.partials-order')
                @endif
                @include('manufacturing::user.inquiries.partials-customer')
                @if ($inquiry->payments->isNotEmpty() || $dues !== [] || $paymentRequests !== [] || $canRequest)
                    @include('manufacturing::user.partials-payments', ['payments' => $inquiry->payments])
                @endif
                @include('manufacturing::user.inquiries.partials-timeline')
            </aside>
        </div>
    </div>
</x-layouts.user>
