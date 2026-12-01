@if ($inquiry->order)
    <section class="card p-4 sm:p-5 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <h2 class="heading-5">{{ __('Order :number', ['number' => $inquiry->order->number]) }}</h2>
            <p class="text-sm text-body">{{ $inquiry->order->statusLabel() }} · {{ __('Paid :paid of :total', ['paid' => $money((int) $inquiry->order->paid_minor), 'total' => $money((int) $inquiry->order->total_minor)]) }}</p>
        </div>
        <x-ui.button size="sm" href="{{ route('user.manufacturing.orders.show', $inquiry->order) }}">{{ __('Open order & production') }}</x-ui.button>
    </section>
@endif

<section class="card p-4 sm:p-5 space-y-4" id="samples">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="heading-5">{{ __('Samples') }}</h2>
        @can('manufacturing.samples.manage')
            @if ($inquiry->samples->whereIn('status', \App\Modules\Manufacturing\Models\Sample::OPEN_STATUSES)->isEmpty() && ! in_array($inquiry->status, ['cancelled', 'rejected'], true))
                <form method="POST" action="{{ route('user.manufacturing.inquiries.samples.store', $inquiry) }}" class="flex gap-2">
                    @csrf
                    <input type="text" name="notes" maxlength="2000" class="form-input h-9 text-sm" placeholder="{{ __('What the sample should show') }}" aria-label="{{ __('Sample notes') }}">
                    <x-ui.button type="submit" size="sm" variant="outline">{{ __('New sample') }}</x-ui.button>
                </form>
            @endif
        @endcan
    </div>
    @forelse ($inquiry->samples as $sample)
        <div class="rounded-xl border border-border-soft p-3 text-sm space-y-2">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="font-semibold text-title">{{ $sample->number }} · {{ __(ucfirst(str_replace('_', ' ', $sample->status))) }}</p>
                <p class="text-xs text-body">{{ __('Fee :fee · paid :paid', ['fee' => $money((int) $sample->fee_minor), 'paid' => $money((int) $sample->payments->where('status', 'confirmed')->sum('amount_minor'))]) }}</p>
            </div>
            @if ($sample->request_notes)<p class="text-body">{{ __('Request: :notes', ['notes' => $sample->request_notes]) }}</p>@endif
            @if ($sample->customer_feedback)<p class="text-title">{{ __('Customer: :feedback', ['feedback' => $sample->customer_feedback]) }}</p>@endif
            @if ($sample->courier || $sample->tracking_number)<p class="text-body">{{ trim($sample->courier.' '.$sample->tracking_number) }}</p>@endif
            @foreach ($sample->media as $media)
                <a href="{{ route('user.manufacturing.inquiries.media.show', [$inquiry, $media->id]) }}" class="mr-2 inline-flex items-center gap-1 text-xs text-primary hover:underline"><i class="ph {{ $media->isVideo() ? 'ph-video' : 'ph-image' }}"></i>{{ \Illuminate\Support\Str::limit($media->original_name, 24) }}</a>
            @endforeach
            @can('manufacturing.samples.manage')
                @if (in_array($sample->status, ['requested', 'changes_requested', 'fee_pending'], true))
                    <form method="POST" action="{{ route('user.manufacturing.inquiries.samples.price', [$inquiry, $sample]) }}" class="flex flex-wrap gap-2">
                        @csrf
                        @method('PUT')
                        <input type="number" step="0.01" min="0" name="fee" value="{{ \App\Modules\Commerce\Services\OrderMoney::decimal((int) $sample->fee_minor, $precision) }}" class="form-input h-9 w-32 text-sm" aria-label="{{ __('Sample fee') }}" required>
                        <input type="text" name="staff_note" maxlength="2000" value="{{ $sample->staff_note }}" class="form-input h-9 flex-1 text-sm" placeholder="{{ __('Note to the customer') }}" aria-label="{{ __('Note') }}">
                        <x-ui.button type="submit" size="sm" variant="outline">{{ __('Set fee & start') }}</x-ui.button>
                    </form>
                @endif
                @if ($sample->status === 'in_progress')
                    <form method="POST" action="{{ route('user.manufacturing.inquiries.samples.dispatch', [$inquiry, $sample]) }}" enctype="multipart/form-data" class="grid gap-2 sm:grid-cols-2">
                        @csrf
                        <input type="text" name="courier" maxlength="120" class="form-input h-9 text-sm" placeholder="{{ __('Courier (optional)') }}" aria-label="{{ __('Courier') }}">
                        <input type="text" name="tracking_number" maxlength="120" class="form-input h-9 text-sm" placeholder="{{ __('Tracking number') }}" aria-label="{{ __('Tracking number') }}">
                        <input type="file" name="media[]" multiple accept="image/*,video/*" class="form-input text-sm sm:col-span-2" aria-label="{{ __('Sample photos and videos') }}">
                        <div class="sm:col-span-2"><x-ui.button type="submit" size="sm">{{ __('Send for approval') }}</x-ui.button></div>
                    </form>
                @endif
                @if (in_array($sample->status, \App\Modules\Manufacturing\Models\Sample::OPEN_STATUSES, true))
                    <form method="POST" action="{{ route('user.manufacturing.inquiries.samples.cancel', [$inquiry, $sample]) }}">
                        @csrf
                        <button type="submit" class="text-xs text-error hover:underline">{{ __('Cancel sample') }}</button>
                    </form>
                @endif
            @endcan
        </div>
    @empty
        <p class="text-sm text-body">{{ __('No samples yet. Customers can request one from their account, or you can start one here.') }}</p>
    @endforelse
