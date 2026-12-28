{{-- Buttons that put in the words the server fills with the real names, prices and time. $box is the x-ref of the message box. --}}
<div class="flex flex-wrap gap-1.5" role="group" aria-label="{{ __('Add to the message') }}">
    @foreach (['{name}' => __('Name'), '{items}' => __('Products'), '{total}' => __('Old total'), '{discount}' => __('Discount'), '{new_total}' => __('New total'), '{time}' => __('Time'), '{store}' => __('Store name')] as $word => $label)
        <button type="button" class="live-chat-tag" x-on:click="putWord($refs.{{ $box }}, '{{ $word }}')">{{ $label }}</button>
    @endforeach
</div>
