<section class="card scroll-mt-20 space-y-4 p-4 sm:p-6" id="files">
    <div class="flex items-center justify-between gap-2">
        <h2 class="heading-5">{{ __('Files') }}</h2>
        <span class="text-xs text-body">{{ trans_choice(':count file|:count files', $inquiry->files->count()) }}</span>
    </div>
    @if ($inquiry->files->isNotEmpty())
        <ul class="grid gap-2 text-sm lg:grid-cols-2">
            @foreach ($inquiry->files as $file)
                @php $url = route('user.manufacturing.inquiries.files.show', [$inquiry, $file->id]); @endphp
                <li class="flex items-center gap-3 rounded-md border border-border-default p-2">
                    <a href="{{ $url }}" class="flex min-w-0 flex-1 items-center gap-3" title="{{ __('Download') }}">
                        @if (in_array($file->mime, ['image/jpeg', 'image/png', 'image/webp'], true))
                            <img src="{{ $url }}" alt="" loading="lazy" class="h-12 w-12 shrink-0 rounded-sm bg-neutral-50 object-cover">
                        @else
                            <span class="grid h-12 w-12 shrink-0 place-items-center rounded-sm bg-neutral-50 text-xs font-bold uppercase text-neutral-500">{{ \Illuminate\Support\Str::limit(pathinfo($file->original_name, PATHINFO_EXTENSION), 4, '') ?: '?' }}</span>
                        @endif
                        <span class="min-w-0">
                            <span class="block truncate font-medium text-title hover:text-primary">{{ $file->original_name }}</span>
                            <span class="block truncate text-xs text-body">{{ $kindLabels[$file->kind] ?? $file->kind }} · {{ \Illuminate\Support\Number::fileSize((int) $file->size) }} · {{ $file->uploaded_by_type === 'staff' ? ($staffNames[$file->uploaded_by_id] ?? __('Staff')) : __('Customer') }}, {{ $file->created_at->local()->format('d M') }}</span>
                        </span>
                    </a>
                    @can('manufacturing.inquiries.manage')
                        <form method="POST" action="{{ route('user.manufacturing.inquiries.files.destroy', [$inquiry, $file->id]) }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="grid h-9 w-9 cursor-pointer place-items-center rounded-sm text-neutral-400 hover:bg-error/10 hover:text-error" aria-label="{{ __('Remove :file', ['file' => $file->original_name]) }}" data-confirm data-confirm-title="{{ __('Remove this file?') }}" data-confirm-message="{{ __('It is deleted for you and the customer. This cannot be undone.') }}" data-confirm-button="{{ __('Remove') }}"><i class="ph ph-trash text-base"></i></button>
                        </form>
                    @endcan
                </li>
            @endforeach
        </ul>
    @else
        <p class="text-sm text-body">{{ __('No designs, logos or tech packs yet.') }}</p>
    @endif
    @can('manufacturing.inquiries.manage')
        <form method="POST" action="{{ route('user.manufacturing.inquiries.files.store', $inquiry) }}" enctype="multipart/form-data" class="space-y-2 border-t border-border-soft pt-4" x-data="mfgFilePicker()">
            @csrf
            <p class="text-sm font-semibold text-title">{{ __('Add files for the customer') }}</p>
            <div class="flex gap-2 sm:max-w-md">
                <select name="kind" class="form-input form-input-sm" aria-label="{{ __('File type') }}">
                    @foreach ($kindLabels as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
                @include('manufacturing::user.inquiries.partials-file-button', ['name' => 'files[]', 'label' => __('Choose files'), 'accept' => '.'.implode(',.', \App\Modules\Manufacturing\Services\InquiryFileService::EXTENSIONS)])
            </div>
            @include('manufacturing::user.inquiries.partials-file-names')
            <x-ui.button type="submit" size="sm" x-show="names.length" x-cloak>{{ __('Upload') }}</x-ui.button>
        </form>
    @endcan
</section>
