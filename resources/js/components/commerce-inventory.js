import Alpine from 'alpinejs';
import { closeDrawer, openDrawer, topDrawer } from './drawer.js';
import { closeModal, openModal, requestConfirm } from './modal.js';
import { showToast } from './toast.js';

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

const newKey = () => (window.crypto?.randomUUID ? window.crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-8xxx-xxxxxxxxxxxx'.replace(/x/g, () => Math.floor(Math.random() * 16).toString(16)));

// Keeps the returned counts limited to the product kind (wholesale, retail) the page shows.
const withMode = (url, mode) => (mode ? `${url}?mode=${mode}` : url);

// "Move to retail" for one color: shared by the inventory drawer and the product form's stock grid.
// The host component provides `product` (name, move_to_retail_url, colors, sizes, cells), dirtyCount() and afterMoveToRetail(payload).
const moveToRetailMethods = (config) => ({
    retail: { color: '', rows: [], saving: false, error: '', key: '', keepLevel: null },
    canMoveToRetail(ci) {
        'use strict';
        return Boolean(this.product.move_to_retail_url && (this.product.cells[ci] ?? []).some((cell) => cell && cell.available > 0));
    },
    openMoveToRetail(ci) {
        'use strict';
        const color = this.product.colors[ci];
        if (!color || this.dirtyCount()) {
            if (this.dirtyCount()) {
                showToast(config.labels.moveRetailDirty, '', 'warning');
            }
            return;
        }
        const rows = [];
        (this.product.cells[ci] ?? []).forEach((cell, si) => {
            if (cell && cell.available > 0) {
                rows.push({
                    variant_id: cell.id,
                    size: this.product.sizes[si] || '—',
                    sku: cell.sku,
                    available: cell.available,
                    selected: true,
                    quantity: cell.available,
                    price: Number(cell.retail_price || 0).toFixed(2),
                    weight_kg: Number(cell.weight_kg || 0).toFixed(3),
                });
            }
        });
        this.retail = { color: color.name, rows, saving: false, error: '', key: newKey(), keepLevel: null };
        openModal('move-to-retail-modal');
    },
    retailSelected() {
        'use strict';
        return this.retail.rows.filter((row) => row.selected);
    },
    retailPieces() {
        'use strict';
        return this.retailSelected().reduce((sum, row) => sum + (Number.parseInt(row.quantity, 10) || 0), 0);
    },
    retailWeight() {
        'use strict';
        return this.retailSelected().reduce((sum, row) => sum + (Number.parseInt(row.quantity, 10) || 0) * (Number(row.weight_kg) || 0), 0);
    },
    async submitMoveToRetail() {
        'use strict';
        const sizes = this.retailSelected().map((row) => ({ variant_id: row.variant_id, quantity: Number.parseInt(row.quantity, 10) || 0, price: row.price, weight_kg: row.weight_kg }));
        if (!sizes.length || this.retail.saving) {
            return;
        }
        this.retail.saving = true;
        this.retail.error = '';
        try {
            const response = await fetch(withMode(this.product.move_to_retail_url, config.mode), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ color: this.retail.color, idempotency_key: this.retail.key, sizes }),
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
                throw new Error(payload.errors ? Object.values(payload.errors).flat().join(' ') : (payload.message || config.labels.moveRetailError));
            }
            closeModal('move-to-retail-modal');
            showToast(payload.message, '', 'success');
            this.afterMoveToRetail(payload);
        } catch (error) {
            this.retail.error = error.message || config.labels.moveRetailError;
        } finally {
            this.retail.saving = false;
        }
    },
});

