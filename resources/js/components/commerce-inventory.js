import Alpine from 'alpinejs';
import { closeDrawer, openDrawer, topDrawer } from './drawer.js';
import { requestConfirm } from './modal.js';
import { showToast } from './toast.js';

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

const newKey = () => (window.crypto?.randomUUID ? window.crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-8xxx-xxxxxxxxxxxx'.replace(/x/g, () => Math.floor(Math.random() * 16).toString(16)));

// Inventory page: product grid, the color x size stock drawer for one product, and the stock history drawer.
Alpine.data('commerceInventory', (config) => ({
    summary: config.summary,
    threshold: Number(config.threshold) || 0,
    bulkValue: '',
    history: { title: '', sku: '', loading: false, rows: [], error: '' },
    product: { name: '', edit_url: null, remove_color_url: null, colors: [], sizes: [], cells: [], loading: false, saving: false, removingColor: null, error: '' },
    init() {
        'use strict';
        // Ask before the product drawer closes (close button or overlay) with unsaved edits.
        document.addEventListener('click', (event) => {
            const drawer = document.getElementById('inventory-product-drawer');
            if (!drawer?.classList.contains('active') || !this.dirtyCount()) {
                return;
            }
            const closing = (event.target.id === 'drawerOverlay' && topDrawer() === drawer) || event.target.closest('#inventory-product-drawer [data-drawer-close]');
            if (!closing) {
                return;
            }
            event.stopImmediatePropagation();
            event.preventDefault();
            requestConfirm({ title: config.labels.discardTitle, message: config.labels.discard, confirmText: config.labels.discardButton, cancelText: config.labels.keepEditing, variant: 'warning' }).then((discard) => {
                if (discard) {
                    this.resetMatrix();
                    closeDrawer(drawer);
                }
            });
        }, true);
    },
    async openProduct(url) {
        'use strict';
        this.bulkValue = '';
        this.product = { name: '', edit_url: null, remove_color_url: null, colors: [], sizes: [], cells: [], loading: true, saving: false, removingColor: null, error: '' };
        openDrawer('inventory-product-drawer');
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) {
                throw new Error(config.labels.productError);
            }
            this.applyMatrix(await response.json());
        } catch (error) {
            this.product.error = error.message || config.labels.productError;
        } finally {
            this.product.loading = false;
        }
    },
    applyMatrix(data) {
        'use strict';
        const { message, summary, ...matrix } = data;
        const cells = matrix.cells.map((row) => row.map((cell) => (cell ? { ...cell, draft: cell.stock } : null)));
        // Colors with the most stock first.
        const stockOf = (row) => row.reduce((sum, cell) => sum + (cell ? Number(cell.stock) || 0 : 0), 0);
        const order = matrix.colors.map((color, ci) => ci).sort((a, b) => stockOf(cells[b]) - stockOf(cells[a]));
        matrix.colors = order.map((ci) => matrix.colors[ci]);
        matrix.cells = order.map((ci) => cells[ci]);
        Object.assign(this.product, matrix);
    },
    canRemoveColor(color) {
        'use strict';
        return Boolean(this.product.remove_color_url && color.name && this.product.colors.length > 1);
    },
    async removeColor(ci) {
        'use strict';
        const color = this.product.colors[ci];
        if (!color || this.product.saving || this.product.removingColor !== null) {
            return;
        }
        const variants = (this.product.cells[ci] ?? []).filter(Boolean).length;
        const units = this.rowTotal(ci);
        let message = config.labels.removeColorConfirm.replace(':variants', variants).replace(':units', units.toLocaleString());
        if (this.dirtyCount()) {
            message += ` ${config.labels.removeColorDirty}`;
        }
        const confirmed = await requestConfirm({ title: config.labels.removeColorTitle.replace(':color', color.name), message, confirmText: config.labels.removeColorButton, cancelText: config.labels.cancel, variant: 'danger', icon: 'ph-trash' });
        if (!confirmed) {
            return;
        }
        this.product.removingColor = ci;
        try {
            const response = await fetch(this.product.remove_color_url, {
                method: 'DELETE',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ color: color.name }),
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
                const message = payload.errors ? Object.values(payload.errors).flat().join(' ') : payload.message;
                throw new Error(message || config.labels.removeColorError);
            }
            this.applyMatrix(payload);
            this.summary = payload.summary;
            showToast(payload.message, '', 'success');
        } catch (error) {
            showToast(config.labels.removeColorError, error.message, 'error');
        } finally {
            this.product.removingColor = null;
        }
    },
    cellValue(cell) {
        'use strict';
        return cell ? Number.parseInt(cell.draft, 10) || 0 : 0;
    },
    rowTotal(ci) {
        'use strict';
        return (this.product.cells[ci] ?? []).reduce((sum, cell) => sum + this.cellValue(cell), 0);
    },
    colTotal(si) {
        'use strict';
        return this.product.cells.reduce((sum, row) => sum + this.cellValue(row[si]), 0);
    },
    grandTotal() {
        'use strict';
        return this.product.cells.reduce((sum, row, ci) => sum + this.rowTotal(ci), 0);
    },
    stateOf(cell) {
        'use strict';
        const value = this.cellValue(cell);
        if (value <= 0) {
            return 'out';
        }
        return value <= this.threshold ? 'low' : 'ok';
    },
    outCount() {
        'use strict';
        return this.product.cells.flat().filter((cell) => cell && this.stateOf(cell) === 'out').length;
    },
    lowCount() {
        'use strict';
        return this.product.cells.flat().filter((cell) => cell && this.stateOf(cell) === 'low').length;
    },
    setAll() {
        'use strict';
        const value = Number.parseInt(this.bulkValue, 10);
        if (Number.isNaN(value) || value < 0) {
            return;
        }
        this.product.cells.flat().forEach((cell) => {
            if (cell) {
                cell.draft = Math.min(value, 100000);
            }
        });
    },
    isDirty(cell) {
        'use strict';
        return cell !== null && this.cellValue(cell) !== cell.stock;
    },
    dirtyCells() {
        'use strict';
        return this.product.cells.flat().filter((cell) => this.isDirty(cell));
    },
    dirtyCount() {
        'use strict';
        return this.dirtyCells().length;
    },
    resetMatrix() {
        'use strict';
        this.product.cells.flat().forEach((cell) => {
            if (cell) {
                cell.draft = cell.stock;
            }
        });
        this.bulkValue = '';
    },
    async saveMatrix() {
        'use strict';
        if (this.product.saving) {
            return;
        }
        this.product.saving = true;
        const failures = [];
        let saved = 0;
        for (const cell of this.dirtyCells()) {
            const quantity = Math.max(0, this.cellValue(cell));
            try {
                const response = await fetch(cell.adjust_url, {
                    method: 'PATCH',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify({ mode: 'set', quantity, reason: 'correction', note: null, idempotency_key: newKey() }),
                });
                const payload = await response.json().catch(() => ({}));
                if (!response.ok) {
                    const message = payload.errors ? Object.values(payload.errors).flat().join(' ') : payload.message;
                    throw new Error(message || config.labels.saveError);
                }
                Object.assign(cell, { stock: payload.stock_quantity, draft: payload.stock_quantity, reserved: payload.reserved, available: payload.available, status: payload.status });
                this.summary = payload.summary;
                saved += 1;
            } catch (error) {
                failures.push(`${cell.sku}: ${error.message}`);
            }
        }
        this.product.saving = false;
        if (saved > 0) {
            showToast(config.labels.saved, '', 'success');
        }
        if (failures.length) {
            showToast(config.labels.saveError, failures.join(' '), 'error');
        }
    },
    onUpdated(event) {
        'use strict';
        this.summary = event.detail.summary;
    },
    async openHistory(url, title, sku) {
        'use strict';
        this.history = { title, sku, loading: true, rows: [], error: '' };
        openDrawer('inventory-history-drawer');
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) {
                throw new Error(config.labels.historyError);
            }
            this.history.rows = (await response.json()).data ?? [];
        } catch (error) {
            this.history.error = error.message || config.labels.historyError;
        } finally {
            this.history.loading = false;
        }
    },
}));
