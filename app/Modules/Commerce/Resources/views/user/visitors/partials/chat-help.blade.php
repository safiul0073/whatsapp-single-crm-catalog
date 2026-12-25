<p class="live-sales-error mx-3 mt-2" x-show="helpError" role="alert"><i class="ph ph-warning-circle"></i> <span x-text="helpError"></span></p>
<div class="live-sales-help flex flex-wrap items-center gap-2 border-t border-border-soft px-3 pt-2">
    <button type="button" class="btn btn-sm btn-soft-primary" x-on:click="sendHelp('how_to_order')"><i class="ph ph-video"></i> {{ __('How to order') }}</button>
    <select class="visitor-select flex-1 text-xs" x-model="helpMethod" aria-label="{{ __('Payment method') }}">
        <option value="">{{ __('How to pay with…') }}</option>
        <template x-for="method in chatData.payment_methods" :key="method.id">
            <option :value="method.id" x-text="method.name"></option>
        </template>
    </select>
    <button type="button" class="btn btn-sm btn-soft-primary" :disabled="!helpMethod" x-on:click="sendHelp('payment')">{{ __('Send') }}</button>
</div>
