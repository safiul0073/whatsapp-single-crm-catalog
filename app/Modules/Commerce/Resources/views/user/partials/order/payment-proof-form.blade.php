@php
    $evidence = $order->payment_evidence ?? [];
    $receiptCount = count($evidence['receipts'] ?? []) ?: (filled($evidence['receipt_path'] ?? null) ? 1 : 0);
@endphp
<section id="payment-proof" class="section-card space-y-4 text-sm" data-payment-proof-card>
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
            <h2 class="heading-5">{{ __('Payment proof') }}</h2>
            <p class="text-xs text-body">{{ __('Add or replace the payment screenshots and details for this order.') }}</p>
        </div>
        <span @class([
            'badge',
            match ($order->payment_state) {
                'unpaid' => 'badge-danger',
                'partially_paid', 'submitted' => 'badge-warning',
                'paid' => 'badge-success',
                default => 'badge-soft',
            },
        ])>{{ str($order->payment_state)->replace('_', ' ')->title() }}</span>
    </div>

    @if ($evidence)
        <div class="space-y-1 rounded-md border border-border-soft p-3">
            <p class="font-medium text-title">{{ $evidence['method']['name'] ?? __('Payment method not set') }}</p>
            <p class="text-body">{{ __('Transaction ID') }}: {{ $evidence['transaction_id'] ?? '—' }}</p>
            @if (filled($evidence['amount'] ?? null))<p class="text-body">{{ __('Amount') }}: {{ $evidence['amount'] }}</p>@endif
            @if (filled($evidence['note'] ?? null))<p class="text-body">{{ __('Note') }}: {{ $evidence['note'] }}</p>@endif
            @include('commerce::user.partials.payment-gallery')
        </div>
    @else
        <p class="font-medium text-error">{{ __('No payment proof submitted yet.') }}</p>
    @endif

    <form method="POST" action="{{ route('user.commerce.orders.payment-evidence', $order) }}" enctype="multipart/form-data" class="grid gap-3 sm:grid-cols-2" data-payment-proof-form>
        @csrf
        <div>
            <label class="form-label" for="proof_payment_method_id">{{ __('Payment method') }}</label>
            <select class="form-input" id="proof_payment_method_id" name="payment_method_id">
                <option value="">{{ __('Keep current') }}</option>
                @foreach ($paymentMethods as $method)
                    <option value="{{ $method['id'] }}" @selected(old('payment_method_id', $evidence['method']['id'] ?? null) === $method['id'])>{{ $method['name'] }}</option>
                @endforeach
            </select>
            @error('payment_method_id')<p class="mt-1 text-xs text-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="form-label" for="proof_transaction_id">{{ __('Transaction ID') }}</label>
            <input class="form-input" id="proof_transaction_id" name="transaction_id" maxlength="150" value="{{ old('transaction_id', $evidence['transaction_id'] ?? '') }}">
            @error('transaction_id')<p class="mt-1 text-xs text-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="form-label" for="proof_amount">{{ __('Amount paid') }}</label>
            <input class="form-input" id="proof_amount" name="amount" inputmode="decimal" value="{{ old('amount', $evidence['amount'] ?? '') }}" placeholder="{{ $order->total }}">
            @error('amount')<p class="mt-1 text-xs text-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="form-label" for="proof_receipts">{{ __('Payment screenshots') }}</label>
            <input class="form-input" id="proof_receipts" type="file" name="receipts[]" accept="image/png,image/jpeg" multiple>
            <p class="mt-1 text-xs text-body">{{ __('JPG or PNG, up to 5 files, 4 MB each.') }}</p>
            @error('receipts')<p class="mt-1 text-xs text-error">{{ $message }}</p>@enderror
            @error('receipts.*')<p class="mt-1 text-xs text-error">{{ $message }}</p>@enderror
        </div>
        <div class="sm:col-span-2">
            <label class="form-label" for="proof_note">{{ __('Note') }}</label>
            <textarea class="form-input" id="proof_note" name="note" rows="2" maxlength="2000">{{ old('note', $evidence['note'] ?? '') }}</textarea>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-3 sm:col-span-2">
            @if ($receiptCount)
                <label class="inline-flex items-center gap-2 text-body">
                    <input type="checkbox" name="replace_receipts" value="1" @checked(old('replace_receipts'))>
                    {{ __('Replace the :count current screenshot(s)', ['count' => $receiptCount]) }}
                </label>
            @else
                <span></span>
            @endif
            <button type="submit" class="btn btn-primary btn-sm">{{ $evidence ? __('Update payment proof') : __('Save payment proof') }}</button>
        </div>
    </form>
</section>
