<x-layouts.user>
    <x-slot:title>
        {{ __('Edit Shipping Method: :name', ['name' => $method->name]) }}
    </x-slot:title>

    <div class="px-4 sm:px-6 lg:px-8 py-8 w-full max-w-9xl mx-auto">
        <div class="mb-8 flex items-center justify-between">
            <div>
                <a href="{{ route('user.shipping.methods.index') }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-neutral-500 hover:text-neutral-900 transition-colors">
                    <i class="ph ph-arrow-left"></i>
                    {{ __('Back to Shipping Methods') }}
                </a>
                <h1 class="text-2xl md:text-3xl text-neutral-800 font-bold mt-2">{{ $method->name }}</h1>
            </div>
            
            <form
                action="{{ route('user.shipping.methods.destroy', $method) }}"
                method="POST"
                data-confirm
                data-confirm-title="{{ __('Delete Shipping Method?') }}"
                data-confirm-message="{{ __('Are you sure you want to delete this shipping method?') }}"
                data-confirm-button="{{ __('Delete Method') }}"
                data-confirm-variant="danger"
                data-confirm-icon="ph-trash"
            >
                @csrf
                @method('DELETE')
                <x-ui.button type="submit" variant="danger">
                    <i class="ph ph-trash"></i>
                    <span>{{ __('Delete Method') }}</span>
                </x-ui.button>
            </form>
        </div>

        @include('shipping::user.methods.form', ['action' => route('user.shipping.methods.update', $method)])
    </div>
</x-layouts.user>
