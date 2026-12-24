{{-- The call floats over the page, so other customers can be answered while it goes on. --}}
<section x-show="call !== null" x-cloak x-ref="callWindow" class="live-sales-call" :data-size="callSize" :data-media="call?.media" aria-label="{{ __('Call') }}">
    <header class="live-sales-call-head" x-on:pointerdown="dragCall($event)">
        <span class="min-w-0 flex-1">
            <b class="block truncate text-sm font-semibold" x-text="call ? callName() : ''"></b>
            <span class="block text-xs tabular-nums text-white/70" x-text="reconnecting ? @js(__('Reconnecting…')) : (call?.status === 'ringing' ? @js(__('Ringing…')) : (connectedAt ? duration(callSeconds) : @js(__('Connecting…'))))"></span>
        </span>
        <button type="button" class="live-sales-call-btn" x-show="call && chat?.id !== call.visitor.id" x-on:click="openCallChat()" aria-label="{{ __('Open their chat') }}" title="{{ __('Open their chat') }}"><i class="ph ph-chat-circle-dots"></i></button>
        <button type="button" class="live-sales-call-btn" x-on:click="resizeCall(callSize === 'open' ? 'mini' : 'open')" :aria-label="callSize === 'open' ? @js(__('Make smaller')) : @js(__('Make bigger'))" :title="callSize === 'open' ? @js(__('Make smaller')) : @js(__('Make bigger'))"><i class="ph" :class="callSize === 'open' ? 'ph-arrows-in' : 'ph-arrows-out'"></i></button>
    </header>
    <div class="live-sales-call-stage" x-on:pointerdown="dragCall($event)">
        <video x-ref="remoteVideo" class="live-sales-call-remote" autoplay playsinline></video>
        <video x-ref="localVideo" class="live-sales-call-local" :class="mirrored && '-scale-x-100'" autoplay playsinline muted x-show="cameras > 0 && !cameraOff"></video>
        <button type="button" class="btn btn-primary btn-sm absolute inset-x-4 top-1/2" x-show="needsTap" x-on:click="playRemote()">{{ __('Tap to hear the customer') }}</button>
    </div>
    <div class="live-sales-call-bar">
        <button type="button" class="live-sales-call-btn" x-on:click="toggleMute()" x-bind:aria-pressed="muted" :title="muted ? @js(__('Turn microphone on')) : @js(__('Mute'))" aria-label="{{ __('Mute') }}"><i class="ph" :class="muted ? 'ph-microphone-slash' : 'ph-microphone'"></i></button>
        <button type="button" class="live-sales-call-btn" x-show="cameras > 0" x-on:click="toggleCamera()" x-bind:aria-pressed="cameraOff" :title="cameraOff ? @js(__('Turn camera on')) : @js(__('Turn camera off'))" aria-label="{{ __('Camera') }}"><i class="ph" :class="cameraOff ? 'ph-video-camera-slash' : 'ph-video-camera'"></i></button>
        <button type="button" class="live-sales-call-btn" x-show="cameras > 1 && callSize === 'open'" :disabled="switching" x-on:click="switchCamera()" aria-label="{{ __('Switch camera') }}" title="{{ __('Switch camera') }}"><i class="ph ph-camera-rotate"></i></button>
        <button type="button" class="live-sales-call-btn" x-show="speakers.length > 1 && callSize === 'open'" x-on:click="switchSpeaker()" aria-label="{{ __('Change speaker') }}" title="{{ __('Change speaker') }}"><i class="ph ph-speaker-high"></i></button>
        <button type="button" class="live-sales-call-hangup" x-on:click="hangUp()" aria-label="{{ __('Hang up') }}" title="{{ __('Hang up') }}"><i class="ph ph-phone-x"></i></button>
    </div>
</section>
<div x-show="callNote" x-cloak class="live-sales-call-note" role="status">
    <span class="min-w-0 flex-1" x-text="callNote"></span>
    <button type="button" x-on:click="callNote = ''" aria-label="{{ __('Close') }}"><i class="ph ph-x"></i></button>
</div>
