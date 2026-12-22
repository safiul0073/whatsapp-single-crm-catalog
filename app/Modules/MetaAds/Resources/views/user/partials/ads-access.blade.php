@if (! $context['connected'])
    <section class="section-card mt-6 flex flex-wrap items-center justify-between gap-4" data-meta-ads-access="connect">
        <div class="flex items-start gap-3.5">
            <span class="grid h-11 w-11 shrink-0 place-items-center rounded-md bg-primary/10 text-primary">
                <i class="ph ph-plugs-connected text-xl"></i>
            </span>
            <div>
                <h3 class="heading-5">{{ __('Connect your Meta Business to create ads') }}</h3>
                <p class="mt-1 text-sm text-body">{{ __('Ads run from your own Meta ad account and Facebook Page.') }}</p>
            </div>
        </div>
        <a href="{{ route('user.channels.index') }}" class="btn btn-primary">{{ __('Go to Channels') }}</a>
    </section>
@elseif (! $context['can_manage'])
    <section class="section-card mt-6 flex flex-wrap items-center justify-between gap-4" data-meta-ads-access="reconnect">
        <div class="flex items-start gap-3.5">
            <span class="grid h-11 w-11 shrink-0 place-items-center rounded-md bg-warning/15 text-warning">
                <i class="ph ph-lock-key-open text-xl"></i>
            </span>
            <div>
                <h3 class="heading-5">{{ __('Allow ad management') }}</h3>
                <p class="mt-1 text-sm text-body">{{ __('Your Meta connection can read ad results but not create ads. Reconnect Meta and allow "Manage ads" for your ad account and Page.') }}</p>
            </div>
        </div>
        <a href="{{ route('user.meta-social.business.show') }}" class="btn btn-primary">{{ __('Reconnect Meta') }}</a>
    </section>
@elseif ($context['ad_accounts'] === [])
    <section class="section-card mt-6 flex flex-wrap items-center justify-between gap-4" data-meta-ads-access="accounts">
        <div class="flex items-start gap-3.5">
            <span class="grid h-11 w-11 shrink-0 place-items-center rounded-md bg-warning/15 text-warning">
                <i class="ph ph-wallet text-xl"></i>
            </span>
            <div>
                <h3 class="heading-5">{{ __('No ad accounts selected') }}</h3>
                <p class="mt-1 text-sm text-body">{{ __('Choose the ad account to pay for ads from your Meta Business assets.') }}</p>
            </div>
        </div>
        <a href="{{ route('user.meta-social.business.show') }}" class="btn btn-primary">{{ __('Manage assets') }}</a>
    </section>
@endif
