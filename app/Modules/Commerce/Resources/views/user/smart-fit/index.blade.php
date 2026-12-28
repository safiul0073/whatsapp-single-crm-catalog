<x-layouts.user :title="__('Smart Fit')">
    @php
        $canManage = auth()->user()?->can('commerce.products.manage');
        $tabs = ['products' => __('Products'), 'rules' => __('Rules'), 'feedback' => __('Buyer feedback')];
    @endphp
    <div class="space-y-5">
        <header>
            <p class="text-xs font-semibold uppercase tracking-wider text-primary">{{ __('Commerce Management') }}</p>
            <h1 class="heading-3 font-bold text-title">{{ __('Smart Fit') }}</h1>
            <p class="mt-1 text-sm text-body">{{ __('Customers tap Find My Size on a product and get a size from its own chart.') }}</p>
        </header>

        <section class="card flex items-start justify-between gap-4 p-4">
            <div>
                <h2 class="text-base font-semibold text-title">{{ __('Show Find My Size on the store') }}</h2>
                <p class="mt-1 text-sm text-body">{{ __('It appears only on products whose size chart is ready.') }}</p>
            </div>
            @if($canManage)
                <form method="POST" action="{{ route('user.commerce.smart-fit.settings') }}">
                    @csrf
                    @method('PUT')
                    <x-forms.switch name="enabled" :checked="$enabled" unchecked-value="0" submit-on-change :title="__('Show Find My Size on the store')" />
                </form>
            @else
                <span class="text-sm font-medium text-title">{{ $enabled ? __('On') : __('Off') }}</span>
            @endif
        </section>

        <nav class="visitor-tabs" aria-label="{{ __('Smart Fit pages') }}">
            @foreach($tabs as $key => $label)
                <a href="{{ route('user.commerce.smart-fit.index', ['tab' => $key]) }}" class="visitor-tab {{ $tab === $key ? 'visitor-tab-active' : '' }}" @if($tab === $key) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>

        @include('commerce::user.smart-fit.'.$tab)
    </div>
</x-layouts.user>
