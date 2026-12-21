<x-layouts.user :title="__('Messages').' · '.$inquiry->number">
    <div class="space-y-6">
        <header>
            <a href="{{ route('user.manufacturing.inquiries.show', $inquiry) }}" class="inline-flex items-center gap-1 text-sm text-primary hover:underline"><i class="ph ph-arrow-left"></i>{{ __('Back to :number', ['number' => $inquiry->number]) }}</a>
            <h1 class="heading-3 mt-1 font-bold text-title">{{ __('Messages') }}</h1>
        </header>

        @if ($errors->any())
            <div class="card border-error p-4 text-sm text-error" role="alert">
                <ul class="list-disc space-y-1 pl-5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="grid items-start gap-6 xl:grid-cols-3">
            <div class="min-w-0 xl:col-span-2">
                @include('manufacturing::user.inquiries.partials-messages')
            </div>
            <aside class="min-w-0 space-y-6">
                <section class="card space-y-3 p-4 sm:p-5">
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="heading-5">{{ $inquiry->number }}</h2>
                        @include('manufacturing::user.partials-status-badge', ['status' => $inquiry->status, 'label' => $statusLabel])
                    </div>
                    <p class="text-sm text-body"><span class="font-semibold text-title">{{ $inquiry->product_name }}</span> · {{ number_format($inquiry->total_qty) }} {{ __('pcs') }}@if ($inquiry->required_by) · {{ __('due :date', ['date' => $inquiry->required_by->format('d M Y')]) }}@endif</p>
                    <x-ui.button size="sm" variant="outline" class="w-full" href="{{ route('user.manufacturing.inquiries.show', $inquiry) }}">{{ __('Open inquiry') }}</x-ui.button>
                </section>
                @include('manufacturing::user.inquiries.partials-customer')
            </aside>
        </div>
    </div>
</x-layouts.user>
