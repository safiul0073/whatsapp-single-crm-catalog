<section class="card space-y-4 p-4 sm:p-5" id="timeline">
    <h2 class="heading-5">{{ __('Activity') }}</h2>
    <ol class="max-h-128 overflow-y-auto text-sm" tabindex="0" aria-label="{{ __('Activity') }}">
        @foreach ($inquiry->events as $event)
            <li class="relative flex gap-3 pb-4 last:pb-0">
                @if (! $loop->last)<span class="absolute bottom-0 left-3 top-6 w-px bg-border-default" aria-hidden="true"></span>@endif
                <span class="grid h-6 w-6 shrink-0 place-items-center rounded-full {{ $event->visibility === 'internal' ? 'bg-neutral-100 text-neutral-500' : 'bg-primary/10 text-primary' }}"><i class="ph {{ $event->visibility === 'internal' ? 'ph-lock-simple' : 'ph-check' }} text-xs"></i></span>
                <div class="min-w-0">
                    <p class="text-title">{{ $event->label }}</p>
                    <p class="text-xs text-body">
                        {{ $event->created_at->local()->format('d M Y, H:i') }}
                        @if ($event->actor_type === 'staff') · {{ $staffNames[$event->actor_id] ?? __('Staff') }}@elseif ($event->actor_type === 'customer') · {{ __('Customer') }}@endif
                        @if ($event->visibility === 'internal') · {{ __('Staff only') }}@endif
                    </p>
                    @if (! empty($event->meta['note']))<p class="mt-1 text-xs text-title">“{{ $event->meta['note'] }}”</p>@endif
                </div>
            </li>
        @endforeach
    </ol>
</section>
