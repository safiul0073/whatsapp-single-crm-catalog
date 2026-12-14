<x-layouts.user>
    <x-slot:title>
        {{ __('Add Shipping Method') }}
    </x-slot:title>

    <div class="px-4 sm:px-6 lg:px-8 py-8 w-full max-w-9xl mx-auto">
        <div class="mb-8">
            <a href="{{ route('user.shipping.methods.index') }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-neutral-500 hover:text-neutral-900 transition-colors">
                <i class="ph ph-arrow-left"></i>
                {{ __('Back to Shipping Methods') }}
            </a>
            <h1 class="text-2xl md:text-3xl text-neutral-800 font-bold mt-2">{{ __('Add Shipping Method') }}</h1>
        </div>

        @include('shipping::user.methods.form', ['method' => null, 'action' => route('user.shipping.methods.store')])
    </div>
</x-layouts.user>
