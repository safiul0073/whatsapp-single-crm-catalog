{{-- A chosen file waits here until it is sent with the message as its caption. --}}
<div class="live-chat-attachment" x-show="attachment" x-cloak>
    <img x-show="attachment?.preview" :src="attachment?.preview || ''" alt="">
    <i class="ph ph-file-text text-2xl text-primary" x-show="!attachment?.preview"></i>
    <span class="min-w-0 flex-1"><span class="block truncate text-sm font-medium text-title" x-text="attachment?.file.name"></span><span class="block text-xs text-body" x-text="attachment ? fileSize(attachment.file.size) : ''"></span></span>
    <button type="button" class="live-chat-icon" x-on:click="clearAttachment()" aria-label="{{ __('Remove file') }}"><i class="ph ph-x"></i></button>
</div>

<div class="live-chat-composer" x-show="recording" x-cloak>
    <button type="button" class="live-chat-icon" x-on:click="cancelRecording()" aria-label="{{ __('Delete recording') }}"><i class="ph ph-trash"></i></button>
    <p class="flex min-h-11 flex-1 items-center gap-2 text-sm text-title" role="status"><span class="size-2.5 animate-pulse rounded-full bg-error"></span> {{ __('Recording') }} <span class="tabular-nums" x-text="duration(recordSeconds)"></span></p>
    <button type="button" class="live-chat-send" x-on:click="sendRecording()" aria-label="{{ __('Send voice message') }}"><i class="ph ph-paper-plane-right"></i></button>
</div>

<div class="live-chat-tray" x-show="tray && !recording" x-cloak>
    <label><i class="ph ph-image"></i> {{ __('Photo or video') }}<input type="file" class="sr-only" accept="image/*,video/mp4,video/quicktime,video/webm" x-on:change="attach($event)"></label>
    <label class="lg:hidden!"><i class="ph ph-camera"></i> {{ __('Camera') }}<input type="file" class="sr-only" accept="image/*" capture="environment" x-on:change="attach($event)"></label>
    <label><i class="ph ph-file-text"></i> {{ __('Document') }}<input type="file" class="sr-only" accept=".pdf,.doc,.docx,.xls,.xlsx,.csv,.txt" x-on:change="attach($event)"></label>
    <button type="button" x-on:click="openPanel('products')"><i class="ph ph-t-shirt"></i> {{ __('Products') }}</button>
    <button type="button" x-on:click="openPanel('templates')"><i class="ph ph-seal-percent"></i> {{ __('Offer templates') }}</button>
    <button type="button" x-on:click="openPanel('replies')"><i class="ph ph-lightning"></i> {{ __('Quick replies') }}</button>
    <button type="button" x-on:click="openPanel('email')"><i class="ph ph-envelope-simple"></i> {{ __('Email') }}</button>
</div>

<form class="live-chat-composer" x-show="!recording" x-on:submit.prevent="sendChat()">
    <button type="button" class="live-chat-icon" x-on:click="tray = !tray" :aria-expanded="tray" aria-label="{{ __('Add to message') }}" title="{{ __('Add to message') }}"><i class="ph" :class="tray ? 'ph-x' : 'ph-plus'"></i></button>
    <textarea x-ref="chatInput" x-model="draft" x-on:input="typed()" x-on:keydown.enter="if (! $event.shiftKey && ! $event.isComposing) { $event.preventDefault(); sendChat(); }" rows="1" maxlength="2000" class="form-input min-w-0 flex-1 resize-none" placeholder="{{ __('Write a message…') }}" aria-label="{{ __('Message') }}"></textarea>
    <button type="button" class="live-chat-send" x-show="!draft.trim() && !attachment" x-on:click="startRecording()" :disabled="sending || call !== null" aria-label="{{ __('Record a voice message') }}" title="{{ __('Record a voice message') }}"><i class="ph ph-microphone"></i></button>
    <button type="submit" class="live-chat-send" x-show="draft.trim() || attachment" :disabled="sending" aria-label="{{ __('Send') }}"><i class="ph" :class="sending ? 'ph-circle-notch animate-spin' : 'ph-paper-plane-right'"></i></button>
</form>
