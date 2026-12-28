@php
    $canManage = (bool) auth()->user()?->can('commerce.live-sales.manage');
    $canCrm = Route::has('user.crm.contacts.notes.store') && auth()->user()?->can('crm.manage');
    $config = [
        'title' => __('Live Chat').' — '.config('app.name'),
        'openVisitor' => $openVisitor,
        'filter' => $openFilter,
        'answerCall' => $answerCall,
        'reverb' => $reverb,
        'quickReplies' => $quickReplies,
        'offerTemplates' => $offerTemplates,
        'maxFileBytes' => $maxFileBytes,
        'draftPrefix' => 'live-chat-draft:'.$workspaceId.':'.auth()->id().':',
        'urls' => [
            'chat' => route('user.commerce.live-chat.index'),
            'conversations' => route('user.commerce.live-chat.conversations'),
            'live' => route('user.commerce.visitors.live'),
            'visitors' => route('user.commerce.visitors.index'),
            'products' => $canManage ? route('user.commerce.live-chat.products') : '',
            'quickReplies' => route('user.commerce.live-chat.index').'/quick-replies',
            'offerTemplates' => route('user.commerce.live-chat.index').'/offer-templates',
            'note' => $canCrm ? route('user.crm.contacts.notes.store', ['contact' => '__ID__']) : '',
            'task' => $canCrm ? route('user.crm.tasks.store') : '',
            'completeTask' => $canCrm ? route('user.crm.tasks.complete', ['task' => '__ID__']) : '',
        ],
        'labels' => [
            'guest' => __('Guest'),
            'you' => __('You'),
            'home' => __('Home page'),
            'viewing' => __('Viewing'),
            'noMessages' => __('No messages yet'),
            'kinds' => ['proposal' => __('Sent an offer'), 'help' => __('Sent a guide'), 'call' => __('Call'), 'image' => __('Photo'), 'video' => __('Video'), 'audio' => __('Voice message'), 'file' => __('File'), 'product' => __('Product'), 'email' => __('Email')],
            'fileTooBig' => __('This file is too big. The limit is :size.'),
            'micDenied' => __('Allow microphone access in the browser to record.'),
            'noRecorder' => __('This browser cannot record voice messages.'),
            'callGone' => __('This call has already ended.'),
            'sendFailed' => __('The message was not sent. Check your connection and try again.'),
            'failed' => __('Could not load this customer. Try again.'),
            'chooseDate' => __('Choose a follow-up date.'),
            'followUpTitle' => __('Follow up with :name'),
            'newVisitor' => __('New visitor'),
            'addedToCart' => __('Added to cart'),
            'checkoutStarted' => __('Checkout started'),
            'orderCompleted' => __('Order completed'),
            'paymentPending' => __('Payment pending'),
            'newMessage' => __('New message'),
            'incomingCall' => __('Incoming call'),
            'reminder' => __('Your order :number is waiting for payment. Can I help you complete it?'),
            'mediaDenied' => __('Allow microphone access in the browser to call.'),
            'mediaMissing' => __('No microphone or camera was found.'),
            'noMedia' => __('This browser cannot make calls.'),
            'callFailed' => __('The connection failed.'),
            'call_missed' => __('No answer.'),
            'call_declined' => __('The customer declined the call.'),
            'call_ended' => __('Call ended.'),
            'status' => ['browsing' => __('Browsing'), 'cart' => __('Has cart'), 'checkout' => __('In checkout'), 'completed' => __('Ordered'), 'payment_pending' => __('Payment pending'), 'abandoned' => __('Left the cart'), 'pending' => __('Waiting'), 'accepted' => __('Accepted'), 'declined' => __('Declined'), 'ordered' => __('Ordered'), 'expired' => __('Expired')],
        ],
    ];
@endphp
<x-layouts.user :title="__('Live Chat')" :hide-help="true" :full-height="true">
    <div class="live-chat" x-data="liveChat(@js($config))" :data-pane="pane">
        {{-- New messages, carts and calls from other customers --}}
        <div class="live-chat-alerts" aria-live="polite">
            <template x-if="ringing()">
                <div class="live-chat-alert" data-kind="call">
                    <i class="ph ph-phone-incoming text-lg"></i>
                    <span class="min-w-0 flex-1 truncate" x-text="nameOf(ringing()) + ' ' + @js(__('is calling'))"></span>
                    @if ($canManage)
                        <button type="button" class="btn btn-sm btn-soft-error" x-on:click="declineIncoming(ringing())">{{ __('Decline') }}</button>
                        <button type="button" class="btn btn-sm btn-primary" x-show="!call" :disabled="callPending" x-on:click="acceptIncoming(ringing())">{{ __('Answer') }}</button>
                        <button type="button" class="btn btn-sm btn-primary" x-show="call" x-on:click="startChat(ringing())">{{ __('Message') }}</button>
                    @endif
                </div>
            </template>
            <template x-for="a in alerts.slice(-2)" :key="a.id">
                <div class="live-chat-alert">
                    <i class="ph ph-bell-ringing text-lg text-primary"></i>
                    <span class="min-w-0 flex-1 truncate" x-text="a.text"></span>
                    <button type="button" class="btn btn-sm btn-soft-primary" x-on:click="startChat(a.visitor)">{{ __('Switch') }}</button>
                </div>
            </template>
        </div>

        @include('commerce::user.live-chat.partials.list')
        @include('commerce::user.live-chat.partials.conversation')
        @include('commerce::user.live-chat.partials.profile')
        @if ($canManage)
            @include('commerce::user.visitors.partials.call-window')
        @endif
    </div>
</x-layouts.user>
