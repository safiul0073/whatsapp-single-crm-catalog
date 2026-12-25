<x-layouts.user :title="__('Manufacturing inquiries')">
    <div class="space-y-6">
        <header class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <a href="{{ route('user.manufacturing.dashboard') }}" class="text-sm text-primary hover:underline">← {{ __('Dashboard') }}</a>
                <h1 class="heading-3 text-title font-bold">{{ __('Manufacturing inquiries') }}</h1>
            </div>
        </header>

        <div class="card p-4 sm:p-5">
            <form method="GET" action="{{ route('user.manufacturing.inquiries.index') }}" class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center">
                <input type="search" name="search" value="{{ $search }}" class="form-input flex-1" placeholder="{{ __('Search number, product, name or phone') }}" aria-label="{{ __('Search inquiries') }}">
                <select name="status" class="form-input sm:w-48" aria-label="{{ __('Status') }}">
                    <option value="">{{ __('All statuses') }}</option>
                    @foreach ($statusLabels as $value => $label)
                        <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <select name="assigned" class="form-input sm:w-48" aria-label="{{ __('Merchandiser') }}">
                    <option value="">{{ __('Anyone') }}</option>
                    <option value="me" @selected($assigned === 'me')>{{ __('Assigned to me') }}</option>
                    @if ($merchandisers->isNotEmpty())
                        <option value="none" @selected($assigned === 'none')>{{ __('Unassigned') }}</option>
                        @foreach ($merchandisers as $member)
                            <option value="{{ $member->id }}" @selected($assigned === (string) $member->id)>{{ $member->name }}</option>
                        @endforeach
                    @endif
                </select>
                <x-ui.button type="submit" size="sm" variant="outline">{{ __('Filter') }}</x-ui.button>
            </form>

            <div class="overflow-x-auto">
                <table class="w-full min-w-[820px] text-left text-sm border-collapse">
                    <thead>
                        <tr class="border-b border-border-soft bg-neutral-50/75 text-xs font-semibold uppercase tracking-wider text-neutral-600">
                            <th class="py-3 px-4">{{ __('Inquiry') }}</th>
                            <th class="py-3 px-4">{{ __('Customer') }}</th>
                            <th class="py-3 px-4">{{ __('Product') }}</th>
                            <th class="py-3 px-4 text-right">{{ __('Qty') }}</th>
                            <th class="py-3 px-4">{{ __('Status') }}</th>
                            <th class="py-3 px-4">{{ __('Merchandiser') }}</th>
                            <th class="py-3 px-4">{{ __('Received') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border-soft">
                        @forelse ($inquiries as $inquiry)
                            <tr class="hover:bg-neutral-50/70 transition-colors">
                                <td class="py-3 px-4 font-semibold"><a href="{{ route('user.manufacturing.inquiries.show', $inquiry) }}" class="text-primary hover:underline">{{ $inquiry->number }}</a></td>
                                <td class="py-3 px-4">
                                    <span class="block text-title">{{ $inquiry->contact?->name ?? __('Customer') }}</span>
                                    <span class="block text-xs text-body">{{ $inquiry->contact?->phone ?? $inquiry->customer?->verified_phone }}</span>
                                </td>
                                <td class="py-3 px-4">{{ $inquiry->product_name }}</td>
                                <td class="py-3 px-4 text-right">{{ number_format($inquiry->total_qty) }}</td>
                                <td class="py-3 px-4">@include('manufacturing::user.partials-status-badge', ['status' => $inquiry->status, 'label' => $statusLabels[$inquiry->status]])</td>
                                <td class="py-3 px-4">{{ $inquiry->assignee?->name ?? '—' }}</td>
                                <td class="py-3 px-4 text-body">{{ $inquiry->created_at->local()->format('d M Y') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="py-10 text-center text-body">{{ __('No inquiries match these filters.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-4">{{ $inquiries->links() }}</div>
        </div>
    </div>
</x-layouts.user>