// Inventory page: product grid, the color x size stock drawer for one product, and the stock history drawer.
Alpine.data('commerceInventory', (config) => ({
    summary: config.summary,
    threshold: Number(config.threshold) || 0,
    bulkValue: '',
    history: { title: '', sku: '', loading: false, rows: [], error: '' },
    product: { name: '', selling_mode: '', edit_url: null, remove_color_url: null, move_to_retail_url: null, colors: [], sizes: [], cells: [], loading: false, saving: false, removingColor: null, error: '' },
    ...moveToRetailMethods(config),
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
        this.product = { name: '', selling_mode: '', edit_url: null, remove_color_url: null, move_to_retail_url: null, colors: [], sizes: [], cells: [], loading: true, saving: false, removingColor: null, error: '' };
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
        const { message, summary, retail_edit_url: retailEditUrl, ...matrix } = data;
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
            const response = await fetch(withMode(this.product.remove_color_url, config.mode), {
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
    afterMoveToRetail(payload) {
        'use strict';
        this.applyMatrix(payload);
        this.summary = payload.summary;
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
    hasPacks() {
        'use strict';
        return this.product.colors.some((color) => color.pack);
    },
    packPieces(color) {
        'use strict';
        return Object.values(color.pack ?? {}).reduce((sum, quantity) => sum + quantity, 0);
    },
    // Full wholesale packs a color can fill with the stock typed so far, or null when it has no pack.
    colorPacks(ci) {
        'use strict';
        const pack = this.product.colors[ci]?.pack;
        if (!pack) {
            return null;
        }
        return Math.min(...Object.entries(pack).map(([size, quantity]) => {
            const cell = this.product.cells[ci]?.[this.product.sizes.indexOf(size)];
            return cell?.active ? Math.floor(Math.max(0, this.cellValue(cell) - cell.reserved) / quantity) : 0;
        }));
    },
    totalPacks() {
        'use strict';
        return this.product.colors.reduce((sum, color, ci) => sum + (this.colorPacks(ci) ?? 0), 0);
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
                const response = await fetch(withMode(cell.adjust_url, config.mode), {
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

const labelKey = (value) => String(value ?? '').replace(/\s+/g, ' ').trim().toLowerCase();

// Product form, Pricing & MOQ step: the color x size stock grid, plus "Move to retail" for one color.
Alpine.data('commerceProductStock', (config) => ({
    ...moveToRetailMethods(config),
    stockGrid: config.stockGrid,
    disabledColors: { ...(config.disabledColors ?? {}) },
    isColorDisabled(ci) {
        'use strict';
        return Boolean(this.disabledColors[ci]);
    },
    toggleColor(ci) {
        'use strict';
        this.disabledColors[ci] = !this.disabledColors[ci];
    },
    savedGrid: JSON.parse(JSON.stringify(config.stockGrid)),
    product: { name: '', move_to_retail_url: null, colors: [], sizes: [], cells: [], ...(config.retailMove ?? {}) },
    retailEditUrl: null,
    rowTotal(ci) {
        'use strict';
        return Object.values(this.stockGrid[ci] || {}).reduce((sum, value) => sum + (Number.parseInt(value, 10) || 0), 0);
    },
    colTotal(si) {
        'use strict';
        return Object.keys(this.stockGrid).filter((ci) => !this.isColorDisabled(ci))
            .reduce((sum, ci) => sum + (Number.parseInt(this.stockGrid[ci][si], 10) || 0), 0);
    },
    get grandTotal() {
        'use strict';
        return Object.keys(this.stockGrid).filter((ci) => !this.isColorDisabled(ci)).reduce((sum, ci) => sum + this.rowTotal(ci), 0);
    },
    dirtyCount() {
        'use strict';
        return Object.keys(this.stockGrid).reduce((count, ci) => count + Object.keys(this.stockGrid[ci] || {})
            .filter((si) => (Number.parseInt(this.stockGrid[ci][si], 10) || 0) !== (Number.parseInt(this.savedGrid[ci]?.[si], 10) || 0)).length, 0);
    },
    matrixRow(ci) {
        'use strict';
        return this.product.colors.findIndex((color) => labelKey(color.name) === labelKey(config.colors[ci]));
    },
    // Lowest saved stock of a form color row, and whether any size sits above it.
    levelInfo(ci) {
        'use strict';
        const values = Object.values(this.savedGrid[ci] || {}).map((value) => Number.parseInt(value, 10) || 0);
        if (!values.length) {
            return { min: 0, uneven: false };
        }
        const min = Math.min(...values);
        return { min, uneven: values.some((value) => value > min) };
    },
    canLevel(ci, si) {
        'use strict';
        const info = this.levelInfo(ci);
        return Boolean(this.product.move_to_retail_url) && this.matrixRow(ci) !== -1 && info.uneven
            && (Number.parseInt(this.savedGrid[ci]?.[si], 10) || 0) === info.min;
    },
    // Lower every size of the color to its lowest size; the extra pieces go to retail.
    openLevel(ci) {
        'use strict';
        if (this.dirtyCount()) {
            showToast(config.labels.moveRetailDirty, '', 'warning');
            return;
        }
        const row = this.matrixRow(ci);
        const { min, uneven } = this.levelInfo(ci);
        if (row === -1 || !uneven) {
            return;
        }
        const rows = [];
        (this.product.cells[row] ?? []).forEach((cell, msi) => {
            const quantity = cell ? Math.min(cell.stock - min, cell.available) : 0;
            if (quantity > 0) {
                rows.push({
                    variant_id: cell.id,
                    size: this.product.sizes[msi] || '—',
                    sku: cell.sku,
                    available: cell.available,
                    selected: true,
                    quantity,
                    price: Number(cell.retail_price || 0).toFixed(2),
                    weight_kg: Number(cell.weight_kg || 0).toFixed(3),
                });
            }
        });
        if (!rows.length) {
            return;
        }
        this.retail = { color: this.product.colors[row].name, rows, saving: false, error: '', key: newKey(), keepLevel: min };
        openModal('move-to-retail-modal');
    },
    afterMoveToRetail(payload) {
        'use strict';
        const { message, summary, retail_edit_url: retailEditUrl, ...matrix } = payload;
        Object.assign(this.product, matrix);
        this.retailEditUrl = retailEditUrl ?? null;
        matrix.colors.forEach((color, mci) => {
            const ci = config.colors.findIndex((name) => labelKey(name) === labelKey(color.name));
            if (ci === -1) {
                return;
            }
            matrix.sizes.forEach((size, msi) => {
                const si = config.sizes.findIndex((name) => labelKey(name) === labelKey(size));
                const cell = matrix.cells[mci]?.[msi];
                if (si !== -1 && cell) {
                    this.stockGrid[ci][si] = cell.stock;
                    this.savedGrid[ci][si] = cell.stock;
                }
            });
        });
    },
}));
