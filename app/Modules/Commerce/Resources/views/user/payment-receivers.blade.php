@php
    $money = fn (int $minor) => \App\Modules\Commerce\Services\OrderMoney::decimal($minor, $precision);
    $input = 'w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:border-emerald-500 focus:ring-emerald-500 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100';
    $label = 'block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1';
    $card = 'rounded-2xl bg-white dark:bg-slate-900 p-5 shadow-xs';
    $primary = 'inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-500 transition';
    $ghost = 'inline-flex items-center gap-1.5 rounded-xl bg-slate-100 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-200 transition';
    $badge = fn (string $s) => match ($s) {
        'confirmed', 'received' => 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300',
        'pending', 'sent' => 'bg-amber-500/10 text-amber-700 dark:text-amber-300',
        default => 'bg-rose-500/10 text-rose-700 dark:text-rose-300',
    };
    $statusNames = ['pending' => __('Pending'), 'confirmed' => __('Confirmed'), 'rejected' => __('Rejected'), 'sent' => __('Sent to owner'), 'received' => __('Received')];
    $tabs = ['overview' => __('Overview'), 'entries' => __('Customer payments'), 'settlements' => __('Handovers'), 'receivers' => __('Receivers')];
    $activeTab = array_key_exists((string) request('tab'), $tabs) ? request('tab') : 'overview';
    $services = $perService->groupBy('payment_method_name');
