<x-layouts.user :title="__('Alert settings')">
    @php
        $channels = ['on' => __('Alert me'), 'sound' => __('Sound'), 'vibrate' => __('Vibrate'), 'push' => __('Push')];
        $push = [
            'key' => $pushKey,
            'worker' => url('owner-alerts-sw.js'),
            'scope' => rtrim(url('/'), '/').'/',
            'push' => route('user.system-notifications.push.subscribe'),
            'test' => route('user.system-notifications.push.test'),
            'labels' => ['failed' => __('That did not work. Please try again.'), 'tested' => __('Sent. If this page stays in front, open another tab to see it.')],
        ];
    @endphp
    <div class="mx-auto max-w-3xl space-y-5">
        <header>
            <a href="{{ route('user.system-notifications.index') }}" class="inline-flex items-center gap-1 text-sm font-semibold text-primary"><i class="ph ph-arrow-left"></i> {{ __('Notifications') }}</a>
            <h1 class="heading-3 mt-2 font-bold text-title">{{ __('Alert settings') }}</h1>
            <p class="mt-1 text-sm text-body">{{ __('Choose what you want to hear about. These settings are only for you.') }}</p>
        </header>

        <section class="card p-4" aria-labelledby="this-device-heading" x-data="alertSettings(@js($push))">
            <h2 id="this-device-heading" class="text-base font-semibold text-title">{{ __('Alerts on this device') }}</h2>
            <p class="mt-1 text-sm text-body" x-show="state === 'checking'">{{ __('Checking…') }}</p>
            <p class="mt-1 text-sm text-body" x-show="state === 'off'" x-cloak>{{ __('Turn on push to get alerts when this page is closed.') }}</p>
            <p class="mt-1 text-sm font-medium text-success" x-show="state === 'on'" x-cloak>{{ __('Push is on for this browser.') }}</p>
            <p class="mt-1 text-sm text-body" x-show="state === 'blocked'" x-cloak>{{ __('Notifications are blocked for this site. Allow them in your browser settings, then reload this page.') }}</p>
            <p class="mt-1 text-sm text-body" x-show="state === 'unsupported'" x-cloak>{{ __('This browser cannot receive push. On a phone, use the store owner app.') }}</p>
            <p class="mt-1 text-sm text-body" x-show="state === 'unset'" x-cloak>{{ __('Browser push is not set up on this platform yet. Pop-ups and sound still work while a page is open.') }}</p>
            <div class="mt-3 flex flex-wrap gap-2">
                <button type="button" class="btn btn-primary" x-show="state === 'off'" x-cloak :disabled="busy" x-on:click="turnOn()"><i class="ph ph-bell-ringing"></i> {{ __('Turn on push') }}</button>
                <button type="button" class="btn btn-soft-primary" x-show="state === 'on'" x-cloak :disabled="busy" x-on:click="test()">{{ __('Send a test') }}</button>
                <button type="button" class="btn btn-soft-error" x-show="state === 'on'" x-cloak :disabled="busy" x-on:click="turnOff()">{{ __('Turn off push') }}</button>
                <button type="button" class="btn btn-soft-primary" x-on:click="tryHere()"><i class="ph ph-speaker-high"></i> {{ __('Try sound and vibration') }}</button>
            </div>
            <p class="mt-2 text-sm text-body" role="status" x-text="note"></p>
        </section>

        <form method="POST" action="{{ route('user.system-notifications.settings.update') }}" class="card overflow-hidden p-0">
            @csrf
            @method('PUT')
            <ul class="divide-y divide-border-soft">
                @foreach ($types as $type => $item)
                    <li class="alert-setting" x-data="{ on: @js($preferences[$type]['on']) }">
                        <div class="flex min-w-0 flex-1 items-start gap-3">
                            <i class="ph {{ $item['icon'] }} mt-0.5 text-xl text-primary"></i>
                            <div class="min-w-0">
                                <h3 class="text-sm font-semibold text-title">{{ $item['label'] }}</h3>
                                <p class="text-xs text-body">{{ $item['hint'] }}</p>
                            </div>
                        </div>
                        <div class="alert-setting-options" role="group" aria-label="{{ $item['label'] }}">
                            @foreach ($channels as $channel => $label)
                                <label class="alert-setting-option" @if ($channel !== 'on') :class="on || 'opacity-40'" @endif>
                                    <input type="checkbox" class="alert-setting-check" name="alerts[{{ $type }}][{{ $channel }}]" value="1" @checked($preferences[$type][$channel]) @if ($channel === 'on') x-model="on" @endif>
                                    <span>{{ $label }}</span>
                                </label>
                            @endforeach
                        </div>
                    </li>
                @endforeach
            </ul>
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-border-soft p-4">
                <p class="text-xs text-body">{{ __('iPhones do not vibrate for web pages. Push also goes to the store owner app.') }}</p>
                <button type="submit" class="btn btn-primary">{{ __('Save') }}</button>
            </div>
        </form>
    </div>
</x-layouts.user>
