// Live fabric consumption on the inquiry page. FabricConsumptionService.php does the same
// sums when the plan is saved: keep the two in step.
const number = (value) => {
    const parsed = Number(value);
    return Number.isFinite(parsed) && parsed > 0 ? parsed : 0;
};

const roundUp = (value, decimals) => {
    const scale = 10 ** decimals;
    return Math.ceil(Number((value * scale).toFixed(6))) / scale;
};

window.mfgFabricPlan = function mfgFabricPlan() {
    'use strict';

    return {
        garments: {},
        sizes: [],
        rows: [],
        plan: {},
        overrides: {},
        starters: {},
        nextKey: 1,

        init() {
            const config = JSON.parse(this.$el.dataset.config);
            this.garments = config.garments;
            this.sizes = config.sizes;
            this.rows = config.rows;
            this.plan = config.plan;
            this.starters = config.starters;
            this.plan.panels = this.withKeys(this.plan.panels || []);
            this.sizes.forEach((size, index) => {
                this.overrides[index] = config.overrides[index] ?? '';
            });
        },

        shape() {
            return this.garments[this.plan.garment]?.shape || 'top';
        },

        hasSleeve() {
            return ['top', 'set_in'].includes(this.shape());
        },

        needsWidth() {
            return this.plan.unit === 'm' || this.plan.method === 'marker';
        },

        pickGarment() {
            const garment = this.garments[this.plan.garment];
            this.plan.length_cm = garment.length;
            this.plan.width_cm = garment.width;
            this.plan.sleeve_cm = garment.sleeve;
            this.plan.sleeve_width_cm = garment.sleeve_width;
            this.plan.extra_percent = garment.extra;
            this.plan.grade_percent = garment.grade;
            this.plan.panels = this.withKeys(garment.panels);
            if (['measure', 'panels'].includes(this.plan.method)) {
                this.plan.method = garment.method;
            }
        },

        withKeys(panels) {
            return panels.map((panel) => ({ ...panel, key: this.nextKey++ }));
        },

        // Pattern pieces start from the garment's measurements, so there is something to correct.
        pickMethod(method) {
            this.plan.method = method;
            if (method === 'panels' && !this.plan.panels.length) {
                const length = number(this.plan.length_cm);
                const width = number(this.plan.width_cm);
                const names = this.starters;
                const starters = [{ name: names.front, length: length + 8, width: width + 5, count: 1 }, { name: names.back, length: length + 8, width: width + 5, count: 1 }];
                if (this.shape() === 'bottom') {
                    starters.forEach((panel) => Object.assign(panel, { count: 2 }));
                } else if (this.hasSleeve() && number(this.plan.sleeve_cm)) {
                    starters.push({ name: names.sleeve, length: number(this.plan.sleeve_cm) + 6, width: Math.round(width * 0.8), count: 2 });
                }
                this.plan.panels = this.withKeys(starters);
            }
        },

        addPanel() {
            this.plan.panels.push({ key: this.nextKey++, name: '', length: '', width: '', count: 1 });
        },

        removePanel(index) {
            this.plan.panels.splice(index, 1);
        },

        // Grams and centimetres are not interchangeable, so typed figures go when the unit changes.
        pickUnit(unit) {
            if (this.plan.unit !== unit) {
                this.plan.unit = unit;
                this.plan.price = '';
                Object.keys(this.overrides).forEach((index) => {
                    this.overrides[index] = '';
                });
            }
        },

        measuredArea(step) {
            const plan = this.plan;
            const length = number(plan.length_cm) + 2 * step;
            const width = number(plan.width_cm) + 2.5 * step;
            const sleeve = this.hasSleeve() && number(plan.sleeve_cm) > 0 ? number(plan.sleeve_cm) + step : 0;
            const sleeveWidth = number(plan.sleeve_width_cm) + step;
            switch (this.shape()) {
                case 'flat':
                    return number(plan.length_cm) * number(plan.width_cm);
                case 'bottom':
                    return 4 * (length + 10) * (number(plan.width_cm) + 1.5 * step + 4);
                case 'skirt':
                    return 2 * (length + 8) * (width + 4);
                case 'circle':
                    return (2 * (length + 3 + width / Math.PI)) ** 2;
                case 'set_in':
                    return 2 * (length + 8) * (width + 6) + (sleeve > 0 ? 2 * (sleeve + 8) * (2 * sleeveWidth + 4) : 0);
                default:
                    return 2 * (length + sleeve + 10) * (width + 4);
            }
        },

        // Net grams or centimetres for one piece of a size, by any of the methods.
        estimate(size, method = this.plan.method) {
            const plan = this.plan;
            const step = size.step ?? 0;
            const grade = Math.max(0, 1 + (step * number(plan.grade_percent)) / 100);
            const round = (value) => Math.round(Number((value * 10).toFixed(6))) / 10;
            let area = 0;
            if (method === 'sample') {
                const grams = (number(plan.sample_weight_g) / (1 - Math.min(80, number(plan.cut_loss_percent)) / 100)) * grade;
                if (plan.unit === 'kg') {
                    return round(grams);
                }
                area = number(plan.gsm) ? (grams * 10000) / number(plan.gsm) : 0;
            } else if (method === 'panels') {
                area = plan.panels.reduce((sum, panel) => sum + number(panel.length) * number(panel.width) * number(panel.count), 0) * grade;
            } else if (method === 'marker') {
                area = (number(plan.marker_length_cm) * number(plan.fabric_width_cm)) / Math.max(1, number(plan.marker_pieces));
            } else if (number(plan.length_cm) && number(plan.width_cm)) {
                area = this.measuredArea(step) * (1 + number(plan.extra_percent) / 100);
            }
            return round(plan.unit === 'm' ? area / Math.max(1, number(plan.fabric_width_cm)) : (area * number(plan.gsm)) / 10000);
        },

        // What each method says for one size M piece, so they can be compared.
        methodResult(method) {
            const filled = method !== 'marker' || (number(this.plan.marker_length_cm) && number(this.plan.marker_pieces));
            const value = filled ? this.estimate({ step: 0 }, method) : 0;
            return value ? `${value} ${this.plan.unit === 'm' ? 'cm' : 'g'}` : '—';
        },

        perPiece(index) {
            return number(this.overrides[index]) || this.estimate(this.sizes[index]);
        },

        withWastage(net) {
            return (net * (1 + number(this.plan.wastage_percent) / 100)) / (this.plan.unit === 'm' ? 100 : 1000);
        },

        sizeTotal(index) {
            return this.withWastage(this.perPiece(index) * this.sizes[index].qty).toFixed(1);
        },

        // Same order as the server lists them: first seen first.
        colors() {
            return [...new Set(this.rows.map((row) => row.color))];
        },

        colorUnits(color) {
            const net = this.rows.filter((row) => row.color === color).reduce((sum, row) => sum + row.qty * this.perPiece(row.size), 0);
            return roundUp(this.withWastage(net), 1);
        },

        colorTotal(color) {
            return this.colorUnits(color).toFixed(1);
        },

        buyUnits() {
            return Math.round(this.colors().reduce((sum, color) => sum + this.colorUnits(color), 0) * 10) / 10;
        },

        buy() {
            return this.buyUnits().toFixed(1);
        },

        pieces() {
            return this.sizes.reduce((sum, size) => sum + size.qty, 0);
        },

        average() {
            const pieces = this.pieces();
            const perPiece = pieces ? roundUp(this.buyUnits() / pieces, 3) : 0;
            return this.plan.unit === 'm' ? `${perPiece.toFixed(2)} m` : `${Math.round(perPiece * 1000)} g`;
        },

        ready() {
            if (this.plan.method === 'marker' && !(number(this.plan.marker_length_cm) && number(this.plan.marker_pieces))) {
                return false;
            }
            return this.pieces() > 0 && this.sizes.every((size, index) => this.perPiece(index) > 0);
        },

        cost() {
            return ((Math.round(this.buyUnits() * 10) * Math.round(number(this.plan.price) * 10000)) / 100000).toFixed(2);
        },

        hasPrice() {
            return number(this.plan.price) > 0;
        },

        guessedSizes() {
            const method = this.plan.method;
            const sameForAll = method === 'marker' || (method === 'measure' ? this.shape() === 'flat' : !number(this.plan.grade_percent));
            if (sameForAll) {
                return '';
            }
            return this.sizes.filter((size, index) => size.step === null && !number(this.overrides[index])).map((size) => size.size).join(', ');
        },
    };
};
