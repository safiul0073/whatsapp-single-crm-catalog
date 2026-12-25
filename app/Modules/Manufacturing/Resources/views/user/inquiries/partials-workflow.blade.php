@php
    $sampleVariant = ['requested' => 'warning', 'fee_pending' => 'warning', 'in_progress' => 'info', 'dispatched' => 'deep', 'approved' => 'success', 'changes_requested' => 'warning', 'cancelled' => 'error'];
@endphp
<section class="card scroll-mt-20 space-y-4 p-4 sm:p-6" id="samples">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="heading-5">{{ __('Samples') }}</h2>
        @can('manufacturing.samples.manage')
            @if ($inquiry->samples->whereIn('status', \App\Modules\Manufacturing\Models\Sample::OPEN_STATUSES)->isEmpty() && ! in_array($inquiry->status, ['cancelled', 'rejected'], true))
                <form method="POST" action="{{ route('user.manufacturing.inquiries.samples.store', $inquiry) }}" class="flex w-full gap-2 sm:w-auto sm:min-w-96">
                    @csrf
                    <input type="text" name="notes" maxlength="2000" class="form-input form-input-sm" placeholder="{{ __('What the sample should show') }}" aria-label="{{ __('Sample notes') }}">
                    <x-ui.button type="submit" size="sm" variant="outline" class="shrink-0">{{ __('New sample') }}</x-ui.button>
                </form>
            @endif
        @endcan
    </div>
    @forelse ($inquiry->samples as $sample)
        <div class="rounded-md border border-border-default p-3 text-sm space-y-2">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="flex items-center gap-2 font-semibold text-title">{{ $sample->number }} <x-ui.badge :variant="$sampleVariant[$sample->status] ?? 'neutral'">{{ __(ucfirst(str_replace('_', ' ', $sample->status))) }}</x-ui.badge></p>
                <p class="text-xs text-body">{{ __('Fee :fee · paid :paid', ['fee' => $money((int) $sample->fee_minor), 'paid' => $money((int) $sample->payments->where('status', 'confirmed')->sum('amount_minor'))]) }}</p>
            </div>
            @if ($sample->request_notes)<p class="text-body">{{ __('Request: :notes', ['notes' => $sample->request_notes]) }}</p>@endif
            @if ($sample->staff_note)<p class="text-body">{{ __('Your note: :note', ['note' => $sample->staff_note]) }}</p>@endif
            @if ($sample->customer_feedback)<p class="text-title">{{ __('Customer: :feedback', ['feedback' => $sample->customer_feedback]) }}</p>@endif
            @if ($sample->courier || $sample->tracking_number)<p class="text-body">{{ __('Sent with :courier', ['courier' => trim($sample->courier.' '.$sample->tracking_number)]) }}@if ($sample->dispatched_at) · {{ $sample->dispatched_at->local()->format('d M Y') }}@endif</p>@endif
            @foreach ($sample->media as $media)
                <a href="{{ route('user.manufacturing.inquiries.media.show', [$inquiry, $media->id]) }}" class="mr-2 inline-flex items-center gap-1 text-xs text-primary hover:underline"><i class="ph {{ $media->isVideo() ? 'ph-video' : 'ph-image' }}"></i>{{ \Illuminate\Support\Str::limit($media->original_name, 24) }}</a>
            @endforeach
            @can('manufacturing.samples.manage')
                @if (in_array($sample->status, ['requested', 'changes_requested', 'fee_pending'], true))
                    <form method="POST" action="{{ route('user.manufacturing.inquiries.samples.price', [$inquiry, $sample]) }}" class="grid gap-3 border-t border-border-soft pt-3 sm:grid-cols-[8rem_minmax(0,1fr)_auto] sm:items-end">
                        @csrf
                        @method('PUT')
                        <label>
                            <span class="block text-xs font-semibold text-neutral-600">{{ __('Sample fee') }} ({{ $inquiry->currency }})</span>
                            <input type="number" step="0.01" min="0" name="fee" value="{{ \App\Modules\Commerce\Services\OrderMoney::decimal((int) $sample->fee_minor, $precision) }}" class="form-input form-input-sm mt-1" required>
                        </label>
                        <label>
                            <span class="block text-xs font-semibold text-neutral-600">{{ __('Note to the customer') }}</span>
                            <input type="text" name="staff_note" maxlength="2000" value="{{ $sample->staff_note }}" class="form-input form-input-sm mt-1" placeholder="{{ __('Optional') }}">
                        </label>
                        <x-ui.button type="submit" size="sm">{{ __('Set fee & start') }}</x-ui.button>
                    </form>
                @endif
                @if ($sample->status === 'in_progress')
                    <form method="POST" action="{{ route('user.manufacturing.inquiries.samples.dispatch', [$inquiry, $sample]) }}" enctype="multipart/form-data" class="grid gap-2 sm:grid-cols-2">
                        @csrf
                        <label>
                            <span class="block text-xs font-semibold text-neutral-600">{{ __('Courier') }}</span>
                            <input type="text" name="courier" maxlength="120" class="form-input form-input-sm mt-1" placeholder="{{ __('Optional') }}">
                        </label>
                        <label>
                            <span class="block text-xs font-semibold text-neutral-600">{{ __('Tracking number') }}</span>
                            <input type="text" name="tracking_number" maxlength="120" class="form-input form-input-sm mt-1" placeholder="{{ __('Optional') }}">
                        </label>
                        <label class="sm:col-span-2">
                            <span class="block text-xs font-semibold text-neutral-600">{{ __('Sample photos and videos') }}</span>
                            <input type="file" name="media[]" multiple accept="image/*,video/*" class="form-input form-input-sm mt-1">
                        </label>
                        <div class="sm:col-span-2"><x-ui.button type="submit" size="sm">{{ __('Send for approval') }}</x-ui.button></div>
                    </form>
                @endif
                @if (in_array($sample->status, \App\Modules\Manufacturing\Models\Sample::OPEN_STATUSES, true))
                    <form method="POST" action="{{ route('user.manufacturing.inquiries.samples.cancel', [$inquiry, $sample]) }}">
                        @csrf
                        <button type="submit" class="cursor-pointer text-xs text-error hover:underline" data-confirm data-confirm-title="{{ __('Cancel this sample?') }}" data-confirm-message="{{ __('The customer will see the sample as cancelled.') }}" data-confirm-button="{{ __('Cancel sample') }}" data-confirm-cancel-label="{{ __('Keep it') }}">{{ __('Cancel sample') }}</button>
                    </form>
                @endif
            @endcan
        </div>
    @empty
        <p class="text-sm text-body">{{ __('No samples yet. Customers can request one from their account, or you can start one here.') }}</p>
    @endforelse
</section>
