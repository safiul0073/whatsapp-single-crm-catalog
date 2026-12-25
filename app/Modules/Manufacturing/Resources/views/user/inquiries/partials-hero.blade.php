@php
    $stepCount = count($steps);
    $stepAt = min($currentStep, $stepCount - 1);
    $closed = $nextStep['tone'] === 'closed';
    $toneClasses = [
        'action' => ['box' => 'border-primary/20 bg-primary/10', 'icon' => 'ph-arrow-bend-down-right text-primary', 'label' => __('Next step')],
        'waiting' => ['box' => 'border-warning/30 bg-warning/10', 'icon' => 'ph-hourglass-medium text-warning', 'label' => __('Waiting')],
        'done' => ['box' => 'border-success/30 bg-success/10', 'icon' => 'ph-check-circle text-success', 'label' => __('Complete')],
        'closed' => ['box' => 'border-border-default bg-neutral-50', 'icon' => 'ph-prohibit text-neutral-500', 'label' => __('Closed')],
    ][$nextStep['tone']];
    $productName = mb_strtolower($inquiry->product_name);
    $productIcon = match (true) {
        str_contains($productName, 'cap') => 'ph-baseball-cap',
        str_contains($productName, 'hood') => 'ph-hoodie',
        str_contains($productName, 'pant'), str_contains($productName, 'jogger'), str_contains($productName, 'jean') => 'ph-pants',
        str_contains($productName, 'dress') => 'ph-dress',
        default => 'ph-t-shirt',
    };
    $unread = $inquiry->messages->where('sender_type', 'customer')->whereNull('read_at')->count();
    $needsReply = $inquiry->messages->last()?->sender_type === 'customer';
    $statusActions = ['under_review' => ['icon' => 'ph-magnifying-glass', 'label' => __('Mark under review')], 'costing' => ['icon' => 'ph-calculator', 'label' => __('Move to costing')]];
