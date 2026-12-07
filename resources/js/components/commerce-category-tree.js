import Alpine from 'alpinejs';

// Category page: drag a category onto another to nest it, or onto the root zone to make it a main category.
Alpine.data('categoryTreeDnd', () => ({
    dragId: null,
    overId: null,
    changes: {},

    rootEl: null,
    saving: false,

    init() {
        'use strict';
        this.rootEl = this.$el;
        window.addEventListener('beforeunload', (event) => {
            if (!this.saving && this.changeCount() > 0) {
                event.preventDefault();
            }
        });
    },

    changeCount() {
        return Object.keys(this.changes).length;
    },

    rowOf(id) {
        return this.rootEl.querySelector(`[data-category-row="${id}"]`);
    },

    start(event, id) {
        this.dragId = String(id);
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', this.dragId);
    },

    end() {
        this.dragId = null;
        this.overId = null;
    },

    canDropOn(targetId) {
        if (this.dragId === null) {
            return false;
        }
        if (targetId === null) {
            return true;
        }
        const dragged = this.rowOf(this.dragId);
        const target = this.rowOf(targetId);

        return Boolean(dragged && target && !dragged.contains(target));
    },

    over(event, targetId) {
        const key = targetId === null ? 'root' : String(targetId);
        if (!this.canDropOn(targetId === null ? null : key)) {
            return;
        }
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        this.overId = key;
    },

    leave(targetId) {
        const key = targetId === null ? 'root' : String(targetId);
        if (this.overId === key) {
            this.overId = null;
        }
    },

    drop(event, targetId) {
        event.preventDefault();
        const target = targetId === null ? null : String(targetId);
        if (!this.canDropOn(target)) {
            this.end();
            return;
        }
        const dragged = this.rowOf(this.dragId);
        const list = target === null ? this.rootEl.querySelector('[data-root-list]') : this.childListOf(target);
        list.appendChild(dragged);
        dragged.dataset.depth = target === null ? '0' : String(Number(this.rowOf(target).dataset.depth) + 1);
        this.indent(dragged);

        const original = dragged.dataset.originalParent || null;
        if ((original ?? null) === target) {
            delete this.changes[this.dragId];
        } else {
            this.changes[this.dragId] = target;
        }
        this.end();
    },

    childListOf(targetId) {
        const row = this.rowOf(targetId);
        let list = row.querySelector(':scope > [data-children]');
        if (!list) {
            list = document.createElement('ul');
            list.setAttribute('data-children', '');
            row.appendChild(list);
        }
        list.hidden = false;
        const data = Alpine.$data(row);
        if (data && 'expanded' in data) {
            data.expanded = true;
        }

        return list;
    },

    indent(row) {
        const pads = ['pl-3', 'pl-10', 'pl-[4.25rem]', 'pl-24'];
        row.querySelectorAll('[data-category-row]').forEach((child) => {
            child.dataset.depth = String(Number(child.parentElement.closest('[data-category-row]').dataset.depth) + 1);
        });
        [row, ...row.querySelectorAll('[data-category-row]')].forEach((item) => {
            const line = item.querySelector(':scope > [data-category-line]');
            line.classList.remove(...pads);
            line.classList.add(pads[Math.min(Number(item.dataset.depth), 3)]);
        });
    },

    moves() {
        return Object.entries(this.changes).map(([id, parentId]) => ({ id, parentId: parentId ?? '' }));
    },

    cancel() {
        this.changes = {};
        window.location.reload();
    },
}));
