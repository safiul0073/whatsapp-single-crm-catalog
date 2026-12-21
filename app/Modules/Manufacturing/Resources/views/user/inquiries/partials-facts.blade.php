@php
    $daysLeft = $inquiry->required_by ? (int) today()->diffInDays($inquiry->required_by, false) : null;
    $finished = ! $inquiry->isOpen() && in_array($inquiry->order?->status, [null, 'delivered', 'cancelled'], true);
    $activeQuotation = $inquiry->quotations->whereNotIn('status', ['draft', 'superseded'])->first();
    $facts = [
        ['label' => __('Quantity'), 'value' => number_format($inquiry->total_qty).' '.__('pcs'), 'hint' => trans_choice(':count colour|:count colours', $byColor->count()).' · '.trans_choice(':count size|:count sizes', $sizes->count())],
        ['label' => __('Needed by'), 'value' => $inquiry->required_by?->format('d M Y') ?? __('No date given'),
            'hint' => $daysLeft === null ? __('Ask the customer') : ($finished ? '' : ($daysLeft < 0 ? trans_choice(':count day late|:count days late', abs($daysLeft)) : ($daysLeft === 0 ? __('Today') : trans_choice(':count day left|:count days left', $daysLeft)))),
            'alert' => $daysLeft !== null && $daysLeft < 0 && ! $finished],
        ['label' => __('Target price'), 'value' => $inquiry->target_price_minor === null ? __('Not given') : $money($inquiry->target_price_minor), 'hint' => $inquiry->target_price_minor === null ? __('Customer left it open') : __('per piece · :total in total', ['total' => $money($inquiry->target_price_minor * $inquiry->total_qty)])],
        ['label' => __('Quotation'), 'value' => $activeQuotation ? $money($activeQuotation->total_minor) : ($draft ? $money($draft->total_minor) : __('Not sent yet')), 'hint' => $activeQuotation ? $activeQuotation->number.' · '.__(ucfirst(str_replace('_', ' ', $activeQuotation->status))) : ($draft ? __('Draft, not sent') : __('Waiting for your price'))],
    ];
@endphp
<dl class="grid grid-cols-2 gap-x-4 gap-y-5 p-4 sm:p-6 lg:grid-cols-5 lg:gap-x-0 lg:divide-x lg:divide-border-soft" aria-label="{{ __('At a glance') }}">
    @foreach ($facts as $fact)
        <div class="min-w-0 {{ $loop->first ? 'lg:pr-5' : 'lg:px-5' }}">
            <dt class="text-xs text-body">{{ $fact['label'] }}</dt>
            <dd class="mt-1 text-base font-bold text-title">{{ $fact['value'] }}</dd>
            <dd class="text-xs {{ ($fact['alert'] ?? false) ? 'font-semibold text-error' : 'text-body' }}">{{ $fact['hint'] }}</dd>
        </div>
    @endforeach
    <div class="col-span-2 min-w-0 lg:col-span-1 lg:pl-5">
        @if ($merchandisers->isNotEmpty())
            <dt class="text-xs text-body"><label for="inquiry-assignee">{{ __('Merchandiser') }}</label></dt>
            <dd class="mt-1">
                <form method="POST" action="{{ route('user.manufacturing.inquiries.assign', $inquiry) }}" class="flex flex-wrap gap-2" x-data="{ changed: false }">
                    @csrf
                    @method('PUT')
                    <select id="inquiry-assignee" name="assigned_to" class="form-input form-input-sm min-w-0 flex-1" @change="changed = true">
                        <option value="">{{ __('Unassigned') }}</option>
                        @foreach ($merchandisers as $member)
                            <option value="{{ $member->id }}" @selected($inquiry->assigned_to === $member->id)>{{ $member->name }}</option>
                        @endforeach
                    </select>
                    <x-ui.button type="submit" size="sm" x-cloak x-show="changed">{{ __('Save') }}</x-ui.button>
                </form>
            </dd>
        @else
            <dt class="text-xs text-body">{{ __('Merchandiser') }}</dt>
            <dd class="mt-1 text-base font-bold text-title">{{ $inquiry->assignee?->name ?? __('Unassigned') }}</dd>
        @endif
    </div>
</dl>
