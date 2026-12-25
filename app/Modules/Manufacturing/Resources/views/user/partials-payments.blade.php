@php
    $paymentVariant = ['submitted' => 'warning', 'confirmed' => 'success', 'rejected' => 'error'];
    $requestBadge = [
        'open' => ['warning', __('Waiting for customer')], 'submitted' => ['info', __('Check payment')], 'paid' => ['success', __('Paid')],
        'cancelled' => ['neutral', __('Cancelled')], 'outdated' => ['neutral', __('Closed')],
    ];
    $purposeLabel = fn (string $purpose): string => \App\Modules\Manufacturing\Models\Payment::purposeLabel($purpose);
    $plain = fn (int $minor): string => \App\Modules\Commerce\Services\OrderMoney::decimal($minor, $precision);
    $openRequests = collect($paymentRequests)->where('state', 'open');
    $canRecord = $dues !== [] || $openRequests->isNotEmpty();
    $oldForm = old('payment_form');
@endphp
<section class="card scroll-mt-20 p-4 sm:p-5 space-y-4" id="payments" x-data="mfgPayments()" data-form="{{ $oldForm }}">
    <h2 class="heading-5">{{ __('Payments') }}</h2>

    @if ($dues !== [])
        <dl class="space-y-1 rounded-md bg-neutral-50 p-3 text-sm">
            @foreach ($dues as $purpose => $due)
                <div class="flex items-baseline justify-between gap-3">
                    <dt class="text-body">{{ __(':purpose due', ['purpose' => $purposeLabel($purpose)]) }}</dt>
                    <dd class="font-semibold text-title">{{ $money($due['amount_minor']) }}</dd>
                </div>
            @endforeach
        </dl>
    @endif

    @can('manufacturing.payments.manage')
        @if ($canRequest || $canRecord)
            <div class="flex flex-wrap gap-2">
                @if ($canRequest)
                    <x-ui.button size="sm" class="flex-1" @click="toggle('request')" ::aria-expanded="form === 'request'"><i class="ph ph-paper-plane-tilt text-base"></i><span>{{ __('Request payment') }}</span></x-ui.button>
                @endif
                @if ($canRecord)
                    <x-ui.button size="sm" variant="outline" class="flex-1" @click="toggle('record')" ::aria-expanded="form === 'record'"><i class="ph ph-hand-coins text-base"></i><span>{{ __('Record received') }}</span></x-ui.button>
                @endif
            </div>
        @endif

        @if ($canRequest)
            <div x-show="form === 'request'" @if ($oldForm !== 'request') x-cloak @endif>
                @if ($paymentServices === [])
                    <div class="rounded-md border border-warning/30 bg-warning/10 p-3 text-sm text-title">
                        <p>{{ __('Turn on a payment service first, so the customer knows where to send the money.') }}</p>
                        @can('commerce.orders.settings')
                            <a href="{{ route('user.commerce.payment-services.index') }}" class="mt-1 inline-flex items-center gap-1 font-semibold text-primary hover:underline">{{ __('Open payment services') }}<i class="ph ph-arrow-right"></i></a>
                        @endcan
                    </div>
                @else
                    @php($requestPurpose = $oldForm === 'request' ? old('purpose') : (array_key_first($requestable) ?? 'extra'))
                    <form method="POST" action="{{ route('user.manufacturing.payment-requests.store', $inquiry) }}" class="space-y-3 rounded-md border border-border-default p-3" x-data="mfgPaymentAmount()" data-purpose="{{ $requestPurpose }}">
                        @csrf
                        <input type="hidden" name="payment_form" value="request">
                        <label class="block space-y-1">
                            <span class="text-xs font-semibold text-title">{{ __('What is it for?') }}</span>
                            <select name="purpose" class="form-input form-input-sm" x-model="purpose" @change="fill($event)">
                                @foreach ($requestable as $purpose => $left)
                                    <option value="{{ $purpose }}" data-amount="{{ $plain($left) }}" @selected($requestPurpose === $purpose)>{{ $purposeLabel($purpose) }} · {{ __('up to :amount', ['amount' => $money($left)]) }}</option>
                                @endforeach
                                <option value="extra" data-amount="" @selected($requestPurpose === 'extra')>{{ $purposeLabel('extra') }}</option>
                            </select>
                            <span class="block text-xs text-body" x-show="purpose === 'extra'" @if ($requestPurpose !== 'extra') x-cloak @endif>{{ __('For something outside the order total, such as extra shipping. It does not lower the balance.') }}</span>
                        </label>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <label class="block space-y-1">
                                <span class="text-xs font-semibold text-title">{{ __('Amount (:currency)', ['currency' => $inquiry->currency]) }}</span>
                                <input type="number" step="any" min="0" name="amount" value="{{ $oldForm === 'request' ? old('amount') : (isset($requestable[$requestPurpose]) ? $plain($requestable[$requestPurpose]) : '') }}" class="form-input form-input-sm" x-ref="amount" required>
                            </label>
                            <label class="block space-y-1">
                                <span class="text-xs font-semibold text-title">{{ __('Pay by') }} <span class="font-normal text-body">({{ __('optional') }})</span></span>
                                <input type="date" name="due_date" min="{{ now()->toDateString() }}" value="{{ $oldForm === 'request' ? old('due_date') : '' }}" class="form-input form-input-sm">
                            </label>
                        </div>
                        <label class="block space-y-1">
                            <span class="text-xs font-semibold text-title">{{ __('Note to the customer') }} <span class="font-normal text-body" x-show="purpose !== 'extra'">({{ __('optional') }})</span></span>
                            <textarea name="note" rows="2" maxlength="300" class="form-input form-input-sm" :required="purpose === 'extra'" placeholder="{{ __('e.g. First half of the advance, so we can book the fabric') }}">{{ $oldForm === 'request' ? old('note') : '' }}</textarea>
                        </label>
                        <fieldset class="min-w-0 space-y-2">
                            <legend class="mb-1 text-xs font-semibold text-title">{{ __('Customer can pay with') }}</legend>
                            @foreach ($paymentServices as $service)
                                <label class="flex cursor-pointer items-start gap-2 rounded-md border border-border-default p-2 text-sm hover:bg-neutral-50">
                                    <input type="checkbox" name="method_ids[]" value="{{ $service['id'] }}" class="form-checkbox mt-0.5" @checked($oldForm !== 'request' || in_array((string) $service['id'], (array) old('method_ids', []), true))>
                                    <span class="min-w-0">
                                        <span class="block font-semibold text-title">{{ $service['name'] }}</span>
                                        <span class="block truncate text-xs text-body">{{ \Illuminate\Support\Str::of($service['recipient_details'] ?? '')->squish() ?: __('No receiving details added') }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </fieldset>
                        <x-ui.button type="submit" size="sm" class="w-full">{{ __('Send request') }}</x-ui.button>
                        <p class="text-xs text-body">{{ __('The customer is notified, pays with one of these services and uploads proof. You then confirm the money arrived.') }}</p>
                    </form>
                @endif
            </div>
        @endif

        @if ($canRecord)
            @php($recordPurpose = $oldForm === 'record' ? old('purpose') : ($openRequests->isNotEmpty() ? 'request:'.$openRequests->first()['request']->id : array_key_first($dues)))
            <form method="POST" action="{{ route('user.manufacturing.payments.store', $inquiry) }}" enctype="multipart/form-data" class="space-y-3 rounded-md border border-border-default p-3" x-show="form === 'record'" @if ($oldForm !== 'record') x-cloak @endif x-data="mfgPaymentAmount()" data-purpose="{{ $recordPurpose }}">
                @csrf
                <input type="hidden" name="payment_form" value="record">
                <p class="text-xs text-body">{{ __('For money you already have, such as cash or a bank transfer. It counts as paid at once.') }}</p>
                <label class="block space-y-1">
                    <span class="text-xs font-semibold text-title">{{ __('What was paid?') }}</span>
                    <select name="purpose" class="form-input form-input-sm" x-model="purpose" @change="fill($event)">
                        @foreach ($openRequests as $item)
                            <option value="request:{{ $item['request']->id }}" data-amount="{{ $plain((int) $item['request']->amount_minor) }}" @selected($recordPurpose === 'request:'.$item['request']->id)>{{ __('Request') }}: {{ $purposeLabel($item['request']->purpose) }} · {{ $money((int) $item['request']->amount_minor) }}</option>
                        @endforeach
                        @foreach ($dues as $purpose => $due)
                            <option value="{{ $purpose }}" data-amount="{{ $plain($due['amount_minor']) }}" @selected($recordPurpose === $purpose)>{{ $purposeLabel($purpose) }} · {{ __('due :amount', ['amount' => $money($due['amount_minor'])]) }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block space-y-1">
                    <span class="text-xs font-semibold text-title">{{ __('Amount (:currency)', ['currency' => $inquiry->currency]) }}</span>
                    <input type="number" step="any" min="0" name="amount" value="{{ $oldForm === 'record' ? old('amount') : ($openRequests->isNotEmpty() ? $plain((int) $openRequests->first()['request']->amount_minor) : $plain(reset($dues)['amount_minor'])) }}" class="form-input form-input-sm" x-ref="amount" :readonly="purpose.startsWith('request:')" required>
                </label>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="block space-y-1">
                        <span class="text-xs font-semibold text-title">{{ __('Method') }}</span>
                        <input type="text" name="method" maxlength="80" value="{{ $oldForm === 'record' ? old('method') : '' }}" class="form-input form-input-sm" placeholder="{{ __('Bank transfer') }}">
                    </label>
                    <label class="block space-y-1">
                        <span class="text-xs font-semibold text-title">{{ __('Reference') }}</span>
                        <input type="text" name="reference" maxlength="120" value="{{ $oldForm === 'record' ? old('reference') : '' }}" class="form-input form-input-sm">
                    </label>
                </div>
                <label class="block space-y-1">
                    <span class="text-xs font-semibold text-title">{{ __('Proof') }} <span class="font-normal text-body">({{ __('optional') }})</span></span>
                    <input type="file" name="proof" class="form-input form-input-sm">
                </label>
                <x-ui.button type="submit" size="sm" class="w-full">{{ __('Record and confirm') }}</x-ui.button>
            </form>
        @endif
    @endcan

    @if ($paymentRequests !== [])
        <div class="space-y-2">
            <h3 class="text-sm font-semibold text-title">{{ __('Requests') }}</h3>
            <ul class="space-y-2 text-sm">
                @foreach ($paymentRequests as $item)
                    @php($asked = $item['request'])
                    <li class="rounded-xl border border-border-soft p-3">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-semibold text-title">{{ $money((int) $asked->amount_minor) }}</span>
                            <x-ui.badge :variant="$requestBadge[$item['state']][0]">{{ $requestBadge[$item['state']][1] }}</x-ui.badge>
                        </div>
                        <p class="text-xs text-body">{{ $purposeLabel($asked->purpose) }} · {{ __('sent :date', ['date' => $asked->created_at->local()->format('d M, H:i')]) }}@if ($asked->requester) · {{ $asked->requester->name }}@endif</p>
                        @if ($asked->note)<p class="mt-1 text-xs text-title">{{ $asked->note }}</p>@endif
                        @if ($item['state'] === 'open')
                            @if ($asked->due_date)
                                <p class="mt-1 text-xs {{ $asked->due_date->lt(today()) ? 'font-semibold text-error' : 'text-body' }}">{{ $asked->due_date->lt(today()) ? __('Overdue since :date', ['date' => $asked->due_date->format('d M Y')]) : __('Pay by :date', ['date' => $asked->due_date->format('d M Y')]) }}</p>
                            @endif
                            @if ($asked->payment?->status === 'rejected')
                                <p class="mt-1 text-xs text-error">{{ __('The last payment was rejected. The customer can try again.') }}</p>
                            @endif
                            @can('manufacturing.payments.manage')
                                <form method="POST" action="{{ route('user.manufacturing.payment-requests.destroy', [$inquiry, $asked]) }}" class="mt-2">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="cursor-pointer text-xs text-error hover:underline" data-confirm data-confirm-title="{{ __('Cancel this payment request?') }}" data-confirm-message="{{ __('The customer will be told not to pay it.') }}" data-confirm-button="{{ __('Cancel request') }}" data-confirm-cancel-label="{{ __('Keep it') }}">{{ __('Cancel request') }}</button>
                                </form>
                            @endcan
                        @elseif ($item['state'] === 'outdated')
                            <p class="mt-1 text-xs text-body">{{ __('The amount due changed after this was sent, so it can no longer be paid.') }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($paymentRequests !== [] && $payments->isNotEmpty())<h3 class="text-sm font-semibold text-title">{{ __('Payments from the customer') }}</h3>@endif
    <ul class="space-y-3 text-sm">
        @forelse ($payments as $payment)
            <li class="rounded-xl border border-border-soft p-3">
                <div class="flex items-center justify-between gap-2">
                    <span class="font-semibold text-title">{{ $money((int) $payment->amount_minor) }}</span>
                    <x-ui.badge :variant="$paymentVariant[$payment->status] ?? 'neutral'">{{ __(ucfirst($payment->status)) }}</x-ui.badge>
                </div>
                <p class="text-xs text-body">
                    {{ $purposeLabel($payment->purpose) }}@if ($payment->sample) · {{ $payment->sample->number }}@endif
                    @if ($payment->method) · {{ $payment->method }}@endif
                    @if ($payment->reference) · {{ $payment->reference }}@endif
                    · {{ $payment->created_at->local()->format('d M, H:i') }}
                </p>
                @if ($payment->customer_note)<p class="mt-1 text-xs text-title">“{{ $payment->customer_note }}”</p>@endif
                @if ($payment->staff_note)<p class="mt-1 text-xs text-body">{{ __('Staff: :note', ['note' => $payment->staff_note]) }}</p>@endif
                @foreach ($payment->media as $media)
                    <a href="{{ route('user.manufacturing.inquiries.media.show', [$inquiry, $media->id]) }}" class="mt-1 inline-flex items-center gap-1 text-xs text-primary hover:underline"><i class="ph ph-receipt"></i>{{ __('Proof') }}</a>
                @endforeach
                @if ($payment->status === 'submitted')
                    @can('manufacturing.payments.manage')
                        <div class="mt-2 flex flex-wrap gap-2">
                            <form method="POST" action="{{ route('user.manufacturing.payments.confirm', [$inquiry, $payment]) }}">
                                @csrf
                                <x-ui.button type="submit" size="sm">{{ __('Confirm') }}</x-ui.button>
                            </form>
                            <form method="POST" action="{{ route('user.manufacturing.payments.reject', [$inquiry, $payment]) }}" class="flex gap-2">
                                @csrf
                                <input type="text" name="reason" maxlength="1000" class="form-input form-input-sm" placeholder="{{ __('Reason') }}" required aria-label="{{ __('Reason for rejecting') }}">
                                <x-ui.button type="submit" size="sm" variant="outline">{{ __('Reject') }}</x-ui.button>
                            </form>
                        </div>
                    @endcan
                @elseif ($payment->reviewer)
                    <p class="mt-1 text-xs text-neutral-500">{{ __('Reviewed by :name', ['name' => $payment->reviewer->name]) }}</p>
                @endif
            </li>
        @empty
            @if ($paymentRequests === [])<li class="text-body">{{ __('No payments yet.') }}</li>@endif
        @endforelse
    </ul>
</section>
