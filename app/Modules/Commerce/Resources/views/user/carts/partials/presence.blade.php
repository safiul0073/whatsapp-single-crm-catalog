@if($presence['online'])
    <span class="live-chat-online mt-1"><i class="ph-fill ph-circle" aria-hidden="true"></i> {{ __('Online now') }}</span>
@else
    <span class="mt-1 block text-xs text-neutral-500">{{ __('Offline') }}@if($presence['last_seen']) · {{ __('last seen :time', ['time' => $presence['last_seen']->diffForHumans()]) }}@endif</span>
@endif
