    <x-ui.modal id="move-to-retail-modal" size="xl" :title="__('Move to retail')">
        <div class="space-y-4" @keydown.enter.prevent>
            <p class="text-sm text-body">
                {{ __('These pieces leave the wholesale product and go to a retail-only copy, sold per piece and in custom order boxes.') }}
                <span class="font-semibold text-title" x-text="product.name + ' · ' + (retail.color || '—')"></span>
            </p>
            <p class="rounded-md bg-section px-3 py-2 text-xs text-title" x-show="retail.keepLevel !== null" x-cloak data-keep-level>
                {{ __('Wholesale keeps') }} <span class="font-semibold" x-text="retail.keepLevel"></span> {{ __('of each size; the extra pieces below move to retail.') }}
            </p>
            <div class="overflow-x-auto rounded-lg border border-border-soft">
                <table class="w-full text-sm">
                    <thead class="bg-section text-[11px] font-semibold uppercase tracking-wider text-neutral-500">
                        <tr>
                            <th class="px-3 py-2 text-left">{{ __('Size') }}</th>
                            <th class="px-3 py-2 text-right">{{ __('Available') }}</th>
                            <th class="px-3 py-2 text-center">{{ __('Move qty') }}</th>
                            <th class="px-3 py-2 text-center">{{ __('Weight (kg / pc)') }}</th>
                            <th class="px-3 py-2 text-center">{{ __('Retail price') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="row in retail.rows" :key="row.variant_id">
                            <tr class="border-t border-border-soft" :class="{ 'opacity-50': ! row.selected }">
                                <td class="px-3 py-2">
                                    <label class="inline-flex items-center gap-2 font-medium text-title">
                                        <input type="checkbox" class="form-checkbox" x-model="row.selected" :disabled="retail.saving || retail.keepLevel !== null">
                                        <span x-text="row.size"></span>
                                    </label>
                                    <p class="max-w-44 truncate font-mono text-[11px] text-body" x-text="row.sku" :title="row.sku"></p>
                                </td>
                                <td class="px-3 py-2 text-right tabular-nums" x-text="row.available"></td>
                                <td class="px-3 py-2 text-center"><input type="number" min="1" :max="row.available" inputmode="numeric" class="form-input form-input-sm w-20 min-w-20 text-center tabular-nums" x-model="row.quantity" :readonly="retail.keepLevel !== null" :disabled="! row.selected || retail.saving" :aria-label="'{{ __('Move qty') }} ' + row.size"></td>
                                <td class="px-3 py-2 text-center"><input type="number" min="0.001" max="999" step="0.001" inputmode="decimal" class="form-input form-input-sm w-24 min-w-24 text-center tabular-nums" x-model="row.weight_kg" :disabled="! row.selected || retail.saving" :aria-label="'{{ __('Weight (kg / pc)') }} ' + row.size"></td>
                                <td class="px-3 py-2 text-center"><input type="number" min="0.01" step="0.01" inputmode="decimal" class="form-input form-input-sm w-24 min-w-24 text-center tabular-nums" x-model="row.price" :disabled="! row.selected || retail.saving" :aria-label="'{{ __('Retail price') }} ' + row.size"></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <p class="text-xs text-body" x-show="retailSelected().length">
                <span x-text="retailPieces().toLocaleString()"></span> {{ __('pieces') }} ·
                <span x-text="retailWeight().toFixed(2)"></span> {{ __('kg in total') }}
            </p>
            <p class="text-sm text-error" x-show="retail.error" x-text="retail.error"></p>
        </div>
        <x-slot:footer>
            <div class="flex w-full items-center justify-end gap-2">
                <button type="button" class="btn btn-sm btn-outline" data-modal-close="move-to-retail-modal" :disabled="retail.saving">{{ __('Cancel') }}</button>
                <button type="button" class="btn btn-sm btn-primary" @click="submitMoveToRetail()" :disabled="retail.saving || ! retailSelected().length">
                    <i class="ph ph-spinner animate-spin" x-show="retail.saving" x-cloak></i>
                    <span x-text="retail.keepLevel !== null ? '{{ __('Save & move') }}' : '{{ __('Move to retail') }}'"></span>
                </button>
            </div>
        </x-slot:footer>
    </x-ui.modal>
