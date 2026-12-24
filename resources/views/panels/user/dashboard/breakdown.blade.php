{{-- Labelled share bars. Expects $rows, $heading and $empty; $note and $hideShare are optional. --}}
<div class="dash-card">
    <h4 class="dash-card__title">{{ $heading }}@isset($note) <span class="dash-card__note">{{ $note }}</span>@endisset</h4>
    <div class="space-y-2">
        @forelse ($rows as $row)
            <div class="text-[13px]">
                <div class="flex items-baseline justify-between gap-3">
                    <span class="min-w-0 truncate text-title" title="{{ $row['label'] }}">{{ $row['label'] }}</span>
                    <span class="shrink-0 tabular-nums"><strong class="text-title">{{ $row['value'] }}</strong>@unless ($hideShare ?? false) <span class="text-xs text-body">{{ $row['share'] }}%</span>@endunless</span>
                </div>
                <div class="visitor-bar-track mt-1"><div class="visitor-bar" data-visitor-bar data-width="{{ $row['share'] }}"></div></div>
            </div>
        @empty
            <p class="dash-empty">{{ $empty }}</p>
        @endforelse
    </div>
</div>
