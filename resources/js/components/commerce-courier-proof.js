import Alpine from 'alpinejs';

const ALLOWED_TYPES = {
    'image/jpeg': 'jpg',
    'image/png': 'png',
    'image/webp': 'webp',
    'application/pdf': 'pdf',
};

const MAX_BYTES = 5 * 1024 * 1024;

Alpine.data('commerceCourierProof', () => {
    'use strict';

    return {
        file: null,
        messages: {},
        previewUrl: null,
        error: '',
        dragging: false,
        init() {
            this.messages = { type: this.$el.dataset.typeError, size: this.$el.dataset.sizeError };
            this.$el.closest('form')?.addEventListener('paste', (event) => this.handlePaste(event));

            if (document.querySelector('[x-data="commerceCourierProof"]') === this.$el) {
                document.addEventListener('paste', (event) => {
                    if (event.target === document.body || event.target === document.documentElement) {
                        this.handlePaste(event);
                    }
                });
            }
        },
        get isPdf() {
            return this.file?.type === 'application/pdf';
        },
        get sizeLabel() {
            return this.file ? `${Math.max(1, Math.round(this.file.size / 1024))} KB` : '';
        },
        handlePaste(event) {
            const pasted = Array.from(event.clipboardData?.files ?? []);
            if (!pasted.length) {
                return;
            }

            event.preventDefault();
            this.accept(pasted.find((file) => ALLOWED_TYPES[file.type]) ?? pasted[0], true);
        },
        handleDrop(event) {
            this.dragging = false;
            const dropped = event.dataTransfer?.files?.[0];
            if (dropped) {
                this.accept(dropped, false);
            }
        },
        handleChange() {
            const chosen = this.$refs.input.files?.[0];
            if (!chosen) {
                this.reset(false);
                return;
            }

            this.accept(chosen, false, false);
        },
        accept(file, pasted, assign = true) {
            this.error = '';
            const extension = ALLOWED_TYPES[file.type];

            if (!extension) {
                this.reset();
                this.error = this.messages.type || 'Use a JPG, PNG, WebP image or a PDF.';
                return;
            }

            if (file.size > MAX_BYTES) {
                this.reset();
                this.error = this.messages.size || 'The file may not be larger than 5 MB.';
                return;
            }

            const named = pasted && (!file.name || file.name === `image.${extension}`)
                ? new File([file], `pasted-${Date.now()}.${extension}`, { type: file.type })
                : file;

            if (assign) {
                const transfer = new DataTransfer();
                transfer.items.add(named);
                this.$refs.input.files = transfer.files;
            }

            this.revoke();
            this.file = named;
            this.previewUrl = extension === 'pdf' ? null : URL.createObjectURL(named);
        },
        reset(clearError = true) {
            this.revoke();
            this.file = null;
            this.$refs.input.value = '';
            if (clearError) {
                this.error = '';
            }
        },
        revoke() {
            if (this.previewUrl) {
                URL.revokeObjectURL(this.previewUrl);
            }
            this.previewUrl = null;
        },
    };
});