@endphp
<header class="card p-0!">
    <div class="flex flex-wrap items-start justify-between gap-4 p-4 sm:p-6">
        <div class="flex min-w-0 flex-1 basis-72 items-start gap-4">
            <span class="hidden h-16 w-16 shrink-0 place-items-center rounded-md bg-primary/10 text-primary sm:grid" aria-hidden="true"><i class="ph {{ $productIcon }} text-4xl"></i></span>
            <div class="min-w-0">
                <nav class="flex items-center gap-1.5 text-sm text-body" aria-label="{{ __('Breadcrumb') }}">
                    <a href="{{ route('user.manufacturing.inquiries.index') }}" class="text-primary hover:underline">{{ __('Inquiries') }}</a>
                    <i class="ph ph-caret-right text-xs" aria-hidden="true"></i>
                    <span class="font-semibold text-title">{{ $inquiry->number }}</span>
                </nav>
                <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1">
                    <h1 class="heading-3 break-words font-bold text-title">{{ $inquiry->product_name }}</h1>
                    @include('manufacturing::user.partials-status-badge', ['status' => $inquiry->status, 'label' => $statusLabel])
                </div>
                <p class="mt-1 text-sm text-body">
                    <span class="font-semibold text-title">{{ $inquiry->contact?->name ?? __('Customer') }}</span>
                    · <time datetime="{{ $inquiry->created_at->toIso8601String() }}" title="{{ $inquiry->created_at->local()->format('d M Y, H:i') }}">{{ __('Received :date', ['date' => $inquiry->created_at->local()->format('d M Y')]) }}</time>
                </p>
            </div>
        </div>

        <div class="flex w-full shrink-0 items-center gap-2 sm:w-auto">
            <x-ui.button size="sm" variant="outline" id="messages" class="flex-1 sm:flex-none" href="{{ route('user.manufacturing.inquiries.messages.index', $inquiry) }}">
                <i class="ph ph-chat-circle-dots text-base"></i>
                <span>{{ __('Messages') }}</span>
                @if ($unread > 0)
                    <x-ui.badge variant="error">{{ __(':count new', ['count' => $unread]) }}</x-ui.badge>
                @elseif ($needsReply)
                    <x-ui.badge variant="warning">{{ __('Reply needed') }}</x-ui.badge>
                @endif
            </x-ui.button>
            @can('manufacturing.inquiries.manage')
                @if ($staffStatuses !== [])
                    <div class="relative" x-data="{ open: false }" @click.outside="open = false" @keydown.escape="open = false">
                        <button type="button" class="grid h-9 w-9 cursor-pointer place-items-center rounded-md border border-border-default text-title hover:bg-neutral-50" @click="open = !open" :aria-expanded="open" aria-label="{{ __('More actions') }}" title="{{ __('More actions') }}"><i class="ph-bold ph-dots-three text-lg"></i></button>
                        <div class="absolute right-0 top-full z-20 mt-1 w-52 rounded-md border border-border-default bg-neutral-0 p-1 shadow-lg" x-cloak x-show="open">
                            @foreach ($staffStatuses as $option)
                                <form method="POST" action="{{ route('user.manufacturing.inquiries.status', $inquiry) }}">
                                    @csrf
                                    @method('PUT')
                                    <input type="hidden" name="status" value="{{ $option }}">
                                    @if ($option === 'cancelled')
                                        <button type="submit" class="flex w-full cursor-pointer items-center gap-2 rounded-sm px-3 py-2 text-left text-sm font-medium text-error hover:bg-error/10" data-confirm data-confirm-title="{{ __('Cancel this inquiry?') }}" data-confirm-message="{{ __('The customer will see it as cancelled. This cannot be undone.') }}" data-confirm-button="{{ __('Cancel inquiry') }}" data-confirm-cancel-label="{{ __('Keep it') }}"><i class="ph ph-x-circle text-base"></i>{{ __('Cancel inquiry') }}</button>
                                    @else
                                        <button type="submit" class="flex w-full cursor-pointer items-center gap-2 rounded-sm px-3 py-2 text-left text-sm font-medium text-title hover:bg-neutral-50"><i class="ph {{ $statusActions[$option]['icon'] ?? 'ph-arrow-right' }} text-base"></i>{{ $statusActions[$option]['label'] ?? __(ucfirst(str_replace('_', ' ', $option))) }}</button>
                                    @endif
                                </form>
                            @endforeach
                        </div>
                    </div>
                @endif
            @endcan
        </div>
    </div>

    <div class="px-4 pb-5 sm:px-6 sm:pb-6">
        <p class="mb-2 text-sm text-body sm:hidden" aria-hidden="true">{{ __('Step :now of :total', ['now' => $stepAt + 1, 'total' => $stepCount]) }} · <span class="font-semibold text-title">{{ $steps[$stepAt] }}</span></p>
        <ol class="grid grid-cols-5 gap-1.5 sm:gap-3" aria-label="{{ __('Progress') }}">
            @foreach ($steps as $index => $step)
                @php
                    $done = $index < $currentStep;
                    $current = $index === $currentStep;
                    $stopped = $current && $closed;
                    $state = match (true) {
                        $done => __('Done'),
                        $stopped => __('Stopped'),
                        $current => $nextStep['tone'] === 'waiting' ? __('Waiting') : __('In progress'),
                        default => __('Not started'),
                    };
                @endphp
                <li class="min-w-0" @if ($current && ! $closed) aria-current="step" @endif>
                    <span class="block h-2 overflow-hidden rounded-full {{ $done ? 'bg-primary' : ($stopped ? 'bg-neutral-400' : 'bg-neutral-200') }}" aria-hidden="true">
                        @if ($current && ! $closed)<span class="block h-full w-1/2 rounded-full bg-primary"></span>@endif
                    </span>
                    <span class="sr-only sm:not-sr-only sm:mt-2.5 sm:block">
                        <span class="block text-sm font-semibold {{ $done || $current ? 'text-title' : 'text-neutral-500' }}">{{ $step }}</span>
                        <span class="flex items-center gap-1 text-xs {{ $current && ! $closed ? 'font-semibold text-primary' : 'text-body' }}">@if ($done)<i class="ph-bold ph-check text-primary" aria-hidden="true"></i>@endif{{ $state }}</span>
                    </span>
                </li>
            @endforeach
        </ol>
    </div>

    <div class="flex flex-col gap-4 border-y px-4 py-4 sm:flex-row sm:items-center sm:px-6 {{ $toneClasses['box'] }}">
        <div class="flex min-w-0 flex-1 items-start gap-3">
            <i class="ph-bold {{ $toneClasses['icon'] }} mt-0.5 shrink-0 text-xl" aria-hidden="true"></i>
            <div class="min-w-0">
                <p class="text-base font-semibold text-title"><span class="font-normal text-body">{{ $toneClasses['label'] }}:</span> {{ $nextStep['title'] }}</p>
                <p class="mt-0.5 text-sm text-body">{{ $nextStep['text'] }}</p>
            </div>
        </div>
        @if ($nextStep['href'])
            <x-ui.button size="sm" href="{{ $nextStep['href'] }}" class="shrink-0"><span>{{ $nextStep['label'] }}</span><i class="ph ph-arrow-right text-base" aria-hidden="true"></i></x-ui.button>
        @endif
    </div>

    @include('manufacturing::user.inquiries.partials-facts')
</header>
