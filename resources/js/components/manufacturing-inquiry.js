// Line editors for custom manufacturing costings and quotations.
// Totals here are an estimate; the server recalculates them in minor units on save.
const parse = (value, fallback) => {
    try {
        return JSON.parse(value || '') ?? fallback;
    } catch {
        return fallback;
    }
};

// 1/10000 units avoid floating-point drift in the estimate.
const toUnits = (value) => {
    const number = Number(value);
    return Number.isFinite(number) && number > 0 ? Math.round(number * 10000) : 0;
};
const fromUnits = (units) => (units / 10000).toFixed(2);

let nextKey = 1;

window.mfgCostingEditor = function mfgCostingEditor() {
    'use strict';

    return {
        lines: [],
        quantity: 1,
        margin: 0,

        init() {
            const data = this.$el.dataset;
            this.quantity = Number(data.quantity) || 1;
            this.margin = Number(data.margin) || 0;
            const lines = parse(data.lines, []);
            this.lines = (lines.length ? lines : [{ category: 'fabric', basis: 'per_piece', qty: 1, unit_cost: '' }])
                .map((line) => ({ key: nextKey++, description: '', ...line }));
        },

        add(category = 'other') {
            this.lines.push({ key: nextKey++, category, description: '', basis: 'per_piece', qty: 1, unit_cost: '' });
        },

        remove(index) {
            if (this.lines.length > 1) {
                this.lines.splice(index, 1);
            }
        },

        lineUnits(line) {
            const perUnit = Math.round((toUnits(line.qty) * toUnits(line.unit_cost)) / 10000);
            return line.basis === 'per_order' ? perUnit : perUnit * (Number(this.quantity) || 0);
        },

        totalUnits() {
            return this.lines.reduce((sum, line) => sum + this.lineUnits(line), 0);
        },

        lineTotal(line) {
            return fromUnits(this.lineUnits(line));
        },

        total() {
            return fromUnits(this.totalUnits());
        },

        unitCost() {
            const qty = Number(this.quantity) || 1;
            return fromUnits(Math.ceil(this.totalUnits() / qty));
        },

        unitPrice() {
            const qty = Number(this.quantity) || 1;
            const cost = Math.ceil(this.totalUnits() / qty);
            return fromUnits(Math.round(cost * (1 + (Number(this.margin) || 0) / 100)));
        },
    };
};

window.mfgQuotationEditor = function mfgQuotationEditor() {
    'use strict';

    return {
        items: [],
        discount: '',

        init() {
            const data = this.$el.dataset;
            this.discount = data.discount || '';
            const items = parse(data.items, []);
            this.items = (items.length ? items : [{ description: '', quantity: 1, unit_price: '' }])
                .map((item) => ({ key: nextKey++, ...item }));
        },

        add() {
            this.items.push({ key: nextKey++, description: '', quantity: 1, unit_price: '' });
        },

        remove(index) {
            if (this.items.length > 1) {
                this.items.splice(index, 1);
            }
        },

        applyPrice(price) {
            this.items.forEach((item) => {
                item.unit_price = price;
            });
        },

        lineUnits(item) {
            return toUnits(item.unit_price) * (Math.floor(Number(item.quantity)) || 0);
        },

        lineTotal(item) {
            return fromUnits(this.lineUnits(item));
        },

        subtotalUnits() {
            return this.items.reduce((sum, item) => sum + this.lineUnits(item), 0);
        },

        subtotal() {
            return fromUnits(this.subtotalUnits());
        },

        total() {
            return fromUnits(Math.max(0, this.subtotalUnits() - toUnits(this.discount)));
        },
    };
};

// One job at a time on the inquiry page. The address keeps the open tab (#fabric), so links
// to a section, reloads and the back button all land in the right place.
window.mfgInquiryTabs = function mfgInquiryTabs() {
    'use strict';

    return {
        tab: '',

        init() {
            this.tab = this.$el.dataset.tab;
            this.follow();
        },

        follow() {
            const target = document.getElementById(window.location.hash.slice(1));
            const panel = target?.closest('[data-panel]');
            if (!panel) {
                return;
            }
            this.tab = panel.dataset.panel;
            this.$nextTick(() => {
                const active = this.$refs.tabs.querySelector(`[href="#${this.tab}"]`);
                this.$refs.tabs.scrollLeft = active.offsetLeft - (this.$refs.tabs.clientWidth - active.offsetWidth) / 2;
                const top = this.$refs.tabs.getBoundingClientRect().top;
                if (panel.firstElementChild !== target) {
                    target.scrollIntoView();
                } else if (top < 60 || top > window.innerHeight / 2) {
                    this.$refs.tabs.scrollIntoView();
                }
            });
        },
    };
};

// Lists the names of the files picked in a styled file button.
window.mfgFilePicker = function mfgFilePicker() {
    'use strict';

    return {
        names: [],
        internal: false,

        init() {
            this.internal = this.$el.dataset.internal === '1';
        },

        pick(event) {
            this.names = Array.from(event.target.files || [], (file) => file.name);
        },
    };
};

// Payments card: one form open at a time, asking for money or recording money received.
window.mfgPayments = function mfgPayments() {
    'use strict';

    return {
        form: '',

        init() {
            this.form = this.$el.dataset.form || '';
        },

        toggle(name) {
            this.form = this.form === name ? '' : name;
        },
    };
};

// Fills in the amount that belongs to the chosen purpose.
window.mfgPaymentAmount = function mfgPaymentAmount() {
    'use strict';

    return {
        purpose: '',

        init() {
            this.purpose = this.$el.dataset.purpose || '';
        },

        fill(event) {
            this.$refs.amount.value = event.target.selectedOptions[0]?.dataset.amount || '';
        },
    };
};