</section>

<section class="card p-4 sm:p-5 space-y-4" id="messages">
    <h2 class="heading-5">{{ __('Messages') }}</h2>
    <ol class="max-h-[32rem] space-y-3 overflow-y-auto">
        @forelse ($inquiry->messages as $message)
            <li class="flex {{ $message->sender_type === 'staff' ? 'justify-end' : 'justify-start' }}">
                <div class="max-w-[85%] rounded-2xl px-3 py-2 text-sm {{ $message->internal ? 'border border-dashed border-warning bg-warning/15' : ($message->sender_type === 'staff' ? 'bg-primary/10' : 'bg-neutral-100') }}">
                    <p class="text-xs font-semibold text-neutral-600">
                        {{ $message->sender_type === 'staff' ? ($staffNames[$message->sender_id] ?? __('Staff')) : ($inquiry->contact?->name ?? __('Customer')) }}
                        @if ($message->internal) · {{ __('internal note') }}@endif
                        · {{ $message->created_at->format('d M, H:i') }}
                    </p>
                    @if ($message->body)<p class="whitespace-pre-line text-title">{{ $message->body }}</p>@endif
                    @foreach ($message->media as $media)
                        <a href="{{ route('user.manufacturing.inquiries.media.show', [$inquiry, $media->id]) }}" class="mt-1 flex items-center gap-1 text-xs text-primary hover:underline"><i class="ph ph-paperclip"></i>{{ $media->original_name }}</a>
                    @endforeach
                </div>
            </li>
        @empty
            <li class="text-sm text-body">{{ __('No messages yet.') }}</li>
        @endforelse
    </ol>
    @can('manufacturing.messages.reply')
        <form method="POST" action="{{ route('user.manufacturing.inquiries.messages.store', $inquiry) }}" enctype="multipart/form-data" class="space-y-2">
            @csrf
            <textarea name="body" rows="3" maxlength="5000" class="form-input w-full text-sm" placeholder="{{ __('Write to the customer…') }}" aria-label="{{ __('Message') }}"></textarea>
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <input type="file" name="attachments[]" multiple class="form-input text-sm" aria-label="{{ __('Attachments') }}">
                <label class="flex items-center gap-2 text-xs">
                    <input type="hidden" name="internal" value="0">
                    <input type="checkbox" name="internal" value="1" class="form-checkbox">
                    <span>{{ __('Internal note (staff only)') }}</span>
                </label>
                <x-ui.button type="submit" size="sm">{{ __('Send') }}</x-ui.button>
            </div>
        </form>
    @endcan
</section>
