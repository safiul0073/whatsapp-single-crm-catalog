<x-layouts.user :title="__('Order settings')">
    <div class="mx-auto w-full max-w-4xl space-y-4">
        <header class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <div class="flex items-center gap-2">
                    <span class="grid h-9 w-9 place-items-center rounded-md bg-primary/10 text-primary">
                        <i class="ph ph-gear text-xl"></i>
                    </span>
                    <h1 class="heading-3 text-title">{{ __('Store order settings') }}</h1>
                </div>
            </div>
            <x-ui.button variant="outline" href="{{ route('user.commerce.payment-services.index') }}">
                <i class="ph ph-credit-card"></i> {{ __('Payment services') }}
            </x-ui.button>
        </header>

        @if (session('success'))
            <div class="rounded-md border border-success/30 bg-success/10 p-4 text-sm text-success flex items-center justify-between" role="alert">
                <div class="flex items-center gap-2">
                    <i class="ph ph-check-circle text-lg"></i>
                    <span>{{ session('success') }}</span>
                </div>
            </div>
        @endif

        @if ($errors->any())
            <div class="rounded-md border border-error/30 bg-error/10 p-4 text-sm text-error" role="alert">
                <p class="font-semibold">{{ __('Please review the following errors:') }}</p>
                <ul class="mt-2 list-disc space-y-1 pl-5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" enctype="multipart/form-data" action="{{ route('user.commerce.orders.settings.update') }}" class="space-y-4">
            @csrf
            @method('PUT')

            <section class="section-card space-y-4 rounded-md border border-neutral-200">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 class="heading-4 text-title">{{ __('Order defaults') }}</h2>
                    <p class="text-xs text-body">{{ __('New orders only. Review prices and shipping rates before changing.') }}</p>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="form-label" for="currency">{{ __('Store currency') }}</label>
                        <select class="form-input" id="currency" name="currency">
                            @foreach(['USD','BDT','EUR','GBP','CAD','AUD','JPY','KWD','BHD','OMR','CHF','SAR','AED','INR','SGD','NZD','CNY'] as $currency)
                                <option value="{{ $currency }}" @selected($settings->currency === $currency)>{{ $currency }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label class="form-label" for="reservation_hours">{{ __('Unpaid order hold (hours)') }}</label>
                        <input class="form-input" id="reservation_hours" name="reservation_hours" type="number" min="1" max="168" required value="{{ $settings->reservation_hours }}">
                    </div>
                </div>

                <div>
                    <label class="form-label" for="payment_instructions">{{ __('Payment note (optional)') }}</label>
                    <textarea class="form-input" id="payment_instructions" name="payment_instructions" rows="2" maxlength="4000" placeholder="{{ __('Shown to customers during payment confirmation.') }}">{{ $settings->payment_instructions }}</textarea>
                </div>
            </section>

            <section
                x-data="{
                    prefix: '{{ old('order_number_prefix', $settings->order_number_prefix ?? 'ORD-') }}',
                    digits: {{ (int) old('order_number_digits', $settings->order_number_digits ?? 5) }},
                    seq: {{ (int) old('next_order_sequence', $settings->next_order_sequence ?? 1) }},
                    format(s) {
                        const num = Math.max(1, parseInt(s) || 1);
                        const d = Math.max(3, Math.min(10, parseInt(this.digits) || 5));
                        return (this.prefix || '') + String(num).padStart(d, '0');
                    }
                }"
                class="section-card space-y-4 rounded-md border border-neutral-200"
            >
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <div>
                        <h2 class="heading-4 text-title">{{ __('Order Numbering') }}</h2>
                        <p class="text-xs text-body">{{ __('Sequential dynamic order numbers (e.g. ORD-00001, ORD-00002).') }}</p>
                    </div>
                    <div class="flex items-center gap-2 rounded-md bg-neutral-100 dark:bg-neutral-800 px-3 py-1.5 text-xs">
                        <span class="text-neutral-500">{{ __('Live Preview:') }}</span>
                        <span class="font-mono font-bold text-primary" x-text="format(seq)"></span>
                        <span class="text-neutral-400">&rarr;</span>
                        <span class="font-mono text-neutral-600 dark:text-neutral-300" x-text="format(seq + 1)"></span>
                    </div>
                </div>

                <div class="grid gap-3 sm:grid-cols-3">
                    <div>
                        <label class="form-label" for="order_number_prefix">{{ __('Prefix') }}</label>
                        <input
                            class="form-input font-mono"
                            id="order_number_prefix"
                            name="order_number_prefix"
                            type="text"
                            maxlength="20"
                            placeholder="ORD-"
                            x-model="prefix"
                            value="{{ old('order_number_prefix', $settings->order_number_prefix ?? 'ORD-') }}"
                        >
                        <p class="mt-1 text-xs text-body">{{ __('Letters, numbers or hyphen (e.g. ORD-).') }}</p>
                    </div>

                    <div>
                        <label class="form-label" for="next_order_sequence">{{ __('Next order number') }}</label>
                        <input
                            class="form-input font-mono"
                            id="next_order_sequence"
                            name="next_order_sequence"
                            type="number"
                            min="1"
                            max="2147483647"
                            x-model.number="seq"
                            value="{{ old('next_order_sequence', $settings->next_order_sequence ?? 1) }}"
                        >
                        <p class="mt-1 text-xs text-body">{{ __('Starts from 1 and increments automatically.') }}</p>
                    </div>

                    <div>
                        <label class="form-label" for="order_number_digits">{{ __('Minimum digits (padding)') }}</label>
                        <input
                            class="form-input font-mono"
                            id="order_number_digits"
                            name="order_number_digits"
                            type="number"
                            min="3"
                            max="10"
                            x-model.number="digits"
                            value="{{ old('order_number_digits', $settings->order_number_digits ?? 5) }}"
                        >
                        <p class="mt-1 text-xs text-body">{{ __('5 digits pads 1 as 00001.') }}</p>
                    </div>
                </div>
            </section>

            <section class="section-card space-y-4 rounded-md border border-neutral-200">
                <h2 class="heading-4 text-title">{{ __('Product rating requests') }}</h2>

                <div class="grid gap-4 sm:grid-cols-2 sm:items-end">
                    <div>
                        <input type="hidden" name="review_request_enabled" value="0">
                        <label class="flex min-h-11 cursor-pointer items-center gap-2.5">
                            <input type="checkbox" name="review_request_enabled" value="1" @checked(old('review_request_enabled', $settings->review_request_enabled ?? true)) class="rounded border-neutral-300 text-primary focus:ring-primary">
                            <span class="text-sm font-medium text-title">{{ __('Ask customers to rate their products') }}</span>
                        </label>
                        <p class="text-xs text-body">{{ __('Sent by WhatsApp, app notification and email after the order is completed and the customer or courier confirms the delivery.') }}</p>
                    </div>

                    <div>
                        <label class="form-label" for="review_request_delay_hours">{{ __('Send after (hours)') }}</label>
                        <input id="review_request_delay_hours" type="number" min="0" max="720" name="review_request_delay_hours" value="{{ old('review_request_delay_hours', $settings->review_request_delay_hours ?? 24) }}" class="form-input">
                        @error('review_request_delay_hours')<p class="text-xs text-error mt-1">{{ $message }}</p>@enderror
                        <p class="mt-1 text-xs text-body">{{ __('0 sends right after the order is completed and the delivery is confirmed.') }}</p>
                    </div>
                </div>
            </section>

            <section class="section-card space-y-4 rounded-md border border-neutral-200">
                <h2 class="heading-4 text-title">{{ __('Low stock alerts') }}</h2>

                <div class="grid gap-4 sm:grid-cols-2 sm:items-end">
                    <div>
                        <input type="hidden" name="low_stock_alerts_enabled" value="0">
                        <label class="flex min-h-11 cursor-pointer items-center gap-2.5">
                            <input type="checkbox" name="low_stock_alerts_enabled" value="1" @checked(old('low_stock_alerts_enabled', $settings->low_stock_alerts_enabled ?? true)) class="rounded border-neutral-300 text-primary focus:ring-primary">
                            <span class="text-sm font-medium text-title">{{ __('Alert me when a size or color runs low') }}</span>
                        </label>
                        <p class="text-xs text-body">{{ __('Sent to the dashboard, the owner app and the owner WhatsApp number below.') }}</p>
                    </div>

                    <div>
                        <label class="form-label" for="low_stock_threshold">{{ __('Alert at stock of') }}</label>
                        <input id="low_stock_threshold" type="number" min="0" max="100000" name="low_stock_threshold" value="{{ old('low_stock_threshold', $settings->low_stock_threshold ?? 3) }}" class="form-input">
                        @error('low_stock_threshold')<p class="text-xs text-error mt-1">{{ $message }}</p>@enderror
                        <p class="mt-1 text-xs text-body">{{ __('Each variant alerts once when it drops to this number or less.') }}</p>
                    </div>
                </div>
            </section>

            <section
                id="packing-slip-recipients"
                x-data="{ recipients: {{ Js::from(array_values(old('packing_slip_recipients', $settings->packing_slip_recipients ?? []))) }} }"
                class="section-card space-y-4 rounded-md border border-neutral-200"
            >
                <div>
                    <h2 class="heading-4 text-title">{{ __('Packing slip recipients') }}</h2>
                    <p class="text-xs text-body">{{ __('People you share packing slips with on WhatsApp, such as packers or your courier. Pick them when you share a packing slip from an order.') }}</p>
                </div>
                <input type="hidden" name="packing_slip_recipients" value="" x-bind:disabled="recipients.length > 0">
                <template x-for="(recipient, index) in recipients" :key="index">
                    <div class="grid gap-2 sm:grid-cols-[1fr_1fr_auto] sm:items-start">
                        <input type="text" class="form-input" maxlength="80" :name="`packing_slip_recipients[${index}][name]`" x-model="recipient.name" placeholder="{{ __('Name (e.g. Packer Rahim)') }}" required>
                        <input type="text" class="form-input" maxlength="32" inputmode="tel" autocomplete="off" :name="`packing_slip_recipients[${index}][phone]`" x-model="recipient.phone" placeholder="+8801711223344" required>
                        <button type="button" class="btn-sm btn-outline text-error" @click="recipients.splice(index, 1)" aria-label="{{ __('Remove recipient') }}"><i class="ph ph-trash"></i></button>
                    </div>
                </template>
                @foreach($errors->get('packing_slip_recipients*') as $messages)
                    @foreach($messages as $message)<p class="text-xs text-error">{{ $message }}</p>@endforeach
                @endforeach
                <button type="button" class="btn-sm btn-outline" x-show="recipients.length < 20" @click="recipients.push({ name: '', phone: '' })">
                    <i class="ph ph-plus"></i> {{ __('Add recipient') }}
                </button>
            </section>

            <section class="section-card space-y-4 rounded-md border border-neutral-200">
                <h2 class="heading-4 text-title">{{ __('WhatsApp notifications') }}</h2>

                <div class="grid gap-4 sm:grid-cols-2 sm:items-end">
                    <div>
                        <input type="hidden" name="whatsapp_notifications" value="0">
                        <label class="flex min-h-11 cursor-pointer items-center gap-2.5">
                            <input type="checkbox" name="whatsapp_notifications" value="1" @checked($settings->whatsapp_notifications) class="rounded border-neutral-300 text-primary focus:ring-primary">
                            <span class="text-sm font-medium text-title">{{ __('Send order updates to customers') }}</span>
                        </label>
                        <p class="text-xs text-body">{{ __('Eligible, opted-in customers only.') }}</p>
                    </div>

                    <div>
                        <label class="form-label" for="whatsapp_channel_id">{{ __('WhatsApp channel') }}</label>
                        <select id="whatsapp_channel_id" name="whatsapp_channel_id" class="form-input">
                            <option value="">{{ __('Use order channel') }}</option>
                            @foreach($channels as $channel)
                                <option value="{{ $channel->id }}" @selected($settings->whatsapp_channel_id == $channel->id)>{{ $channel->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="form-label" for="owner_whatsapp_number">{{ __('New-order alerts to owner') }}</label>
                        <input id="owner_whatsapp_number" type="text" name="owner_whatsapp_number" value="{{ old('owner_whatsapp_number', $settings->owner_whatsapp_number) }}" placeholder="+8801711223344" class="form-input" inputmode="tel" autocomplete="off">
                        @error('owner_whatsapp_number')<p class="text-xs text-error mt-1">{{ $message }}</p>@enderror
                        <p class="mt-1 text-xs text-body">{{ __('Enter an international number with +.') }}</p>
                    </div>

                    <div>
                        <label class="form-label" for="whatsapp_template_id">{{ __('Utility template (outside 24 hours)') }}</label>
                        <select id="whatsapp_template_id" name="whatsapp_template_id" class="form-input">
                            <option value="">{{ __('Do not send') }}</option>
                            @foreach($templates as $template)
                                <option value="{{ $template->id }}" @selected($settings->whatsapp_template_id == $template->id)>{{ $template->name }} ({{ $template->status?->value }})</option>
                            @endforeach
                        </select>
                        @error('whatsapp_template_id')<p class="text-xs text-error mt-1">{{ $message }}</p>@enderror
                        <p class="mt-1 text-xs text-body">{{ __('Order updates and invoices are sent as free messages first. This approved utility template is used only when WhatsApp blocks them because the customer has not messaged in 24 hours.') }}</p>
                        <button type="submit" form="order-whatsapp-template-form" class="btn-sm btn-outline mt-2">
                            <i class="ph ph-magic-wand"></i> {{ __('Create ready-made template') }}
                        </button>
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-neutral-200 pt-4">
                    <x-forms.submit :label="__('Save settings')" />

                    @can('channels.manage')
                        <a href="{{ route('user.whatsapp-cloud.customer-login') }}" class="btn-sm btn-outline">
                            <i class="ph ph-whatsapp-logo"></i> {{ __('Customer login & OTP') }}
                        </a>
                    @endcan
                </div>
            </section>
        </form>

        <form id="order-whatsapp-template-form" method="POST" action="{{ route('user.commerce.orders.settings.whatsapp-template') }}" class="hidden">
            @csrf
        </form>
    </div>
</x-layouts.user>
