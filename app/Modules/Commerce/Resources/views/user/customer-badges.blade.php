@php
    $input = 'w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:border-emerald-500 focus:ring-emerald-500 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100';
    $label = 'block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1';
    $card = 'rounded-2xl bg-white dark:bg-slate-900 p-5 shadow-xs';
    $primary = 'inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-500 transition';
    $ghost = 'inline-flex items-center gap-1.5 rounded-xl bg-slate-100 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-200 transition';
    $canManage = auth()->user()->can('commerce.badges.manage');
    $form = $editing;
    $value = fn (string $key, mixed $default = null) => old($key, $form ? $form->{$key} : $default);
    $amount = fn (mixed $v): string => $v === null ? '' : rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
    $iconLabel = fn (string $name): string => $name === 'sketch-logo' ? __('Diamond') : __(str($name)->headline()->toString());
    $targets = function ($b) use ($currency): array {
        $list = [];
        if ($b->min_orders !== null) {
            $list[] = trans_choice(':count delivered order|:count delivered orders', $b->min_orders);
        }
        if ($b->min_spend !== null) {
            $list[] = __(':amount paid', ['amount' => $currency.' '.number_format((float) $b->min_spend, 2)]);
        }
        if ($b->min_referrals !== null) {
            $list[] = trans_choice(':count successful referral|:count successful referrals', $b->min_referrals);
        }

        return $list;
    };
    $benefits = function ($b) use ($currency): array {
        $list = [];
        if ($b->discount_type === 'percentage') {
            $list[] = __(':value% off', ['value' => (float) $b->discount_value]).($b->max_discount !== null ? ' '.__('(max :amount)', ['amount' => $currency.' '.number_format((float) $b->max_discount, 2)]) : '');
        } elseif ($b->discount_type === 'fixed') {
            $list[] = __(':amount off', ['amount' => $currency.' '.number_format((float) $b->discount_value, 2)]);
        }
        if ($b->discount_type !== 'none' && $b->discount_min_order !== null) {
            $list[] = __('on orders from :amount', ['amount' => $currency.' '.number_format((float) $b->discount_min_order, 2)]);
        }
        if ($b->discount_type !== 'none' && $b->applies_to !== 'all') {
            $list[] = $b->applies_to === 'retail' ? __('retail items only') : __('wholesale items only');
        }
        if ($b->free_shipping) {
            $list[] = $b->free_shipping_min_order !== null ? __('Free shipping from :amount', ['amount' => $currency.' '.number_format((float) $b->free_shipping_min_order, 2)]) : __('Free shipping');
        }

        return $list;
    };
