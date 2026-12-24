{{-- The open customer is calling --}}
<div x-show="!call && chatData.call && chatData.call.status === 'ringing' && chatData.call.direction === 'inbound'" class="live-sales-call-ring">
    <span class="min-w-0 flex-1"><i class="ph ph-phone-incoming"></i> <span x-text="chatData.call?.media === 'video' ? @js(__('Customer wants a video call')) : @js(__('Customer wants a voice call'))"></span></span>
    <button type="button" class="btn btn-soft-error btn-sm" x-on:click="declineIncoming({ ...chat, incoming_call: chatData.call })">{{ __('Decline') }}</button>
    <button type="button" class="btn btn-primary btn-sm" :disabled="callPending" x-on:click="acceptIncoming({ ...chat, incoming_call: chatData.call })">{{ __('Answer') }}</button>
</div>
