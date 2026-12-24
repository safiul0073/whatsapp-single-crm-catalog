<aside class="live-chat-profile" x-show="chat !== null" x-cloak aria-label="{{ __('Customer profile') }}">
    <header class="live-chat-head xl:hidden!">
        <button type="button" class="live-chat-icon" x-on:click="pane = 'chat'" aria-label="{{ __('Back to chat') }}"><i class="ph ph-arrow-left"></i></button>
        <h2 class="text-sm font-semibold text-title">{{ __('Customer profile') }}</h2>
    </header>
    <div class="min-h-0 flex-1 space-y-4 overflow-y-auto p-4">
        <div class="flex items-center gap-3">
            <span class="live-chat-avatar" :data-tone="tone(chat)" :data-online="chat?.online"><span x-text="initials(chat)"></span></span>
            <div class="min-w-0">
                <p class="truncate font-semibold text-title" x-text="nameOf(chat)"></p>
                <p class="truncate text-xs text-body" x-text="profile?.location || ''"></p>
            </div>
            <span class="live-sales-cart-count ml-auto" x-show="profile?.badge" x-text="profile?.badge"></span>
        </div>
        <p class="live-sales-error" x-show="profileError"><i class="ph ph-warning-circle"></i> <span x-text="profileError"></span></p>
        <p class="text-sm text-body" x-show="!profile && !profileError">{{ __('Loading…') }}</p>

        <template x-if="profile">
            <div class="space-y-4">
                <div class="space-y-1 text-sm" x-show="profile.phone || profile.email">
                    <a class="live-chat-contact" x-show="profile.phone" :href="'tel:' + profile.phone"><i class="ph ph-phone"></i><span x-text="profile.phone"></span></a>
                    <a class="live-chat-contact" x-show="profile.email" :href="'mailto:' + profile.email"><i class="ph ph-envelope-simple"></i><span class="truncate" x-text="profile.email"></span></a>
                    @if ($canManage)
                        <button type="button" class="btn btn-sm btn-soft-primary" x-show="profile.email" x-on:click="pane = 'chat'; tab = 'chat'; openPanel('email')"><i class="ph ph-envelope-simple"></i> {{ __('Write an email') }}</button>
                    @endif
                </div>

                @if ($canManage)
                    <form class="live-sales-section" x-show="!profile.customer_id" x-on:submit.prevent="saveGuest()">
                        <h3 class="text-sm font-semibold text-title">{{ __('Save this guest') }}</h3>
                        <p class="text-xs text-body">{{ __('Add a name and a phone number or email to keep notes, follow-ups and categories.') }}</p>
                        <input type="text" class="form-input" x-model="guest.name" maxlength="150" required placeholder="{{ __('Name') }}" aria-label="{{ __('Name') }}">
                        <input type="tel" class="form-input" x-model="guest.phone" maxlength="32" placeholder="{{ __('Phone, e.g. +14155552671') }}" aria-label="{{ __('Phone') }}">
                        <input type="email" class="form-input" x-model="guest.email" maxlength="255" placeholder="{{ __('Email') }}" aria-label="{{ __('Email') }}">
                        <button type="submit" class="btn btn-primary btn-sm w-full" :disabled="saving">{{ __('Save customer') }}</button>
                    </form>
                @endif

                <dl class="live-chat-facts">
                    <div><dt>{{ __('First visit') }}</dt><dd x-text="profile.first_seen || '—'"></dd></div>
                    <div><dt>{{ __('Days visited') }}</dt><dd x-text="profile.days_visited"></dd></div>
                    <div><dt>{{ __('Came from') }}</dt><dd x-text="profile.source"></dd></div>
                    <div><dt>{{ __('On site now') }}</dt><dd x-text="chat?.online ? duration(liveVisitor(chat.id)?.on_site_seconds) : '—'"></dd></div>
                </dl>

                <section x-show="profile.customer_id">
                    <h3 class="live-chat-title">{{ __('Categories') }}</h3>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach ($categoryNames as $name)
                            <button type="button" class="live-chat-tag" :aria-pressed="hasCategory(@js($name))" @if ($canManage) x-on:click="toggleCategory(@js($name))" :disabled="saving" @else disabled @endif>{{ $name }}</button>
                        @endforeach
                    </div>
                </section>

                <template x-if="profile.crm">
                    <section class="space-y-2">
                        <h3 class="live-chat-title">{{ __('Follow-ups') }}</h3>
                        <template x-for="task in profile.crm.tasks" :key="task.id">
                            <div class="flex items-center gap-2 rounded-md border border-border-soft p-2.5">
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-medium text-title" x-text="task.title"></p>
                                    <p class="text-xs" :class="task.overdue ? 'text-error' : 'text-body'" x-text="fullTime(task.due_at)"></p>
                                </div>
                                @if ($canCrm)
                                    <button type="button" class="live-chat-icon" x-on:click="completeFollowUp(task)" :disabled="saving" aria-label="{{ __('Mark as done') }}" title="{{ __('Mark as done') }}"><i class="ph ph-check"></i></button>
                                @endif
                            </div>
                        </template>
                        <p class="text-xs text-body" x-show="!profile.crm.tasks.length">{{ __('No follow-ups planned.') }}</p>
                        @if ($canCrm)
                            <form class="space-y-2" x-on:submit.prevent="addFollowUp()">
                                <div class="flex flex-wrap gap-1.5">
                                    @foreach ([1 => __('Tomorrow'), 3 => __('3 days'), 7 => __('1 week'), 30 => __('30 days')] as $days => $label)
                                        <button type="button" class="live-chat-tag" x-on:click="followUpIn({{ $days }})">{{ $label }}</button>
                                    @endforeach
                                </div>
                                <input type="datetime-local" class="form-input" x-model="followUp.due_at" aria-label="{{ __('Follow-up date') }}">
                                <input type="text" class="form-input" x-model="followUp.title" maxlength="255" placeholder="{{ __('What is it about? (optional)') }}" aria-label="{{ __('Follow-up title') }}">
                                <button type="submit" class="btn btn-sm btn-soft-primary w-full" :disabled="saving || !followUp.due_at">{{ __('Add follow-up') }}</button>
                            </form>
                        @endif
                    </section>
                </template>

                @if ($canCrm)
                    <form class="space-y-2" x-show="profile.contact_id" x-on:submit.prevent="addNote()">
                        <h3 class="live-chat-title">{{ __('Private note') }}</h3>
                        <textarea class="form-input resize-none" rows="2" maxlength="5000" x-model="note" placeholder="{{ __('Only your team can see this') }}" aria-label="{{ __('Private note') }}"></textarea>
                        <button type="submit" class="btn btn-sm btn-soft-primary w-full" :disabled="saving || !note.trim()">{{ __('Save note') }}</button>
                    </form>
                @endif

                <template x-if="profile.orders">
                    <section>
                        <h3 class="live-chat-title">{{ __('Orders') }}</h3>
                        <p class="text-sm text-body"><b class="text-title" x-text="profile.orders.count"></b> {{ __('sold') }} <span x-show="profile.orders.spent.length" x-text="'· ' + profile.orders.spent.join(' + ')"></span> <span class="text-error" x-show="profile.orders.unpaid" x-text="'· ' + profile.orders.unpaid + ' ' + @js(__('waiting for payment'))"></span></p>
                        <ul class="mt-2 divide-y divide-border-soft">
                            <template x-for="order in profile.orders.recent" :key="order.number">
                                <li><a :href="order.url" class="flex items-center justify-between gap-2 py-2 text-sm hover:text-primary">
                                    <span class="min-w-0"><span class="block truncate font-medium text-title" x-text="order.number"></span><span class="text-xs text-body" x-text="order.at + ' · ' + order.status"></span></span>
                                    <span class="shrink-0 tabular-nums" x-text="order.total"></span>
                                </a></li>
                            </template>
                        </ul>
                    </section>
                </template>

                <section x-show="profile.products.length">
                    <h3 class="live-chat-title">{{ __('Products viewed') }}</h3>
                    <ul class="space-y-2">
                        <template x-for="product in profile.products" :key="product.id">
                            <li class="flex items-center gap-2 text-sm">
                                <span class="live-sales-cart-thumb !size-9"><img x-show="product.image" :src="product.image" alt="" class="size-full object-cover"><i x-show="!product.image" class="ph ph-image"></i></span>
                                <span class="truncate text-title" x-text="product.name"></span>
                            </li>
                        </template>
                    </ul>
                </section>

                <details>
                    <summary class="live-chat-title cursor-pointer">{{ __('Pages visited') }}</summary>
                    <ul class="space-y-1.5 text-xs">
                        <template x-for="(view, i) in profile.pages" :key="i">
                            <li class="flex justify-between gap-3"><span class="truncate text-title" :title="view.path" x-text="pageName(view.path)"></span><span class="shrink-0 text-body" x-text="view.at"></span></li>
                        </template>
                    </ul>
                </details>

                <template x-if="profile.crm">
                    <section>
                        <h3 class="live-chat-title">{{ __('Notes, WhatsApp and activity') }}</h3>
                        <ul class="space-y-3">
                            <template x-for="item in profile.crm.timeline" :key="item.id">
                                <li class="text-sm">
                                    <span class="flex justify-between gap-2 text-xs text-body"><span x-text="[item.title, item.actor].filter(Boolean).join(' · ')"></span><span class="shrink-0" x-text="shortTime(item.occurred_at)"></span></span>
                                    <span class="block whitespace-pre-line break-words text-title" x-text="item.description"></span>
                                </li>
                            </template>
                        </ul>
                        <p class="text-xs text-body" x-show="!profile.crm.timeline.length">{{ __('Nothing here yet.') }}</p>
                    </section>
                </template>
            </div>
        </template>
    </div>
</aside>
