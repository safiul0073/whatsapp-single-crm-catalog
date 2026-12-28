<x-ui.modal id="bulkOrdersModal" :title="__('Bulk actions')">
    <p class="text-sm text-body mb-4"><span class="font-semibold text-title" x-text="selected.length"></span> {{ __('orders selected') }}</p>

    @can('commerce.orders.update')
        <form method="POST" action="{{ route('user.commerce.orders.bulk-transition') }}" class="space-y-3">
            @csrf
            @method('PUT')
            <template x-for="id in selected" :key="id">
                <input type="hidden" name="ids[]" :value="id">
            </template>
            <label class="block text-sm font-medium text-title" for="bulk-order-status">{{ __('Change status to') }}</label>
            <select id="bulk-order-status" name="status" class="form-input w-full" required>
                <option value="awaiting_payment">{{ __('Awaiting payment') }}</option>
                <option value="paid">{{ __('Paid') }}</option>
                <option value="processing">{{ __('Processing') }}</option>
                <option value="packed">{{ __('Packed') }}</option>
                <option value="shipped">{{ __('Shipped') }}</option>
                <option value="completed">{{ __('Completed') }}</option>
                <option value="cancelled">{{ __('Cancelled') }}</option>
            </select>
            <p class="text-xs text-body">{{ __('Orders that cannot move to the chosen status are skipped and listed after the update.') }}</p>
            <p class="text-xs text-body">{{ __('Choose Completed only after the parcel is delivered. The customer is asked on WhatsApp to confirm it.') }}</p>
            <div class="flex justify-end gap-2">
                <button type="button" class="btn btn-outline btn-sm" data-modal-close="bulkOrdersModal">{{ __('Cancel') }}</button>
                <button type="submit" class="btn btn-primary btn-sm"><i class="ph ph-arrows-clockwise"></i> {{ __('Update status') }}</button>
            </div>
        </form>
    @endcan

    @if($canDeleteOrders)
        <div class="mt-5 border-t border-border-soft pt-4">
            <p class="text-sm font-semibold text-error">{{ __('Danger zone') }}</p>
            <form method="POST" action="{{ route('user.commerce.orders.bulk-destroy') }}" class="mt-2">
                @csrf
                @method('DELETE')
                <template x-for="id in selected" :key="id">
                    <input type="hidden" name="ids[]" :value="id">
                </template>
                <button type="submit" class="btn btn-sm btn-outline text-error hover:border-error hover:text-error" data-confirm data-confirm-title="{{ __('Delete selected orders?') }}" data-confirm-message="{{ __('The selected orders disappear from your lists and reports and stock they hold is released. Paid, shipped and completed orders are included. This cannot be undone from the dashboard.') }}" data-confirm-button="{{ __('Delete') }}" data-confirm-variant="danger">
                    <i class="ph ph-trash"></i>
                    <span x-text="'{{ __('Delete selected') }} (' + selected.length + ')'"></span>
                </button>
            </form>
        </div>
    @endif
</x-ui.modal>