@endphp
<x-layouts.user :title="__('Payment receivers')">
    <div x-data="{ tab: '{{ $activeTab }}' }" class="space-y-6">
        <header class="flex items-center gap-3">
            <span class="grid size-11 place-items-center rounded-2xl bg-emerald-600 text-white shadow-md shadow-emerald-600/20"><i class="ph ph-hand-coins text-2xl"></i></span>
            <div>
                <h1 class="text-xl font-bold text-slate-900 dark:text-white">{{ __('Payment receivers') }}</h1>
                <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">{{ __('Customers type the receiver name with their receipt. A matching account name sends the payment to that receiver; anything else waits in Unassigned. Receivers sign in at /receiver on your store.') }}</p>
            </div>
        </header>

        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
            @foreach(['pending_minor' => __('Waiting for confirmation'), 'confirmed_minor' => __('Confirmed received'), 'in_transit_minor' => __('Sent to you, not yet received'), 'balance_minor' => __('Still with receivers')] as $key => $name)
                <div class="{{ $card }}"><span class="text-xs text-slate-400 font-medium">{{ $name }}</span><span class="text-2xl font-bold text-slate-900 dark:text-white mt-1 block">{{ $currency }} {{ $money($totals[$key]) }}</span>@if($key === 'pending_minor')<span class="text-xs text-slate-500">{{ trans_choice(':count payment|:count payments', $totals['pending_count']) }}</span>@endif</div>
            @endforeach
        </div>

        @if($totals['unassigned_count'] > 0)
            <a href="{{ route('user.commerce.receivers.index', ['tab' => 'entries', 'status' => 'unassigned']) }}" class="rounded-2xl bg-amber-500/10 p-4 text-xs font-semibold text-amber-800 dark:text-amber-300 flex items-center gap-2.5"><i class="ph ph-warning-circle text-lg"></i><span>{{ trans_choice(':count customer payment has a receiver name that matches no account. Assign it to a receiver.|:count customer payments have receiver names that match no account. Assign them to a receiver.', $totals['unassigned_count']) }}</span></a>
        @endif
        @if(session('success'))
            <div class="rounded-2xl bg-emerald-500/10 p-4 text-xs font-medium text-emerald-800 dark:text-emerald-300 flex items-center gap-2.5"><i class="ph ph-check-circle text-lg text-emerald-600"></i><span>{{ session('success') }}</span></div>
        @endif
        @if($errors->any())
            <div role="alert" class="rounded-2xl bg-rose-500/10 p-4 text-xs font-medium text-rose-800 dark:text-rose-300">
                <ul class="list-disc pl-5 space-y-0.5">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            </div>
        @endif

        <nav class="flex gap-1 overflow-x-auto rounded-2xl bg-white p-1.5 shadow-xs dark:bg-slate-900">
            @foreach($tabs as $key => $name)
                <button type="button" x-on:click="tab = '{{ $key }}'" :class="tab === '{{ $key }}' ? 'bg-emerald-600 text-white' : 'text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800'" class="whitespace-nowrap rounded-xl px-4 py-2 text-xs font-semibold transition">{{ $name }}</button>
            @endforeach
        </nav>

        {{-- Overview --}}
        <section x-show="tab === 'overview'" class="grid gap-6 lg:grid-cols-2">
            <div class="{{ $card }} overflow-x-auto">
                <h2 class="text-sm font-bold text-slate-900 dark:text-white">{{ __('By receiver') }}</h2>
                <table class="mt-3 min-w-full text-xs text-slate-700 dark:text-slate-200">
                    <thead class="text-left text-slate-500"><tr><th class="py-2">{{ __('Receiver') }}</th><th class="py-2 text-right">{{ __('Pending') }}</th><th class="py-2 text-right">{{ __('Confirmed') }}</th><th class="py-2 text-right">{{ __('Handed over') }}</th><th class="py-2 text-right">{{ __('Balance') }}</th></tr></thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        @forelse($perReceiver as $row)
                            <tr>
                                <td class="py-2"><a href="{{ route('user.commerce.receivers.index', ['tab' => 'entries', 'receiver' => $row['receiver']->id]) }}" class="font-semibold hover:text-emerald-600">{{ $row['receiver']->name }}</a>@unless($row['receiver']->active)<span class="ml-1 text-slate-400">({{ __('inactive') }})</span>@endunless</td>
                                <td class="py-2 text-right">{{ $money($row['summary']['pending_minor']) }}</td>
                                <td class="py-2 text-right">{{ $money($row['summary']['confirmed_minor']) }}</td>
                                <td class="py-2 text-right">{{ $money($row['summary']['settled_minor']) }}</td>
                                <td class="py-2 text-right font-semibold">{{ $currency }} {{ $money($row['summary']['balance_minor']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="py-6 text-center text-slate-400">{{ __('No receivers yet. Add one in the Receivers tab.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="{{ $card }} overflow-x-auto">
                <h2 class="text-sm font-bold text-slate-900 dark:text-white">{{ __('By payment service') }}</h2>
                <table class="mt-3 min-w-full text-xs text-slate-700 dark:text-slate-200">
                    <thead class="text-left text-slate-500"><tr><th class="py-2">{{ __('Service') }}</th><th class="py-2 text-right">{{ __('Pending') }}</th><th class="py-2 text-right">{{ __('Confirmed') }}</th><th class="py-2 text-right">{{ __('Payments') }}</th></tr></thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        @forelse($services as $service => $rows)
                            <tr>
                                <td class="py-2 font-semibold">{{ $service }}</td>
                                <td class="py-2 text-right">{{ $money((int) $rows->where('status', 'pending')->sum('amount_minor')) }}</td>
                                <td class="py-2 text-right font-semibold">{{ $currency }} {{ $money((int) $rows->where('status', 'confirmed')->sum('amount_minor')) }}</td>
                                <td class="py-2 text-right">{{ (int) $rows->sum('entries') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="py-6 text-center text-slate-400">{{ __('No customer payments recorded yet.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        {{-- Customer payments --}}
        <section x-show="tab === 'entries'" x-cloak class="space-y-4">
            <form method="GET" class="{{ $card }} flex flex-wrap items-end gap-3">
                <input type="hidden" name="tab" value="entries">
                <div><label class="{{ $label }}">{{ __('Receiver') }}</label><select name="receiver" class="{{ $input }}"><option value="">{{ __('All') }}</option>@foreach($perReceiver as $row)<option value="{{ $row['receiver']->id }}" @selected((int) request('receiver') === $row['receiver']->id)>{{ $row['receiver']->name }}</option>@endforeach</select></div>
                <div><label class="{{ $label }}">{{ __('Status') }}</label><select name="status" class="{{ $input }}"><option value="">{{ __('All') }}</option>@foreach(\App\Modules\Commerce\Models\ReceiverEntry::STATUSES as $s)<option value="{{ $s }}" @selected(request('status') === $s)>{{ $statusNames[$s] }}</option>@endforeach<option value="unassigned" @selected(request('status') === 'unassigned')>{{ __('Unassigned') }}</option></select></div>
                <div><label class="{{ $label }}">{{ __('From') }}</label><input type="date" name="from" value="{{ request('from') }}" class="{{ $input }}"></div>
                <div><label class="{{ $label }}">{{ __('To') }}</label><input type="date" name="to" value="{{ request('to') }}" class="{{ $input }}"></div>
                <button class="{{ $primary }}">{{ __('Filter') }}</button>
            </form>
            <div class="{{ $card }} overflow-x-auto p-0">
                <table class="min-w-full text-xs">
                    <thead class="text-left text-slate-500 uppercase tracking-wider"><tr><th class="px-4 py-3">{{ __('Order') }}</th><th class="px-4 py-3">{{ __('Receiver') }}</th><th class="px-4 py-3">{{ __('Service') }}</th><th class="px-4 py-3">{{ __('Amount sent') }}</th><th class="px-4 py-3">{{ __('Transaction ID') }}</th><th class="px-4 py-3">{{ __('Status') }}</th><th class="px-4 py-3">{{ __('Date') }}</th><th class="px-4 py-3">{{ __('Actions') }}</th></tr></thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800 text-slate-700 dark:text-slate-200">
                        @forelse($entries as $entry)
                            <tr>
                                <td class="px-4 py-3"><a href="{{ route('user.commerce.orders.show', $entry->order_id) }}" class="font-semibold hover:text-emerald-600">{{ $entry->order?->number }}</a><a href="{{ route('user.commerce.orders.receipt', ['order' => $entry->order_id, 'preview' => 1]) }}" target="_blank" rel="noopener" class="block text-slate-400 hover:text-emerald-600">{{ __('View receipt') }}</a></td>
                                <td class="px-4 py-3">
                                    @if($entry->receiver)
                                        <span class="font-semibold">{{ $entry->receiver->name }}</span>
                                    @else
                                        <span class="rounded-full bg-amber-500/10 px-2 py-0.5 font-semibold text-amber-700">{{ __('Unassigned') }}</span>
                                    @endif
                                    @if($entry->receiver_name)<span class="block text-slate-400 mt-1">{{ __('Customer typed: :name', ['name' => $entry->receiver_name]) }}</span>@endif
                                    @if($canManage && $entry->status === 'pending')
                                        <form method="POST" action="{{ route('user.commerce.receivers.entries.assign', $entry) }}" class="mt-1.5 flex gap-1.5">
                                            @csrf @method('PUT')
                                            <select name="receiver_id" class="{{ $input }} min-w-28 py-1" required>
                                                <option value="">{{ $entry->receiver ? __('Move to…') : __('Choose…') }}</option>
                                                @foreach($perReceiver as $row)
                                                    @continue($row['receiver']->id === $entry->receiver_id)
                                                    <option value="{{ $row['receiver']->id }}">{{ $row['receiver']->name }}</option>
                                                @endforeach
                                            </select>
                                            <button class="{{ $ghost }}">{{ __('Assign') }}</button>
                                        </form>
                                    @endif
                                </td>
                                <td class="px-4 py-3">{{ $entry->payment_method_name }}</td>
                                <td class="px-4 py-3 font-semibold">{{ $entry->currency }} {{ $money($entry->amount_minor) }}@if($entry->order && \App\Modules\Commerce\Services\OrderMoney::minor($entry->order->total, $precision) !== $entry->amount_minor)<span class="block font-normal text-amber-600">{{ __('Order total :amount', ['amount' => $money(\App\Modules\Commerce\Services\OrderMoney::minor($entry->order->total, $precision))]) }}</span>@endif</td>
                                <td class="px-4 py-3">{{ $entry->transaction_id }}</td>
                                <td class="px-4 py-3"><span class="rounded-full px-2 py-0.5 font-semibold {{ $badge($entry->status) }}">{{ $statusNames[$entry->status] ?? $entry->status }}</span>@if($entry->decided_by_type)<span class="block text-slate-400 mt-1">{{ $entry->decided_by_type === 'receiver' ? __('by receiver') : __('by store') }}</span>@endif @if($entry->note)<span class="block text-slate-400 mt-1">{{ $entry->note }}</span>@endif</td>
                                <td class="px-4 py-3 text-slate-500">{{ $entry->created_at?->local()->format('d M Y h:i A') }}</td>
                                <td class="px-4 py-3">
                                    @if($canManage && $entry->status === 'pending')
                                        <form method="POST" action="{{ route('user.commerce.receivers.entries.decide', $entry) }}" class="flex flex-wrap gap-1.5">
                                            @csrf @method('PUT')
                                            <input name="note" placeholder="{{ __('Note') }}" maxlength="500" class="{{ $input }} min-w-28">
                                            @if($entry->receiver_id)<button name="status" value="confirmed" class="rounded-xl bg-emerald-500/10 px-3 py-1.5 font-semibold text-emerald-700">{{ __('Confirm') }}</button>@endif
                                            <button name="status" value="rejected" class="rounded-xl bg-rose-500/10 px-3 py-1.5 font-semibold text-rose-700">{{ __('Reject') }}</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="px-4 py-10 text-center text-slate-400">{{ __('No customer payments found.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $entries->appends(['tab' => 'entries'])->links() }}
        </section>

        {{-- Handovers --}}
        <section x-show="tab === 'settlements'" x-cloak class="space-y-4">
            <div class="{{ $card }} overflow-x-auto p-0">
                <table class="min-w-full text-xs">
                    <thead class="text-left text-slate-500 uppercase tracking-wider"><tr><th class="px-4 py-3">{{ __('Receiver') }}</th><th class="px-4 py-3">{{ __('Amount') }}</th><th class="px-4 py-3">{{ __('Sent via') }}</th><th class="px-4 py-3">{{ __('Reference') }}</th><th class="px-4 py-3">{{ __('Status') }}</th><th class="px-4 py-3">{{ __('Date') }}</th><th class="px-4 py-3">{{ __('Actions') }}</th></tr></thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800 text-slate-700 dark:text-slate-200">
                        @forelse($settlements as $settlement)
                            <tr>
                                <td class="px-4 py-3 font-semibold">{{ $settlement->receiver?->name }}</td>
                                <td class="px-4 py-3 font-semibold">{{ $settlement->currency }} {{ $money($settlement->amount_minor) }}</td>
                                <td class="px-4 py-3">{{ $settlement->method }}</td>
                                <td class="px-4 py-3">{{ $settlement->reference }}@if($settlement->note)<span class="block text-slate-400">{{ $settlement->note }}</span>@endif @if($settlement->proof_path)<a href="{{ route('user.commerce.receivers.settlements.proof', $settlement) }}" target="_blank" rel="noopener" class="block text-emerald-600 hover:underline">{{ __('View proof') }}</a>@endif</td>
                                <td class="px-4 py-3"><span class="rounded-full px-2 py-0.5 font-semibold {{ $badge($settlement->status) }}">{{ $statusNames[$settlement->status] ?? $settlement->status }}</span></td>
                                <td class="px-4 py-3 text-slate-500">{{ $settlement->created_at?->local()->format('d M Y h:i A') }}@if($settlement->received_at)<span class="block">{{ __('Received :date', ['date' => $settlement->received_at->local()->format('d M Y')]) }}</span>@endif</td>
                                <td class="px-4 py-3">
                                    @if($canManage && $settlement->status === 'sent')
                                        <form method="POST" action="{{ route('user.commerce.receivers.settlements.received', $settlement) }}">
                                            @csrf @method('PUT')
                                            <button class="rounded-xl bg-emerald-500/10 px-3 py-1.5 font-semibold text-emerald-700">{{ __('Mark received') }}</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-10 text-center text-slate-400">{{ __('No handovers recorded yet.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $settlements->appends(['tab' => 'settlements'])->links() }}
        </section>

        {{-- Receivers --}}
        <section x-show="tab === 'receivers'" x-cloak class="grid gap-6 lg:grid-cols-3">
            <div class="{{ $card }} lg:col-span-2 space-y-3">
                <h2 class="text-sm font-bold text-slate-900 dark:text-white">{{ __('Receivers') }}</h2>
                <p class="text-xs text-slate-500">{{ __('Open a receiver to add the accounts they receive money on. Customers choose the service at checkout and type the account name you gave them.') }}</p>
                <datalist id="receiver-services">@foreach(['Zelle', 'Venmo', 'Cash App', 'Chime', 'Remitly', 'Western Union', 'MoneyGram'] as $service)<option value="{{ $service }}"></option>@endforeach</datalist>
                @forelse($perReceiver as $row)
                    @php($receiver = $row['receiver'])
                    <details class="rounded-xl border border-slate-100 dark:border-slate-800">
                        <summary class="flex cursor-pointer items-center justify-between gap-3 px-4 py-3 text-xs">
                            <span><span class="font-semibold text-slate-900 dark:text-white">{{ $receiver->name }}</span> <span class="text-slate-400">· {{ $receiver->username }}</span>@if($receiver->phone)<span class="text-slate-400"> · {{ $receiver->phone }}</span>@endif</span>
                            <span class="rounded-full px-2 py-0.5 font-semibold {{ $receiver->active ? 'bg-emerald-500/10 text-emerald-700' : 'bg-slate-100 text-slate-500' }}">{{ $receiver->active ? __('Active') : __('Inactive') }}</span>
                        </summary>
                        <div class="border-t border-slate-100 p-4 dark:border-slate-800">
                            <h3 class="text-xs font-bold text-slate-800 dark:text-slate-100">{{ __('Payment accounts') }}</h3>
                            <p class="text-[11px] text-slate-400">{{ __('The name on each account, as customers will type it. Never shown on the storefront.') }}</p>
                            <ul class="mt-2 space-y-1.5 text-xs text-slate-700 dark:text-slate-200">
                                @forelse($receiver->accounts as $account)
                                    <li class="flex items-center justify-between gap-2 rounded-lg bg-slate-50 px-3 py-1.5 dark:bg-slate-800">
                                        <span><span class="font-semibold">{{ $account->service }}</span> · {{ $account->account_name }}</span>
                                        @if($canManage)
                                            <form method="POST" action="{{ route('user.commerce.receivers.accounts.destroy', [$receiver, $account]) }}">
                                                @csrf @method('DELETE')
                                                <button class="text-rose-600 hover:underline" aria-label="{{ __('Remove account') }}"><i class="ph ph-trash"></i></button>
                                            </form>
                                        @endif
                                    </li>
                                @empty
                                    <li class="text-slate-400">{{ __('No accounts yet. Add one so receipts match automatically.') }}</li>
                                @endforelse
                            </ul>
                            @if($canManage)
                                <form method="POST" action="{{ route('user.commerce.receivers.accounts.store', $receiver) }}" class="mt-2 flex flex-wrap gap-1.5">
                                    @csrf
                                    <input name="service" list="receiver-services" placeholder="{{ __('Service, e.g. Cash App') }}" maxlength="100" required class="{{ $input }} min-w-32 flex-1">
                                    <input name="account_name" placeholder="{{ __('Name on the account') }}" maxlength="120" required class="{{ $input }} min-w-32 flex-1">
                                    <button class="{{ $ghost }}"><i class="ph ph-plus"></i> {{ __('Add account') }}</button>
                                </form>
                            @endif
                        </div>
                        @if($canManage)
                            <form method="POST" action="{{ route('user.commerce.receivers.update', $receiver) }}" class="grid gap-3 border-t border-slate-100 p-4 sm:grid-cols-2 dark:border-slate-800">
                                @csrf @method('PUT')
                                <div><label class="{{ $label }}">{{ __('Name') }}</label><input name="name" value="{{ $receiver->name }}" maxlength="120" required class="{{ $input }}"></div>
                                <div><label class="{{ $label }}">{{ __('Username') }}</label><input name="username" value="{{ $receiver->username }}" maxlength="60" required class="{{ $input }}"></div>
                                <div><label class="{{ $label }}">{{ __('Phone') }}</label><input name="phone" value="{{ $receiver->phone }}" maxlength="40" class="{{ $input }}"></div>
                                <div><label class="{{ $label }}">{{ __('New password (leave blank to keep)') }}</label><input type="password" name="password" minlength="8" maxlength="100" autocomplete="new-password" class="{{ $input }}"></div>
                                <label class="inline-flex items-center gap-2 text-xs text-slate-700 dark:text-slate-200"><input type="checkbox" name="active" value="1" @checked($receiver->active) class="rounded border-slate-300 text-emerald-600"> {{ __('Can sign in and receive payments') }}</label>
                                <div class="flex justify-end gap-2 sm:col-span-2">
                                    <button class="{{ $primary }}">{{ __('Save') }}</button>
                                </div>
                            </form>
                            <form method="POST" action="{{ route('user.commerce.receivers.destroy', $receiver) }}" class="px-4 pb-4">
                                @csrf @method('DELETE')
                                <button class="text-xs font-semibold text-rose-600 hover:underline">{{ __('Remove receiver (only without history)') }}</button>
                            </form>
                        @endif
                    </details>
                @empty
                    <p class="py-6 text-center text-xs text-slate-400">{{ __('No receivers yet.') }}</p>
                @endforelse
            </div>
            @if($canManage)
                <form method="POST" action="{{ route('user.commerce.receivers.store') }}" class="{{ $card }} space-y-3">
                    @csrf
                    <h2 class="text-sm font-bold text-slate-900 dark:text-white">{{ __('Add receiver') }}</h2>
                    <div><label class="{{ $label }}">{{ __('Name') }}</label><input name="name" value="{{ old('name') }}" maxlength="120" required class="{{ $input }}"></div>
                    <div><label class="{{ $label }}">{{ __('Username') }}</label><input name="username" value="{{ old('username') }}" maxlength="60" required class="{{ $input }}"></div>
                    <div><label class="{{ $label }}">{{ __('Phone') }}</label><input name="phone" value="{{ old('phone') }}" maxlength="40" class="{{ $input }}"></div>
                    <div><label class="{{ $label }}">{{ __('Password') }}</label><input type="password" name="password" minlength="8" maxlength="100" required autocomplete="new-password" class="{{ $input }}"></div>
                    <input type="hidden" name="active" value="1">
                    <button class="{{ $primary }}"><i class="ph ph-plus"></i> {{ __('Add receiver') }}</button>
                </form>
            @endif
        </section>
    </div>
</x-layouts.user>
