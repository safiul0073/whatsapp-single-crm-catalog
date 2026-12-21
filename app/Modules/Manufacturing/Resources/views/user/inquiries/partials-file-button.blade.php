<label class="btn btn-sm btn-outline relative shrink-0 cursor-pointer focus-within:border-primary">
    <i class="ph ph-paperclip text-base"></i>
    <span>{{ $label }}</span>
    <input type="file" name="{{ $name }}" multiple accept="{{ $accept ?? '' }}" class="sr-only" @change="pick($event)">
</label>
