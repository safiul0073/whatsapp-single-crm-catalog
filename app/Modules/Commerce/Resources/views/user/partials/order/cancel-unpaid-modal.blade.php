{{-- Cancel a paid order whose payment never arrived. Open with $dispatch('open-cancel-unpaid', { action, label }). --}}
@php($cancelUnpaidFailed = $errors->hasAny(['cancel_reason', 'cancel_proof', 'cancel_kind']) && filled(old('cancel_action')))
<div
    x-data="{
        isOpen: {{ Js::from($cancelUnpaidFailed) }},
        action: {{ Js::from($cancelUnpaidFailed ? old('cancel_action') : '') }},
        label: {{ Js::from($cancelUnpaidFailed ? old('cancel_label') : '') }},
        open(detail) {
            this.action = detail.action;
            this.label = detail.label || '';
            this.isOpen = true;
        },
    }"
    @open-cancel-unpaid.window="open($event.detail)"
    @keydown.escape.window="isOpen && (isOpen = false)"
    x-show="isOpen"
    x-cloak
    class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center sm:p-6"
    role="dialog"
    aria-modal="true"
    aria-labelledby="cancelUnpaidTitle"
>
    <div class="fixed inset-0 bg-neutral-900/45 backdrop-blur-xs" @click="isOpen = false"></div>

    <form
        method="POST"
        :action="action"
        enctype="multipart/form-data"
        x-show="isOpen"
        x-transition
        class="relative z-10 w-full max-w-md rounded-xl border border-border-soft bg-neutral-0 shadow-2xl overflow-hidden"
        data-cancel-unpaid-form
    >
        @csrf @method('PUT')
        <input type="hidden" name="status" value="cancelled">
        <input type="hidden" name="cancel_kind" value="payment_not_received">
        <input type="hidden" name="cancel_action" :value="action">
        <input type="hidden" name="cancel_label" :value="label">

        <div class="flex items-start justify-between gap-3 border-b border-border-soft px-5 py-4 bg-neutral-50/60">
            <div class="min-w-0">
                <h3 id="cancelUnpaidTitle" class="text-base font-semibold text-title flex items-center gap-2">
                    <i class="ph ph-prohibit text-error text-lg"></i>
                    <span>{{ __('Cancel – payment not received') }}</span>
                </h3>
                <p class="mt-0.5 text-xs text-body truncate" x-text="label"></p>
            </div>
            <button type="button" @click="isOpen = false" class="rounded-md p-1.5 text-neutral-400 hover:bg-neutral-100 hover:text-neutral-600 transition" aria-label="{{ __('Close') }}">
                <i class="ph ph-x text-lg"></i>
            </button>
        </div>

        <div class="space-y-4 px-5 py-4">
            <div>
                <label class="form-label" for="cancel_reason">{{ __('Message to the customer') }}</label>
                <textarea id="cancel_reason" name="cancel_reason" rows="4" maxlength="1000" required class="form-input" placeholder="{{ __('We checked our account and your payment has not arrived, so the order is cancelled.') }}">{{ old('cancel_reason') }}</textarea>
                @error('cancel_reason')<p class="mt-1 text-xs text-error">{{ $message }}</p>@enderror
            </div>

            <div>
                <label class="form-label" for="cancel_proof">{{ __('Proof (optional)') }}</label>
                <input id="cancel_proof" type="file" name="cancel_proof" accept="image/jpeg,image/png,image/webp,application/pdf" class="form-input">
                <p class="mt-1 text-xs text-body">{{ __('A screenshot of your statement. JPG, PNG, WebP or PDF, up to 5 MB.') }}</p>
                @error('cancel_proof')<p class="mt-1 text-xs text-error">{{ $message }}</p>@enderror
                @error('cancel_kind')<p class="mt-1 text-xs text-error">{{ $message }}</p>@enderror
            </div>

            <p class="rounded-md bg-section px-3 py-2 text-xs text-body">
                <i class="ph ph-info"></i>
                {{ __('The order is marked unpaid and cancelled, the stock goes back on sale, and the customer gets this message and the proof on WhatsApp and on their order page.') }}
            </p>
        </div>

        <div class="flex justify-end gap-2 border-t border-border-soft px-5 py-3">
            <button type="button" class="btn btn-outline btn-sm" @click="isOpen = false">{{ __('Keep order') }}</button>
            <button type="submit" class="btn btn-outline btn-sm text-error"><i class="ph ph-prohibit"></i> {{ __('Cancel order') }}</button>
        </div>
    </form>
</div>
