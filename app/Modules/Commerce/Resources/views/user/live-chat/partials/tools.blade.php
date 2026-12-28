{{-- Products, quick replies and email open over the conversation --}}
<div class="live-chat-panel" x-show="panel" x-cloak role="dialog" :aria-label="panel" x-on:keydown.escape="panel = ''">
    <header class="live-chat-head">
        <h2 class="min-w-0 flex-1 px-1 text-sm font-semibold text-title">
            <span x-show="panel === 'products'">{{ __('Send products') }}</span>
            <span x-show="panel === 'templates'">{{ __('Offer templates') }}</span>
            <span x-show="panel === 'replies'">{{ __('Quick replies') }}</span>
            <span x-show="panel === 'email'">{{ __('Write an email') }}</span>
        </h2>
        <button type="button" class="live-chat-icon" x-on:click="panel = ''" aria-label="{{ __('Close') }}"><i class="ph ph-x"></i></button>
    </header>
    <p class="live-sales-error mx-3 mt-3" x-show="panelError"><i class="ph ph-warning-circle"></i> <span x-text="panelError"></span></p>

    <div class="min-h-0 flex-1 space-y-3 overflow-y-auto p-3" x-show="panel === 'replies'">
        <ul class="space-y-2">
            <template x-for="reply in quickReplies" :key="reply.id">
                <li class="flex items-center gap-1 rounded-lg border border-border-soft">
                    <button type="button" class="min-w-0 flex-1 p-3 text-left" x-on:click="useReply(reply)"><b class="block truncate text-sm font-semibold text-title" x-text="reply.title"></b><span class="line-clamp-2 text-xs text-body" x-text="reply.body"></span></button>
                    <button type="button" class="live-chat-icon" x-on:click="deleteReply(reply)" :aria-label="@js(__('Delete')) + ' ' + reply.title"><i class="ph ph-trash"></i></button>
                </li>
            </template>
        </ul>
        <p class="text-sm text-body" x-show="!quickReplies.length">{{ __('Save answers you type often, like delivery time or size help. Your whole team can use them.') }}</p>
        <form class="live-sales-section" x-on:submit.prevent="saveReply()">
            <h3 class="text-sm font-semibold text-title">{{ __('New quick reply') }}</h3>
            <input type="text" class="form-input" maxlength="80" required x-model="newReply.title" placeholder="{{ __('Short name, e.g. Delivery time') }}" aria-label="{{ __('Short name') }}">
            <textarea class="form-input resize-none" rows="3" maxlength="2000" required x-model="newReply.body" placeholder="{{ __('The message') }}" aria-label="{{ __('The message') }}"></textarea>
            <button type="submit" class="btn btn-sm btn-primary w-full" :disabled="panelBusy">{{ __('Save') }}</button>
        </form>
    </div>

    <div class="min-h-0 flex-1 space-y-3 overflow-y-auto p-3" x-show="panel === 'templates'">
        <p class="text-sm text-body">{{ __('Pick a message, then set the discount and time. Names and prices are filled in for you.') }}</p>
        <ul class="space-y-2">
            <template x-for="template in offerTemplates" :key="template.id ?? template.title">
                <li class="flex items-center gap-1 rounded-lg border border-border-soft">
                    <button type="button" class="min-w-0 flex-1 p-3 text-left" x-on:click="useTemplate(template)"><b class="block truncate text-sm font-semibold text-title" x-text="template.title"></b><span class="line-clamp-2 text-xs text-body" x-text="template.body"></span></button>
                    <button type="button" class="live-chat-icon" x-on:click="editTemplate(template)" :aria-label="(template.id ? @js(__('Edit')) : @js(__('Make your own from'))) + ' ' + template.title"><i class="ph ph-pencil-simple"></i></button>
                    <button type="button" class="live-chat-icon" x-show="template.id" x-on:click="deleteTemplate(template)" :aria-label="@js(__('Delete')) + ' ' + template.title"><i class="ph ph-trash"></i></button>
                </li>
            </template>
        </ul>
        <form class="live-sales-section" x-on:submit.prevent="saveTemplate()">
            <h3 class="text-sm font-semibold text-title" x-text="newTemplate.id ? @js(__('Edit template')) : @js(__('New template'))"></h3>
            <input type="text" x-ref="templateTitle" class="form-input" maxlength="80" required x-model="newTemplate.title" placeholder="{{ __('Short name, e.g. Eid offer') }}" aria-label="{{ __('Short name') }}">
            <textarea x-ref="templateBody" class="form-input resize-y" rows="6" maxlength="1000" required x-model="newTemplate.body" placeholder="{{ __('The message') }}" aria-label="{{ __('The message') }}"></textarea>
            @include('commerce::user.visitors.partials.offer-words', ['box' => 'templateBody'])
            <button type="submit" class="btn btn-sm btn-primary w-full" :disabled="panelBusy">{{ __('Save') }}</button>
            <button type="button" class="btn btn-sm btn-outline w-full" x-show="newTemplate.id" x-on:click="newTemplate = { id: null, title: '', body: '' }">{{ __('Cancel') }}</button>
        </form>
    </div>

    <form class="flex min-h-0 flex-1 flex-col" x-show="panel === 'products' || panel === 'email'" x-on:submit.prevent="panel === 'email' ? sendEmail() : sendProducts()">
        <div class="min-h-0 flex-1 space-y-3 overflow-y-auto p-3">
            <div class="space-y-3" x-show="panel === 'email'">
                <p class="live-sales-info" x-show="profile && !profile.email"><i class="ph ph-info"></i> {{ __('This customer has no email address you can use. Save one in their profile first.') }}</p>
                <p class="text-sm text-body" x-show="profile?.email">{{ __('To') }} <b class="font-medium text-title" x-text="profile?.email"></b></p>
                <input type="text" class="form-input" maxlength="150" x-model="email.subject" placeholder="{{ __('Subject') }}" aria-label="{{ __('Subject') }}">
                <textarea class="form-input resize-none" rows="6" maxlength="5000" x-model="email.message" placeholder="{{ __('Write your email…') }}" aria-label="{{ __('Email message') }}"></textarea>
                <h3 class="live-chat-title">{{ __('Add products (optional)') }}</h3>
            </div>
            <div class="live-sales-search">
                <i class="ph ph-magnifying-glass"></i>
                <input type="search" class="form-input" placeholder="{{ __('Search by product name or SKU') }}" aria-label="{{ __('Search products') }}" x-model="productSearch" x-on:input.debounce.300ms="searchProducts()">
            </div>
            <ul class="space-y-1">
                <template x-for="p in productResults" :key="p.id">
                    <li><button type="button" class="live-chat-pick" :aria-pressed="isPicked(p)" x-on:click="togglePick(p)">
                        <span class="live-sales-cart-thumb"><img x-show="p.image_url" :src="p.image_url" alt="" class="size-full object-cover"><i x-show="!p.image_url" class="ph ph-image"></i></span>
                        <span class="min-w-0 flex-1"><span class="block truncate text-sm font-medium text-title" x-text="p.name"></span><span class="block text-xs text-body" x-text="p.price_label"></span></span>
                        <i class="ph text-xl" :class="isPicked(p) ? 'ph-check-circle text-primary' : 'ph-circle text-neutral-400'"></i>
                    </button></li>
                </template>
            </ul>
            <p class="text-sm text-body" x-show="!productResults.length">{{ __('No products found.') }}</p>
        </div>
        <div class="border-t border-border-soft p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
            <p class="mb-2 truncate text-xs text-body" x-show="picked.length" x-text="picked.map((p) => p.name).join(', ')"></p>
            <button type="submit" class="btn btn-primary w-full" x-show="panel === 'products'" :disabled="panelBusy || !picked.length"><span x-text="@js(__('Send to chat')) + (picked.length ? ' (' + picked.length + ')' : '')"></span></button>
            <button type="submit" class="btn btn-primary w-full" x-show="panel === 'email'" :disabled="panelBusy || !profile?.email || !email.subject.trim() || !email.message.trim()">{{ __('Send email') }}</button>
        </div>
    </form>
</div>
