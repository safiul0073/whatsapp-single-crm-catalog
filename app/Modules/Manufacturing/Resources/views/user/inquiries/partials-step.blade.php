<div class="flex items-start gap-3">
    <span class="grid h-6 w-6 shrink-0 place-items-center rounded-full bg-primary/10 text-xs font-bold text-primary" aria-hidden="true">{{ $number }}</span>
    <div class="min-w-0">
        <h3 class="text-sm font-semibold leading-6 text-title">{{ $title }}</h3>
        @isset($hint)<p class="text-xs text-body">{{ $hint }}</p>@endisset
    </div>
</div>
