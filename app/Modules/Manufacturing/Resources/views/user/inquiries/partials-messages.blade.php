@php $needsReply = $inquiry->messages->where('internal', false)->last()?->sender_type === 'customer'; @endphp
<section class="card space-y-4 p-4 sm:p-6">
    <div class="flex items-center justify-between gap-2">
        <h2 class="heading-5">{{ __('Conversation') }}</h2>
        @if ($needsReply)<x-ui.badge variant="warning">{{ __('Waiting for your reply') }}</x-ui.badge>@endif
    </div>
    <ol class="max-h-[60vh] min-h-64 space-y-3 overflow-y-auto" x-data x-init="$el.scrollTop = $el.scrollHeight" tabindex="0" aria-label="{{ __('Conversation') }}">
        @forelse ($inquiry->messages as $message)
            @if ($loop->first || ! $message->created_at->isSameDay($inquiry->messages[$loop->index - 1]->created_at))
                <li class="py-1 text-center text-xs font-medium text-neutral-500">{{ $message->created_at->isToday() ? __('Today') : $message->created_at->local()->format('d M Y') }}</li>
            @endif
            <li class="flex {{ $message->sender_type === 'staff' ? 'justify-end' : 'justify-start' }}">
                <div class="max-w-[85%] sm:max-w-[70%] rounded-lg px-3 py-2 text-sm {{ $message->internal ? 'border border-dashed border-warning bg-warning/15' : ($message->sender_type === 'staff' ? 'bg-primary/10' : 'bg-neutral-100') }}">
                    @if ($message->internal)<p class="mb-1 flex items-center gap-1 text-xs font-semibold text-title"><i class="ph ph-lock-simple"></i>{{ __('Internal note') }}</p>@endif
                    @if ($message->body)<p class="whitespace-pre-line break-words text-title">{{ $message->body }}</p>@endif
                    @foreach ($message->media as $media)
                        <a href="{{ route('user.manufacturing.inquiries.media.show', [$inquiry, $media->id]) }}" class="mt-1 flex items-center gap-1 text-xs text-primary hover:underline"><i class="ph ph-paperclip"></i><span class="truncate">{{ $media->original_name }}</span></a>
                    @endforeach
                    <p class="mt-1 text-xs text-neutral-500">{{ $message->sender_type === 'staff' ? ($staffNames[$message->sender_id] ?? __('Staff')) : ($inquiry->contact?->name ?? __('Customer')) }} · {{ $message->created_at->local()->format('H:i') }}</p>
                </div>
            </li>
        @empty
            <li class="grid min-h-64 place-content-center text-center text-sm text-body">{{ __('No messages yet. Ask the customer anything that is unclear.') }}</li>
        @endforelse
    </ol>
    @can('manufacturing.messages.reply')
        <form method="POST" action="{{ route('user.manufacturing.inquiries.messages.store', $inquiry) }}" enctype="multipart/form-data" class="space-y-3 border-t border-border-soft pt-4" x-data="mfgFilePicker()" data-internal="{{ old('internal') }}">
            @csrf
            <div class="grid grid-cols-2 gap-1 sm:max-w-sm rounded-md bg-neutral-100 p-1 text-sm font-medium">
                <label class="cursor-pointer rounded-sm px-2 py-1.5 text-center text-body has-checked:bg-neutral-0 has-checked:text-title has-checked:shadow-sm has-focus-visible:ring-2 has-focus-visible:ring-primary/40">
                    <input type="radio" name="internal" value="0" class="sr-only" @checked(old('internal') !== '1') @change="internal = false">{{ __('To customer') }}
                </label>
                <label class="cursor-pointer rounded-sm px-2 py-1.5 text-center text-body has-checked:bg-neutral-0 has-checked:text-title has-checked:shadow-sm has-focus-visible:ring-2 has-focus-visible:ring-primary/40">
                    <input type="radio" name="internal" value="1" class="sr-only" @checked(old('internal') === '1') @change="internal = true"><i class="ph ph-lock-simple"></i> {{ __('Staff only') }}
                </label>
            </div>
            <textarea name="body" rows="3" maxlength="5000" class="form-input form-input-sm" placeholder="{{ __('Write a message…') }}" aria-label="{{ __('Message') }}">{{ old('body') }}</textarea>
            <p class="text-xs text-body" x-text="internal ? $el.dataset.note : $el.dataset.customer" data-note="{{ __('Only your team can see this note.') }}" data-customer="{{ __('The customer will see this message.') }}">{{ __('The customer will see this message.') }}</p>
            @include('manufacturing::user.inquiries.partials-file-names')
            <div class="flex items-center justify-between gap-2">
                @include('manufacturing::user.inquiries.partials-file-button', ['name' => 'attachments[]', 'label' => __('Attach')])
                <x-ui.button type="submit" size="sm">
                    <i class="ph ph-paper-plane-tilt text-base"></i>
                    <span x-text="internal ? $el.dataset.note : $el.dataset.send" data-send="{{ __('Send') }}" data-note="{{ __('Save note') }}">{{ __('Send') }}</span>
                </x-ui.button>
            </div>
        </form>
    @endcan
</section>
