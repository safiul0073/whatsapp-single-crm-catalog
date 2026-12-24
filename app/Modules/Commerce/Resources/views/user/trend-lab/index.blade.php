<x-layouts.user :title="__('Trend Lab')">
    @php
        $canManage = auth()->user()?->can('commerce.trend-lab.manage');
        $stages = \App\Modules\Commerce\Storefront\Models\TrendIdea::stageLabels();
        $kinds = \App\Modules\Commerce\Storefront\Models\TrendIdea::kindLabels();
        $lists = ['pending' => __('Waiting for you'), 'published' => __('On your store'), 'hidden' => __('Taken down')];
    @endphp
    <div class="space-y-5">
        <header class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-primary">{{ __('Commerce Management') }}</p>
                <h1 class="heading-3 font-bold text-title">{{ __('Trend Lab') }}</h1>
                <p class="mt-1 text-sm text-body">{{ __('Customers suggest what to make next, vote and say how much they would buy.') }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
                @if($enabled)
                    <a href="{{ $publicUrl }}" target="_blank" rel="noopener" class="btn btn-soft-primary"><i class="ph ph-arrow-square-out"></i> {{ __('View on store') }}</a>
                @endif
                @if($canManage)
                    <a href="{{ route('user.commerce.trend-lab.create') }}" class="btn btn-primary"><i class="ph ph-plus"></i> {{ __('Add a design') }}</a>
                @endif
            </div>
        </header>

        <section class="card flex items-start justify-between gap-4 p-4">
            <div>
                <h2 class="text-base font-semibold text-title">{{ __('Show Trend Lab on the store') }}</h2>
                <p class="mt-1 text-sm text-body">{{ __('Ideas from customers appear only after you approve them.') }}</p>
            </div>
            @if($canManage)
                <form method="POST" action="{{ route('user.commerce.trend-lab.settings') }}">
                    @csrf
                    @method('PUT')
                    <x-forms.switch name="enabled" :checked="$enabled" unchecked-value="0" submit-on-change :title="__('Show Trend Lab on the store')" />
                </form>
            @else
                <span class="text-sm font-medium text-title">{{ $enabled ? __('On') : __('Off') }}</span>
            @endif
        </section>

        <nav class="visitor-tabs" aria-label="{{ __('Idea lists') }}">
            @foreach($lists as $key => $label)
                <a href="{{ route('user.commerce.trend-lab.index', ['list' => $key]) }}" class="visitor-tab {{ $list === $key ? 'visitor-tab-active' : '' }}" @if($list === $key) aria-current="page" @endif>{{ $label }} ({{ number_format($counts[$key] ?? 0) }})</a>
            @endforeach
        </nav>

        @if($list === 'published')
            <form method="GET" action="{{ route('user.commerce.trend-lab.index') }}" class="flex max-w-md gap-2">
                <input type="hidden" name="list" value="published">
                <select name="stage" class="form-input" aria-label="{{ __('Step') }}">
                    <option value="">{{ __('Every step') }}</option>
                    @foreach($stages as $key => $label)
                        <option value="{{ $key }}" @selected($stage === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <button type="submit" class="btn btn-soft-primary">{{ __('Show') }}</button>
            </form>
        @endif

        <section class="card overflow-hidden p-0" aria-label="{{ $lists[$list] }}">
            <ul class="divide-y divide-border-soft">
                @forelse($ideas as $idea)
                    <li>
                        <a href="{{ route('user.commerce.trend-lab.show', $idea->id) }}" class="trend-row">
                            @if($photo = $idea->photoUrls()[0] ?? null)
                                <img src="{{ $photo }}" alt="" class="trend-thumb" loading="lazy">
                            @else
                                <span class="trend-thumb trend-thumb-empty"><i class="ph ph-lightbulb"></i></span>
                            @endif
                            <span class="min-w-0">
                                <span class="block truncate text-sm font-semibold text-title">{{ $idea->title }}</span>
                                <span class="mt-0.5 block text-xs text-body">{{ $kinds[$idea->kind] }}@if($idea->kind !== 'design') · {{ $idea->customer?->contact?->name ?? __('Former customer') }}@endif · {{ $idea->created_at->diffForHumans() }}</span>
                                @if($list === 'published')
                                    <span class="trend-stage trend-stage-{{ $idea->stage }}">{{ $stages[$idea->stage] }}</span>
                                @endif
                            </span>
                            <span class="trend-numbers">
                                <span><strong>{{ number_format((int) $idea->sets) }}</strong> {{ __('sets wanted') }}</span>
                                <span><strong>{{ number_format((int) $idea->votes) }}</strong> {{ __('votes') }}</span>
                            </span>
                        </a>
                    </li>
                @empty
                    <li class="px-4 py-8 text-center text-sm text-body">{{ $list === 'pending' ? __('No ideas are waiting for approval.') : __('No ideas here yet.') }}</li>
                @endforelse
            </ul>
        </section>
        {{ $ideas->links() }}
    </div>
</x-layouts.user>