@endphp
<x-layouts.user :title="__('Customer Badges')">
    <div class="space-y-6" x-data="{ discountType: {{ Js::from((string) $value('discount_type', 'none')) }}, freeShipping: {{ Js::from((bool) $value('free_shipping', false)) }}, color: {{ Js::from((string) $value('color', '#9CA3AF')) }}, icon: {{ Js::from((string) $value('icon', $nextIcon)) }} }">
        <header class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-center gap-3">
                <span class="grid size-11 place-items-center rounded-2xl bg-emerald-600 text-white shadow-md shadow-emerald-600/20">
                    <i class="ph ph-medal text-2xl"></i>
                </span>
                <div>
                    <h1 class="text-xl font-bold text-slate-900 dark:text-white">{{ __('Customer Badges') }}</h1>
                    <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">{{ __('Customers move up to a higher badge when they reach its targets, and get its benefits on every order. Badges never go down.') }}</p>
                </div>
            </div>
        </header>

        @if(session('success'))
            <div class="rounded-2xl bg-emerald-500/10 p-4 text-xs font-medium text-emerald-800 dark:text-emerald-300 flex items-center gap-2.5"><i class="ph ph-check-circle text-lg text-emerald-600"></i><span>{{ session('success') }}</span></div>
        @endif
        @if($errors->any())
            <div role="alert" class="rounded-2xl bg-rose-500/10 p-4 text-xs font-medium text-rose-800 dark:text-rose-300">
                <ul class="list-disc pl-5 space-y-0.5">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            </div>
        @endif

        <section class="space-y-3">
            @forelse($badges as $b)
                <div class="{{ $card }} flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex items-start gap-3">
                        <span class="mt-0.5 grid size-10 shrink-0 place-items-center rounded-full text-white shadow-xs" x-data :style="{ backgroundColor: '{{ $b->color }}' }"><i class="ph ph-{{ $b->icon }} text-xl"></i></span>
                        <div>
                            <p class="text-sm font-bold text-slate-900 dark:text-white">
                                {{ $b->name }}
                                <span class="ms-1 text-xs font-medium text-slate-400">{{ __('Level :rank', ['rank' => $b->rank]) }}</span>
                                @unless($b->active)<span class="ms-1 rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-500 dark:bg-slate-800">{{ __('Off') }}</span>@endunless
                            </p>
                            <p class="mt-1 text-xs text-slate-600 dark:text-slate-300">
                                <span class="font-semibold">{{ __('Earned by:') }}</span>
                                @if($b->isStarting())
                                    {{ __('every customer (starting badge)') }}
                                @else
                                    {{ implode($b->match === 'all' ? ' '.__('and').' ' : ' '.__('or').' ', $targets($b)) }}
                                @endif
                            </p>
                            <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-300"><span class="font-semibold">{{ __('Benefits:') }}</span> {{ $benefits($b) === [] ? __('badge only') : implode(', ', $benefits($b)) }}</p>
                            <p class="mt-0.5 text-xs text-slate-400">{{ trans_choice(':count customer holds this badge|:count customers hold this badge', $b->holders_count) }}</p>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        @if($canMessage && $b->holders_count > 0)
                            <a href="{{ route('user.campaigns.create', ['audience_type' => 'badges', 'audience_ids' => [$b->id]]) }}" class="{{ $ghost }}"><i class="ph ph-megaphone"></i>{{ __('Message these customers') }}</a>
                        @endif
                        @if($canManage)
                            <a href="{{ route('user.commerce.badges.index', ['edit' => $b->id]) }}" class="{{ $ghost }}"><i class="ph ph-pencil-simple"></i>{{ __('Edit') }}</a>
                            <form method="POST" action="{{ route('user.commerce.badges.toggle', $b->id) }}">@csrf<button class="{{ $ghost }}">{{ $b->active ? __('Turn off') : __('Turn on') }}</button></form>
                            <form method="POST" action="{{ route('user.commerce.badges.destroy', $b->id) }}" data-confirm="{{ __('Delete this badge? Customers holding it move to the best badge they still have.') }}">@csrf @method('DELETE')<button class="inline-flex rounded-xl bg-rose-500/10 px-3 py-1.5 text-xs font-semibold text-rose-700" aria-label="{{ __('Delete') }}"><i class="ph ph-trash"></i></button></form>
                        @endif
                    </div>
                </div>
            @empty
                <div class="{{ $card }} text-center text-xs text-slate-400">{{ __('No badges yet. Start with a badge without targets (e.g. Silver) that every customer gets, then add higher levels like Gold.') }}</div>
            @endforelse
        </section>

        @if($canManage)
            <form method="POST" action="{{ $form ? route('user.commerce.badges.update', $form->id) : route('user.commerce.badges.store') }}" class="{{ $card }} space-y-5">
                @csrf
                @if($form) @method('PUT') @endif
                <div class="flex items-center justify-between">
                    <h2 class="text-sm font-bold text-slate-900 dark:text-white">{{ $form ? __('Edit :badge', ['badge' => $form->name]) : __('Add a badge') }}</h2>
                    @if($form)<a href="{{ route('user.commerce.badges.index') }}" class="text-xs font-semibold text-slate-500 hover:underline">{{ __('Cancel') }}</a>@endif
                </div>

                <div class="grid gap-3 sm:grid-cols-6">
                    <div class="sm:col-span-2"><label class="{{ $label }}" for="badge-name">{{ __('Name') }}</label><input id="badge-name" name="name" required maxlength="60" value="{{ $value('name') }}" class="{{ $input }}" placeholder="{{ __('e.g. Gold') }}"></div>
                    <div><label class="{{ $label }}" for="badge-rank">{{ __('Level') }}</label><input id="badge-rank" type="number" min="1" max="1000" name="rank" required value="{{ $value('rank', $nextRank) }}" class="{{ $input }}"><p class="mt-1 text-[11px] text-slate-400">{{ __('Higher is better.') }}</p></div>
                    <div><label class="{{ $label }}" for="badge-color">{{ __('Colour') }}</label><input id="badge-color" type="color" name="color" x-model="color" class="h-10 w-full cursor-pointer rounded-xl border border-slate-200 bg-white p-1 dark:border-slate-700 dark:bg-slate-950"></div>
                    <div class="sm:col-span-2"><label class="{{ $label }}" for="badge-description">{{ __('Short description (shown to customers)') }}</label><input id="badge-description" name="description" maxlength="500" value="{{ $value('description') }}" class="{{ $input }}"></div>
                </div>

                <fieldset>
                    <legend class="{{ $label }}">{{ __('Icon (shown on the customer\'s profile picture)') }}</legend>
                    <div class="flex flex-wrap gap-2">
                        @foreach($icons as $iconName)
                            <label class="cursor-pointer" title="{{ $iconLabel($iconName) }}">
                                <input type="radio" name="icon" value="{{ $iconName }}" x-model="icon" class="peer sr-only" aria-label="{{ $iconLabel($iconName) }}">
                                <span class="grid size-10 place-items-center rounded-full border border-slate-200 text-slate-500 peer-focus-visible:ring-2 peer-focus-visible:ring-emerald-500 dark:border-slate-700 dark:text-slate-300" :class="icon === '{{ $iconName }}' && 'text-white! border-transparent!'" :style="icon === '{{ $iconName }}' ? { backgroundColor: color } : {}"><i class="ph ph-{{ $iconName }} text-xl"></i></span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>

                <fieldset class="space-y-3">
                    <legend class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ __('Targets to earn this badge') }}</legend>
                    <p class="text-xs text-slate-500">{{ __('Leave every target empty for the starting badge all customers get. Only delivered orders count; refunded amounts are taken off the paid total.') }}</p>
                    <div class="grid gap-3 sm:grid-cols-4">
                        <div><label class="{{ $label }}" for="badge-min-orders">{{ __('Delivered orders') }}</label><input id="badge-min-orders" type="number" min="1" name="min_orders" value="{{ $value('min_orders') }}" class="{{ $input }}"></div>
                        <div><label class="{{ $label }}" for="badge-min-spend">{{ __('Total paid') }} ({{ $currency }})</label><input id="badge-min-spend" type="number" step="0.01" min="0" name="min_spend" value="{{ $amount($value('min_spend')) }}" class="{{ $input }}"></div>
                        <div><label class="{{ $label }}" for="badge-min-referrals">{{ __('Successful referrals') }}</label><input id="badge-min-referrals" type="number" min="1" name="min_referrals" value="{{ $value('min_referrals') }}" class="{{ $input }}"></div>
                        <div><label class="{{ $label }}" for="badge-match">{{ __('Customer must reach') }}</label><select id="badge-match" name="match" class="{{ $input }}"><option value="any" @selected($value('match', 'any') === 'any')>{{ __('Any one target') }}</option><option value="all" @selected($value('match') === 'all')>{{ __('All targets') }}</option></select></div>
                    </div>
                </fieldset>

                <fieldset class="space-y-3">
                    <legend class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ __('Benefits on orders') }}</legend>
                    <div class="grid gap-3 sm:grid-cols-5">
                        <div><label class="{{ $label }}" for="badge-discount-type">{{ __('Discount') }}</label><select id="badge-discount-type" name="discount_type" x-model="discountType" class="{{ $input }}"><option value="none">{{ __('No discount') }}</option><option value="percentage">{{ __('Percent off') }}</option><option value="fixed">{{ __('Fixed amount off') }}</option></select></div>
                        <div x-show="discountType !== 'none'"><label class="{{ $label }}" for="badge-discount-value"><span x-text="discountType === 'percentage' ? '{{ __('Percent') }}' : '{{ __('Amount') }} ({{ $currency }})'"></span></label><input id="badge-discount-value" type="number" step="0.01" min="0" name="discount_value" value="{{ $amount($value('discount_value')) }}" class="{{ $input }}"></div>
                        <div x-show="discountType === 'percentage'"><label class="{{ $label }}" for="badge-max-discount">{{ __('Max discount') }} ({{ $currency }})</label><input id="badge-max-discount" type="number" step="0.01" min="0" name="max_discount" value="{{ $amount($value('max_discount')) }}" class="{{ $input }}" placeholder="{{ __('No limit') }}"></div>
                        <div x-show="discountType !== 'none'"><label class="{{ $label }}" for="badge-discount-min">{{ __('Minimum order') }} ({{ $currency }})</label><input id="badge-discount-min" type="number" step="0.01" min="0" name="discount_min_order" value="{{ $amount($value('discount_min_order')) }}" class="{{ $input }}" placeholder="{{ __('None') }}"></div>
                        <div x-show="discountType !== 'none'"><label class="{{ $label }}" for="badge-applies-to">{{ __('Applies to') }}</label><select id="badge-applies-to" name="applies_to" class="{{ $input }}">@foreach(['all' => __('All items'), 'retail' => __('Retail items'), 'wholesale' => __('Wholesale items')] as $k => $text)<option value="{{ $k }}" @selected($value('applies_to', 'all') === $k)>{{ $text }}</option>@endforeach</select></div>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-5 items-end">
                        <label class="flex items-center gap-2 text-xs font-semibold text-slate-700 dark:text-slate-200 sm:col-span-1"><input type="checkbox" name="free_shipping" value="1" x-model="freeShipping" class="rounded border-slate-300 text-emerald-600">{{ __('Free shipping') }}</label>
                        <div x-show="freeShipping"><label class="{{ $label }}" for="badge-free-min">{{ __('From order of') }} ({{ $currency }})</label><input id="badge-free-min" type="number" step="0.01" min="0" name="free_shipping_min_order" value="{{ $amount($value('free_shipping_min_order')) }}" class="{{ $input }}" placeholder="{{ __('Any order') }}"></div>
                    </div>
                    <p class="text-xs text-slate-500">{{ __('The badge discount is taken first; a coupon then applies to what is left.') }}</p>
                </fieldset>

                <div class="flex items-center justify-between">
                    <label class="flex items-center gap-1.5 text-xs"><input type="checkbox" name="active" value="1" @checked($value('active', true)) class="rounded border-slate-300 text-emerald-600">{{ __('Active') }}</label>
                    <button class="{{ $primary }}"><i class="ph ph-floppy-disk"></i>{{ $form ? __('Save badge') : __('Add badge') }}</button>
                </div>
            </form>
        @endif
    </div>
</x-layouts.user>
