<div x-data="commerceCourierProof"
     data-type-error="{{ __('Use a JPG, PNG or WebP image, or a PDF.') }}"
     data-size-error="{{ __('The courier file may not be larger than 5 MB.') }}"
     tabindex="0"
     x-on:dragover.prevent="dragging = true"
     x-on:dragleave.prevent="dragging = false"
     x-on:drop.prevent="handleDrop($event)"
     x-bind:class="dragging ? 'border-primary bg-primary/5' : 'border-border-default'"
     class="rounded-lg border border-dashed p-4 outline-none transition focus-visible:ring-2 focus-visible:ring-primary/40">
    <div class="flex flex-wrap items-center gap-3">
        <input id="{{ $inputId }}" x-ref="input" x-on:change="handleChange()" class="form-input min-w-0 flex-1" type="file" name="proof_image" accept="image/png,image/jpeg,image/webp,application/pdf" aria-label="{{ __('Upload courier image or PDF') }}">
    </div>
    <p class="mt-2 flex items-center gap-1.5 text-xs text-body"><i class="ph ph-clipboard-text"></i>{{ __('Paste a screenshot (Ctrl/⌘+V) anywhere in this form, drop a file here, or choose one.') }}</p>

    <template x-if="file">
        <div class="mt-3 flex items-center gap-3 rounded-md border border-border-soft bg-section/60 p-2">
            <template x-if="previewUrl">
                <img x-bind:src="previewUrl" alt="{{ __('Courier image preview') }}" class="size-16 shrink-0 rounded-md object-cover">
            </template>
            <template x-if="isPdf">
                <div class="grid size-16 shrink-0 place-items-center rounded-md bg-error/10 text-error"><i class="ph ph-file-pdf text-3xl"></i></div>
            </template>
            <div class="min-w-0 flex-1">
                <p class="truncate text-sm font-medium text-title" x-text="file.name"></p>
                <p class="text-xs text-body" x-text="sizeLabel"></p>
            </div>
            <button type="button" x-on:click="reset()" class="inline-flex items-center gap-1 text-xs font-medium text-error hover:underline"><i class="ph ph-x"></i>{{ __('Clear') }}</button>
        </div>
    </template>
    <p class="form-hint text-error" x-show="error" x-text="error"></p>
</div>
