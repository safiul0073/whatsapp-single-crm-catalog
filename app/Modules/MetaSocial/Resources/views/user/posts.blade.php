<x-layouts.user :title="__('Page & Instagram posts')">
    @php
        $posts = $context['posts'];
        $publishedCount = $posts->where('status', 'published')->count();
        $scheduledCount = $posts->where('status', 'scheduled')->count();
        $failedCount = $posts->whereIn('status', ['failed', 'partial'])->count();
    @endphp

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0">
            <h2 class="heading-2">{{ __('Page & Instagram posts') }}</h2>
            <p class="m-text mt-1">{{ __('Write a post once and publish it to your Facebook Page and Instagram, now or at a time you choose.') }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('user.meta-social.business.show') }}" class="btn-sm btn-outline"><i class="ph ph-sliders-horizontal text-base"></i> {{ __('Meta assets') }}</a>
            @if ($context['pages'] !== [])
                <a href="{{ route('user.meta-social.posts.create') }}" class="btn-sm btn-primary" data-meta-post-create><i class="ph ph-plus text-base"></i> {{ __('New post') }}</a>
            @endif
        </div>
    </div>

    @if (session('status'))
        <x-ui.alert type="success" class="mt-4">{{ session('status') }}</x-ui.alert>
    @endif
    @if (session('error'))
        <x-ui.alert type="error" class="mt-4">{{ session('error') }}</x-ui.alert>
    @endif
    @if (($errors ?? null)?->any())
        <x-ui.alert type="error" class="mt-4">{{ $errors->first() }}</x-ui.alert>
    @endif

    @if ($context['pages'] === [])
        <section class="section-card mt-6 flex flex-wrap items-center justify-between gap-4" data-meta-posts-empty>
            <div class="flex items-start gap-3.5">
                <span class="grid h-11 w-11 shrink-0 place-items-center rounded-md bg-primary/10 text-primary">
                    <i class="ph ph-facebook-logo text-xl"></i>
                </span>
                <div>
                    <h3 class="heading-5">{{ __('Connect a Facebook Page first') }}</h3>
                    <p class="mt-1 text-sm text-body">{{ __('Connect your Meta Business (or a Messenger Page) to publish posts. Instagram posting uses the Instagram account linked to that Page.') }}</p>
                </div>
            </div>
            <a href="{{ route('user.meta-social.business.show') }}" class="btn btn-primary">{{ __('Connect Meta') }}</a>
        </section>
    @else
        <div class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <x-ui.kpi-card :title="__('Published')" :value="number_format($publishedCount)" icon="ph-check-circle" color="success" />
            <x-ui.kpi-card :title="__('Scheduled')" :value="number_format($scheduledCount)" icon="ph-calendar" />
            <x-ui.kpi-card :title="__('Needs retry')" :value="number_format($failedCount)" icon="ph-warning-circle" color="warning" />
            <x-ui.kpi-card :title="__('Connected Pages / IG')" :value="count($context['pages']).' / '.count($context['instagram_accounts'])" icon="ph-share-network" />
        </div>

        <section class="section-card mt-6" x-data="metaPostsList()">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h3 class="heading-5">{{ __('Posts from this dashboard') }}</h3>
                @if ($posts->isNotEmpty())
                    <div class="flex flex-wrap items-center gap-2">
                        <div class="flex flex-wrap gap-1.5">
                            @foreach (['all' => __('All'), 'published' => __('Published'), 'scheduled' => __('Scheduled'), 'failed' => __('Failed')] as $key => $label)
                                <button
                                    type="button"
                                    class="meta-ad-chip"
                                    :class="statusFilter === '{{ $key }}' ? 'is-active' : ''"
                                    @click="statusFilter = '{{ $key }}'"
                                >{{ $label }}</button>
                            @endforeach
                        </div>
                        <div class="relative w-full sm:w-56">
                            <i class="ph ph-magnifying-glass pointer-events-none absolute start-3 top-1/2 -translate-y-1/2 text-body"></i>
                            <input type="search" x-model="query" class="form-input form-input-sm ps-9" placeholder="{{ __('Search posts…') }}" aria-label="{{ __('Search posts') }}">
                        </div>
                    </div>
                @endif
            </div>

            @if ($posts->isEmpty())
                <div class="mt-4 rounded-md border border-dashed border-border-default bg-bg-soft px-5 py-8 text-center" data-meta-posts-none>
                    <i class="ph ph-note-pencil text-2xl text-body/60"></i>
                    <p class="mt-2 text-sm text-body">{{ __('No posts yet.') }}</p>
                    <a href="{{ route('user.meta-social.posts.create') }}" class="btn-sm btn-primary mt-3"><i class="ph ph-plus text-base"></i> {{ __('Create your first post') }}</a>
                </div>
            @else
                <div class="mt-4 overflow-x-auto rounded-md border border-border-soft">
                    <table class="w-full min-w-[780px] border-collapse text-left text-sm">
                        <thead>
                            <tr class="border-b border-border-soft bg-section">
                                <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Post') }}</th>
                                <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Where') }}</th>
                                <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('When') }}</th>
                                <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Status') }}</th>
                                <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-body">{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($posts as $post)
                                @php
                                    $filterBucket = in_array($post->status, ['failed', 'partial'], true) ? 'failed' : (string) $post->status;
                                @endphp
                                <tr
                                    class="border-b border-border-soft align-top last:border-0 hover:bg-bg-soft/60"
                                    data-meta-post="{{ $post->id }}"
                                    x-show="matches('{{ $filterBucket }}', @js((string) $post->message.' '.implode(' ', $post->targetList())))"
                                >
                                    <td class="px-4 py-3.5">
                                        <p class="font-medium text-heading">{{ str($post->message)->limit(120) }}</p>
                                        @foreach ((array) $post->errors as $target => $error)
                                            <p class="mt-1.5 rounded bg-error/10 px-2 py-1 text-xs text-error">{{ ucfirst($target) }}: {{ $error }}</p>
                                        @endforeach
                                    </td>
                                    <td class="px-4 py-3.5 whitespace-nowrap">
                                        <div class="flex flex-wrap gap-1">
                                            @foreach ($post->targetList() as $target)
                                                <span class="badge badge-light inline-flex items-center gap-1">
                                                    <i class="ph {{ $target === 'facebook' ? 'ph-facebook-logo' : 'ph-instagram-logo' }} text-xs"></i>
                                                    {{ $target === 'facebook' ? __('Facebook') : __('Instagram') }}
                                                </span>
                                            @endforeach
                                        </div>
                                    </td>
                                    <td class="px-4 py-3.5 text-body whitespace-nowrap">{{ ($post->published_at ?? $post->scheduled_at ?? $post->created_at)?->local()->toDayDateTimeString() }}</td>
                                    <td class="px-4 py-3.5 whitespace-nowrap"><span class="badge {{ $post->statusBadge() }}">{{ $post->statusLabel() }}</span></td>
                                    <td class="px-4 py-3.5">
                                        <div class="flex justify-end gap-1.5">
                                            @if ($post->facebookUrl())
                                                <a href="{{ $post->facebookUrl() }}" target="_blank" rel="noopener" class="btn-sm btn-outline">{{ __('View') }}</a>
                                            @endif
                                            @if ($post->facebook_post_id && auth()->user()?->can('meta-ads.manage'))
                                                <a href="{{ route('user.meta-ads.ads.create') }}" class="btn-sm btn-outline" title="{{ __('Boost this Page post as an ad') }}">
                                                    <i class="ph ph-rocket-launch text-sm"></i> {{ __('Boost') }}
                                                </a>
                                            @endif
                                            @if (in_array($post->status, ['failed', 'partial'], true))
                                                <form method="POST" action="{{ route('user.meta-social.posts.retry', $post) }}">
                                                    @csrf
                                                    <button type="submit" class="btn-sm btn-outline">{{ __('Try again') }}</button>
                                                </form>
                                            @endif
                                            <form method="POST" action="{{ route('user.meta-social.posts.destroy', $post) }}">
                                                @csrf
                                                @method('DELETE')
                                                <button
                                                    type="submit"
                                                    class="btn-sm btn-outline text-error hover:border-error hover:text-error"
                                                    data-confirm
                                                    data-confirm-title="{{ __('Delete this post?') }}"
                                                    data-confirm-message="{{ __('It is removed from your Facebook Page. Instagram posts must be deleted in the Instagram app.') }}"
                                                    data-confirm-button="{{ __('Delete') }}"
                                                    data-confirm-variant="danger"
                                                    data-confirm-icon="ph-trash"
                                                >{{ __('Delete') }}</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <section class="section-card mt-6">
            <div class="border-b border-border-soft pb-3.5">
                <h3 class="heading-5">{{ __('Live on Facebook & Instagram') }}</h3>
                <p class="mt-0.5 text-xs text-body">{{ __('Inspect the latest published posts directly from your connected Page and Instagram Business account.') }}</p>
            </div>

            <form method="GET" action="{{ route('user.meta-social.posts.index') }}" class="mt-4 flex flex-wrap items-end gap-3">
                <input type="hidden" name="recent" value="1">
                <div class="min-w-48">
                    <label for="recent_page" class="form-label mb-1.5">{{ __('Facebook Page') }}</label>
                    <select id="recent_page" name="page_id" class="form-input">
                        @foreach ($context['pages'] as $page)
                            <option value="{{ $page['id'] }}" @selected($pageId === $page['id'])>{{ $page['name'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="min-w-48">
                    <label for="recent_instagram" class="form-label mb-1.5">{{ __('Instagram') }}</label>
                    <select id="recent_instagram" name="instagram_account_id" class="form-input">
                        <option value="">{{ __('None') }}</option>
                        @foreach ($context['instagram_accounts'] as $instagram)
                            <option value="{{ $instagram['id'] }}" @selected($instagramId === $instagram['id'])>{{ $instagram['name'] }}</option>
                        @endforeach
                    </select>
                </div>
                <button type="submit" class="btn-sm btn-outline"><i class="ph ph-arrows-clockwise text-base"></i> {{ __('Show what is live now') }}</button>
            </form>

            @if ($recent)
                @if ($recent['error'])
                    <x-ui.alert type="error" class="mt-4">{{ $recent['error'] }}</x-ui.alert>
                @endif
                <div class="mt-4 grid gap-6 lg:grid-cols-2" data-meta-recent>
                    @foreach (['facebook' => __('On Facebook'), 'instagram' => __('On Instagram')] as $network => $title)
                        @php
                            $identity = $network === 'facebook' ? ($recent['page'] ?? null) : ($recent['instagram_account'] ?? null);
                            $identityLabel = $network === 'facebook'
                                ? ($identity['name'] ?? null)
                                : (filled($identity['username'] ?? null) ? '@'.$identity['username'] : ($identity['name'] ?? null));
                        @endphp
                        <div>
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <h4 class="font-semibold text-heading">{{ $title }}</h4>
                                @if ($identity && $identityLabel)
                                    <span class="badge badge-light inline-flex items-center gap-1.5 text-xs" data-meta-recent-identity="{{ $network }}">
                                        <i class="ph {{ $network === 'facebook' ? 'ph-facebook-logo' : 'ph-instagram-logo' }} text-sm"></i>
                                        <span>{{ $identityLabel }}</span>
                                        <span class="text-body/70">· {{ __('ID: :id', ['id' => $identity['id']]) }}</span>
                                    </span>
                                @endif
                            </div>
                            @forelse ($recent[$network] as $item)
                                <a href="{{ $item['url'] }}" target="_blank" rel="noopener" class="mt-2.5 flex gap-3 rounded-md border border-border-default bg-bg-elevated p-3 text-sm transition hover:border-primary/50">
                                    @if ($item['picture'])
                                        <img src="{{ $item['picture'] }}" alt="" class="h-14 w-14 shrink-0 rounded object-cover">
                                    @endif
                                    <div class="min-w-0 flex-1 space-y-1.5">
                                        <p class="text-heading">{{ $item['message'] ?: __('(no text)') }}</p>
                                        <div class="flex flex-wrap items-center gap-3 text-xs text-body/80">
                                            @if (isset($item['likes_count']) && $item['likes_count'] !== null)
                                                <span class="inline-flex items-center gap-1"><i class="ph ph-thumbs-up"></i> {{ number_format((int) $item['likes_count']) }}</span>
                                            @endif
                                            @if (isset($item['comments_count']) && $item['comments_count'] !== null)
                                                <span class="inline-flex items-center gap-1"><i class="ph ph-chat-circle"></i> {{ number_format((int) $item['comments_count']) }}</span>
                                            @endif
                                            @if (isset($item['shares_count']) && $item['shares_count'] !== null)
                                                <span class="inline-flex items-center gap-1"><i class="ph ph-share-network"></i> {{ number_format((int) $item['shares_count']) }}</span>
                                            @endif
                                            @if (filled($item['created_time'] ?? null))
                                                <span class="inline-flex items-center gap-1"><i class="ph ph-clock"></i> {{ \Illuminate\Support\Carbon::parse($item['created_time'])->diffForHumans() }}</span>
                                            @endif
                                            @if (filled($item['id'] ?? null))
                                                <span class="font-mono text-body/60">{{ __('ID: :id', ['id' => $item['id']]) }}</span>
                                            @endif
                                        </div>
                                    </div>
                                </a>
                            @empty
                                <p class="mt-2 text-sm text-body">{{ __('Nothing to show.') }}</p>
                            @endforelse
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
    @endif
</x-layouts.user>
