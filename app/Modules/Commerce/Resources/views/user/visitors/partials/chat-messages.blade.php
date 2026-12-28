<details x-show="chatData.bot && chatData.bot.messages.length" class="live-sales-bot-log">
    <summary>
        <i class="ph ph-robot"></i>
        <span>{{ __('Chatbot conversation') }}</span>
        <span class="text-body" x-text="'(' + (chatData.bot?.messages.length || 0) + ')'"></span>
        <span x-show="chatData.bot?.state === 'bot'" class="text-xs text-body">· {{ __('your first message pauses the bot') }}</span>
    </summary>
    <template x-for="(b, i) in chatData.bot?.messages || []" :key="i">
        <p class="text-xs"><span class="font-semibold" x-text="b.from === 'customer' ? @js(__('Visitor')) : @js(__('Bot'))"></span> <span class="text-body" x-text="b.at"></span><br><span class="whitespace-pre-line break-words" x-text="b.body"></span></p>
    </template>
</details>
<template x-for="m in chatData.thread.messages" :key="m.id">
    <div class="flex" :class="m.sender === 'agent' ? 'justify-end' : 'justify-start'">
        <div class="live-sales-bubble" :data-sender="m.sender">
            <template x-if="m.kind === 'proposal' && m.proposal">
                <div class="mb-1">
                    <p class="font-semibold" x-text="(m.proposal.kind === 'order' ? @js(__('Order summary')) : @js(__('Cart offer'))) + ' · ' + m.proposal.currency + ' ' + m.proposal.total"></p>
                    <p class="text-xs opacity-80" x-text="m.proposal.items.length + ' ' + @js(__('items')) + ' · ' + (statusLabels[m.proposal.status] || m.proposal.status)"></p>
                    <p class="mt-1 whitespace-pre-line break-words" x-show="m.proposal.note" x-text="m.proposal.note"></p>
                </div>
            </template>
            <template x-if="m.kind === 'help' && m.meta">
                <p class="mb-1 font-semibold" x-text="m.meta.title"></p>
            </template>
            <template x-if="m.kind === 'image' && m.file_url">
                <a :href="m.file_url" target="_blank" rel="noopener" class="live-sales-media"><img :src="m.file_url" :alt="m.meta.name" loading="lazy" x-on:load="$el.dataset.ready || (($el.dataset.ready = '1'), scrollChat())"></a>
            </template>
            <template x-if="m.kind === 'video' && m.file_url">
                <video :src="m.file_url" class="live-sales-media" controls playsinline preload="metadata"></video>
            </template>
            <template x-if="m.kind === 'audio' && m.file_url">
                <span class="live-sales-voice"><audio :src="m.file_url" controls preload="metadata"></audio><span x-show="m.meta.seconds" x-text="duration(m.meta.seconds)"></span></span>
            </template>
            <template x-if="m.kind === 'file' && m.file_url">
                <a :href="m.file_url" class="live-sales-file"><i class="ph ph-file-text"></i><span class="min-w-0"><span class="block truncate font-medium" x-text="m.meta.name"></span><span class="block text-xs opacity-80" x-text="fileSize(m.meta.size)"></span></span><i class="ph ph-download-simple"></i></a>
            </template>
            <template x-if="m.kind === 'product' && m.meta">
                <a :href="m.meta.url" target="_blank" rel="noopener" class="live-sales-product-card">
                    <img x-show="m.meta.image" :src="m.meta.image" alt="">
                    <span class="min-w-0"><span class="block font-semibold" x-text="m.meta.title"></span><span class="block text-xs opacity-80" x-text="m.meta.price"></span></span>
                </a>
            </template>
            <template x-if="m.kind === 'email' && m.meta">
                <div class="mb-1">
                    <p class="text-xs opacity-80"><i class="ph ph-envelope-simple"></i> {{ __('Email sent') }}</p>
                    <p class="font-semibold" x-text="m.meta.title"></p>
                </div>
            </template>
            <p class="whitespace-pre-line break-words" x-show="m.body && !['proposal', 'product'].includes(m.kind)" x-text="m.body"></p>
            <p class="text-xs opacity-80" x-show="m.kind === 'email' && m.meta?.products?.length" x-text="@js(__('Products')) + ': ' + (m.meta?.products || []).join(', ')"></p>
            <p class="mt-0.5 text-right text-[10px] opacity-70" x-show="m.sender === 'agent' && m.kind !== 'email'">
                <span x-text="m.status === 'seen' ? @js(__('Seen')) : (m.status === 'delivered' ? @js(__('Delivered')) : @js(__('Sent')))"></span>
            </p>
        </div>
    </div>
</template>
<p x-show="chatData.thread.messages.length === 0" class="py-6 text-center text-xs text-body">{{ __('Say hello — the visitor gets your message as a popup on their screen.') }}</p>
<p x-show="chatData.thread.typing" class="text-xs italic text-body">{{ __('Visitor is typing…') }}</p>
