import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/components/manufacturing-fabric.js', import.meta.url), 'utf8');

function createPlan(config) {
    const window = {};
    vm.runInNewContext(source, { window });
    const plan = window.mfgFabricPlan();
    plan.$el = { dataset: { config: JSON.stringify(config) } };
    plan.init();
    return plan;
}

// Same figures as ManufacturingBackOfficeTest, so the page and the server cannot drift apart.
test('matches the server estimate for a hoodie bought by weight', () => {
    const plan = createPlan({
        garments: { hoodie: { shape: 'top' } },
        sizes: [{ size: 'M', qty: 120, step: 0 }, { size: 'L', qty: 80, step: 1 }],
        rows: [{ color: 'Navy', size: 0, qty: 120 }, { color: 'Navy', size: 1, qty: 80 }],
        overrides: ['', ''],
        plan: { method: 'measure', garment: 'hoodie', gsm: 320, unit: 'kg', length_cm: 70, width_cm: 58, sleeve_cm: 62, extra_percent: 25, wastage_percent: 10, fabric_width_cm: 150, price: '6.50' },
    });
    assert.equal(plan.perPiece(0), 704.3);
    assert.equal(plan.perPiece(1), 748.2);
    assert.equal(plan.buy(), '158.9');
    assert.equal(plan.average(), '795 g');
    plan.overrides[0] = '700';
    assert.equal(plan.buy(), '158.3');
    assert.equal(plan.cost(), '1028.95');
});

test('matches the server estimate for jeans bought by length', () => {
    const plan = createPlan({
        garments: { pants: { shape: 'bottom' } },
        sizes: [{ size: '32', qty: 100, step: null }],
        rows: [{ color: 'Blue', size: 0, qty: 100 }],
        overrides: [''],
        plan: { method: 'measure', garment: 'pants', gsm: '', unit: 'm', length_cm: 102, width_cm: 32, sleeve_cm: 0, extra_percent: 10, wastage_percent: 15, fabric_width_cm: 150, price: '' },
    });
    assert.equal(plan.perPiece(0), 118.3);
    assert.equal(plan.buy(), '136.1');
    assert.equal(plan.guessedSizes(), '32');
});

test('matches the server for every other formula', () => {
    const create = (shape, plan) => createPlan({
        garments: { g: { shape } }, sizes: [{ size: 'M', qty: 120, step: 0 }, { size: 'L', qty: 80, step: 1 }], rows: [], overrides: ['', ''],
        plan: { garment: 'g', method: 'measure', gsm: 200, unit: 'kg', fabric_width_cm: 180, wastage_percent: 5, ...plan },
    });
    const m = (plan) => plan.perPiece(0);
    assert.equal(m(create('set_in', { length_cm: 76, width_cm: 56, sleeve_cm: 64, sleeve_width_cm: 22, extra_percent: 12 })), 388.1);
    assert.equal(m(create('skirt', { length_cm: 60, width_cm: 50, extra_percent: 8 })), 158.6);
    assert.equal(m(create('circle', { length_cm: 55, width_cm: 36, extra_percent: 5 })), 405.3);
    assert.equal(m(create('flat', { length_cm: 140, width_cm: 70, extra_percent: 3 })), 201.9);
    const panels = create('top', { method: 'panels', gsm: 320, grade_percent: 5, panels: [{ length: 80, width: 60, count: 2 }, { length: 65, width: 45, count: 2 }] });
    assert.deepEqual([panels.perPiece(0), panels.perPiece(1)], [494.4, 519.1]);
    const marker = create('top', { method: 'marker', gsm: 320, marker_length_cm: 600, marker_pieces: 8 });
    assert.deepEqual([marker.perPiece(0), marker.perPiece(1)], [432, 432]);
    const sample = create('top', { method: 'sample', gsm: '', sample_weight_g: 440, cut_loss_percent: 12, grade_percent: 4 });
    assert.deepEqual([sample.perPiece(0), sample.perPiece(1)], [500, 520]);
    assert.equal(sample.methodResult('marker'), '—');
});
