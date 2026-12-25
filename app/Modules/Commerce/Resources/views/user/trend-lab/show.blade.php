<x-layouts.user :title="$idea->title">
    @php
        $canManage = auth()->user()?->can('commerce.trend-lab.manage');
        $stages = \App\Modules\Commerce\Storefront\Models\TrendIdea::stageLabels();
        $kinds = \App\Modules\Commerce\Storefront\Models\TrendIdea::kindLabels();
        $seasons = \App\Modules\Commerce\Storefront\Models\TrendIdea::seasonLabels();
        $published = $idea->status === 'published';
    @endphp
    <div class="space-y-5">
        <header class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <div class="min-w-0">
                <a href="{{ route('user.commerce.trend-lab.index', ['list' => $idea->status]) }}" class="text-sm font-medium text-primary hover:underline"><i class="ph ph-arrow-left"></i> {{ __('Trend Lab') }}</a>
                <h1 class="heading-3 mt-1 break-words font-bold text-title">{{ $idea->title }}</h1>
                <p class="mt-1 text-sm text-body">
                    {{ $kinds[$idea->kind] }}@if($idea->kind !== 'design') · {{ __('Suggested by') }}
                        @if($idea->customer)
                            <a href="{{ route('user.commerce.customers.show', $idea->customer_id) }}" class="font-medium text-title hover:underline">{{ $idea->customer->contact?->name ?? __('Customer') }}</a>
                        @else
                            {{ __('Former customer') }}
                        @endif
                    @endif · {{ $idea->created_at->local()->format('M j, Y') }}
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                @if($published)
                    <a href="{{ $publicUrl }}" target="_blank" rel="noopener" class="btn btn-soft-primary"><i class="ph ph-arrow-square-out"></i> {{ __('View on store') }}</a>
                @endif
                @if($canManage)
                    <form method="POST" action="{{ route('user.commerce.trend-lab.status', $idea->id) }}">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="status" value="{{ $published ? 'hidden' : 'published' }}">
                        <button type="submit" class="btn {{ $published ? 'btn-outline' : 'btn-primary' }}">{{ $published ? __('Take down') : __('Approve and publish') }}</button>
                    </form>
                    @if($idea->status === 'pending')
                        <form method="POST" action="{{ route('user.commerce.trend-lab.status', $idea->id) }}">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="status" value="hidden">
                            <button type="submit" class="btn btn-outline">{{ __('Do not publish') }}</button>
                        </form>
                    @elseif($idea->status === 'hidden')
                        <form method="POST" action="{{ route('user.commerce.trend-lab.destroy', $idea->id) }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-outline text-error" data-confirm data-confirm-title="{{ __('Delete this idea?') }}" data-confirm-message="{{ __('Its photos, votes and quantities are deleted too. This cannot be undone.') }}" data-confirm-button="{{ __('Delete') }}" data-confirm-variant="danger">{{ __('Delete') }}</button>
                        </form>
                    @endif
                @endif
            </div>
        </header>

        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
            <div class="visitor-stat">
                <p class="text-sm font-semibold text-title">{{ __('Sets wanted') }}</p>
                <p class="visitor-stat-value">{{ number_format($demand['sets']) }}</p>
                <p class="mt-1 text-xs text-body">{{ trans_choice('Interest from :count customer, not orders|Interest from :count customers, not orders', $demand['interested'], ['count' => number_format($demand['interested'])]) }}</p>
            </div>
            <div class="visitor-stat">
                <p class="text-sm font-semibold text-title">{{ __('Really ordered') }}</p>
                <p class="visitor-stat-value">{{ $demand['ordered_sets'] !== null ? number_format($demand['ordered_sets']) : number_format($demand['pieces']) }}</p>
                <p class="mt-1 text-xs text-body">
                    @if(! $idea->product)
                        {{ __('Link a product to count orders') }}
                    @elseif($demand['ordered_sets'] !== null)
                        {{ __('Full sets: :pieces pieces in :orders paid orders', ['pieces' => number_format($demand['pieces']), 'orders' => number_format($demand['orders'])]) }}
                    @else
                        {{ __('Pieces in :orders paid orders', ['orders' => number_format($demand['orders'])]) }}
                    @endif
                </p>
            </div>
            <div class="visitor-stat">
                <p class="text-sm font-semibold text-title">{{ __('Votes') }}</p>
                <p class="visitor-stat-value">{{ number_format($demand['votes']) }}</p>
            </div>
            <div class="visitor-stat">
                <p class="text-sm font-semibold text-title">{{ __('Target price for one piece') }}</p>
                @forelse($demand['prices'] as $currency => $price)
                    <p class="visitor-stat-value">{{ $currency }} {{ $price['average'] }}</p>
                    <p class="mt-1 text-xs text-body">{{ __('Average, from :low to :high', ['low' => $price['low'], 'high' => $price['high']]) }}</p>
                @empty
                    <p class="visitor-stat-value">–</p>
                @endforelse
            </div>
        </div>

        <div class="grid gap-5 lg:grid-cols-2 lg:items-start">
            <div class="min-w-0 space-y-5">
                <section class="card space-y-3 p-4" aria-labelledby="idea-heading">
                    <h2 id="idea-heading" class="text-base font-semibold text-title">{{ __('The idea') }}</h2>
                    @if($idea->photos)
                        <div class="trend-photos">
                            @foreach($idea->photoUrls() as $url)
                                <a href="{{ $url }}" target="_blank" rel="noopener"><img src="{{ $url }}" alt="{{ __('Photo :number', ['number' => $loop->iteration]) }}" loading="lazy"></a>
                            @endforeach
                        </div>
                    @endif
                    <p class="whitespace-pre-line break-words text-sm text-title">{{ $idea->description ?: __('No description.') }}</p>
                    <p class="text-sm text-body">
                        @if($idea->color){{ __('Color: :color', ['color' => $idea->color]) }}@endif
                        @if($idea->color && $idea->season) · @endif
                        @if($idea->season){{ __('Season: :season', ['season' => trim($seasons[$idea->season].' '.$idea->season_year)]) }}@endif
                    </p>
                </section>

                <section class="card overflow-hidden p-0" aria-labelledby="demand-heading">
                    <h2 id="demand-heading" class="border-b border-border-soft p-4 text-base font-semibold text-title">{{ __('Who wants it') }}</h2>
                    <div class="overflow-x-auto">
                        <table class="trend-table">
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Customer') }}</th>
                                    <th scope="col">{{ __('Sets wanted') }}</th>
                                    <th scope="col">{{ __('Target price') }}</th>
                                    <th scope="col">{{ __('Pieces ordered') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($demand['interests'] as $interest)
                                    <tr>
                                        <td><a href="{{ route('user.commerce.customers.show', $interest->customer_id) }}" class="font-medium text-title hover:underline">{{ $interest->customer?->contact?->name ?? __('Customer') }}</a></td>
                                        <td>{{ $interest->sets !== null ? number_format($interest->sets) : __('Vote only') }}</td>
                                        <td>{{ $interest->target_price !== null ? $interest->currency.' '.\App\Modules\Commerce\Services\OrderMoney::decimal(\App\Modules\Commerce\Services\OrderMoney::minor($interest->target_price)) : '–' }}</td>
                                        <td>{{ number_format($demand['pieces_by_contact'][$interest->customer?->contact_id] ?? 0) }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="4" class="text-center">{{ __('Nobody has voted yet.') }}</td></tr>
                                @endforelse
                            </tbody>
                            @if($demand['sets'] > 0)
                                <tfoot>
                                    <tr>
                                        <th scope="row">{{ __('Total possible demand') }}</th>
                                        <td colspan="3">{{ trans_choice(':count set|:count sets', $demand['sets'], ['count' => number_format($demand['sets'])]) }}</td>
                                    </tr>
                                </tfoot>
                            @endif
                        </table>
                    </div>
                </section>
            </div>

            <div class="min-w-0 space-y-5">
                @if($published)
                    <section class="card space-y-4 p-4" aria-labelledby="progress-heading">
                        <h2 id="progress-heading" class="text-base font-semibold text-title">{{ __('Progress') }}</h2>
                        @if($canManage)
                            <form method="POST" action="{{ route('user.commerce.trend-lab.advance', $idea->id) }}" class="space-y-4">
                                @csrf
                                <div>
                                    <label class="form-label" for="stage">{{ __('Step') }}</label>
                                    <select id="stage" name="stage" class="form-input">
                                        @foreach($stages as $key => $label)
                                            <option value="{{ $key }}" @selected(old('stage', $idea->stage) === $key)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div>
                                    <label class="form-label" for="message">{{ __('Note for customers') }}</label>
                                    <textarea id="message" name="message" rows="3" maxlength="500" class="form-input" placeholder="{{ __('The first sample is ready…') }}">{{ old('message') }}</textarea>
                                </div>
                                <div class="flex items-start justify-between gap-4">
                                    <p class="text-sm text-title">{{ __('Tell everyone who voted or wants to buy') }}</p>
                                    <x-forms.switch name="notify" :checked="true" unchecked-value="0" :title="__('Tell everyone who voted or wants to buy')" />
                                </div>
                                <button type="submit" class="btn btn-primary">{{ __('Save progress') }}</button>
                            </form>
                        @else
                            <span class="trend-stage trend-stage-{{ $idea->stage }}">{{ $stages[$idea->stage] }}</span>
                        @endif
                        @if($idea->updates->isNotEmpty())
                            <ol class="space-y-3 border-t border-border-soft pt-4">
                                @foreach($idea->updates as $update)
                                    <li class="text-sm">
                                        <p class="font-medium text-title">{{ $stages[$update->stage] }} <span class="font-normal text-body">· {{ $update->created_at->local()->format('M j, Y') }}@if($update->notified) · {{ __('customers told') }}@endif</span></p>
                                        @if($update->message)<p class="whitespace-pre-line break-words text-body">{{ $update->message }}</p>@endif
                                    </li>
                                @endforeach
                            </ol>
                        @endif
                    </section>
                @endif

                @if($canManage)
                    <form method="POST" action="{{ route('user.commerce.trend-lab.update', $idea->id) }}" enctype="multipart/form-data" class="card space-y-4 p-4">
                        @csrf
                        @method('PUT')
                        <h2 class="text-base font-semibold text-title">{{ __('Edit') }}</h2>
                        <div>
                            <label class="form-label" for="product">{{ __('Product made from this idea') }}</label>
                            <input id="product" type="text" name="product" value="{{ old('product', $idea->product?->slug) }}" maxlength="500" class="form-input" placeholder="{{ __('Paste its store link or type its SKU') }}">
                            <p class="mt-1 text-xs text-body">{{ $idea->product ? __('Linked to :name. Customers can open it from the idea.', ['name' => $idea->product->name]) : __('Customers can then order it, and paid orders are counted here.') }}</p>
                            @error('product')<p class="mt-1 text-xs text-error">{{ $message }}</p>@enderror
                        </div>
                        @include('commerce::user.trend-lab.partials.fields', ['idea' => $idea])
                        <button type="submit" class="btn btn-primary">{{ __('Save') }}</button>
                    </form>
                @endif
            </div>
        </div>
    </div>
</x-layouts.user>
