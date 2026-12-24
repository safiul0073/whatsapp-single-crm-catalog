<x-layouts.user :title="__('Add a design')">
    <div class="mx-auto max-w-2xl space-y-5">
        <header>
            <a href="{{ route('user.commerce.trend-lab.index') }}" class="text-sm font-medium text-primary hover:underline"><i class="ph ph-arrow-left"></i> {{ __('Trend Lab') }}</a>
            <h1 class="heading-3 mt-1 font-bold text-title">{{ __('Add a design') }}</h1>
            <p class="mt-1 text-sm text-body">{{ __('Show an upcoming design and let customers vote before you make it.') }}</p>
        </header>
        <form method="POST" action="{{ route('user.commerce.trend-lab.store') }}" enctype="multipart/form-data" class="card space-y-4 p-4">
            @csrf
            @include('commerce::user.trend-lab.partials.fields')
            <button type="submit" class="btn btn-primary">{{ __('Open for votes') }}</button>
        </form>
    </div>
</x-layouts.user>
