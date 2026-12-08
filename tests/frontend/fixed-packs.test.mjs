import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { allowsFraction, applyPackRate, isFixedPack, packProfit, selectFixedPack, syncFixedPack } from '../../resources/js/Support/packRates.js';
import { saleLine, saleSums } from '../../resources/js/Support/saleTotals.js';

const halfLitre = { quantity: 0.5, label: '500 ml', pack_price: 215, pack_cost: 160 };
const litre = { quantity: 1, label: '1 L', pack_price: 400 };

const fixedLine = (pack, count = 1) => {
    const item = { pack_snapshot: { ...selectFixedPack(pack, 'LTR'), count }, gst_rate: 5, tax_inclusive: true };
    syncFixedPack(item);
    return item;
};

test('fixed packs price by count and consume litres independently', () => {
    const half = fixedLine(halfLitre);
    const whole = fixedLine(litre);
    assert.equal(half.quantity, 0.5);
    assert.equal(whole.quantity, 1);
    assert.equal(saleLine(half, 'intrastate').total, 215);
    assert.equal(saleLine(whole, 'intrastate').total, 400);
    const two = fixedLine(halfLitre, 2);
    assert.equal(two.quantity, 1);
    assert.equal(saleLine(two, 'intrastate').total, 430);
    const totals = saleSums({ items: [half, whole], tax_type: 'intrastate' });
    assert.equal(half.quantity + whole.quantity, 1.5);
    assert.equal(totals.subtotal, 615);
    assert.equal(totals.taxable, 585.71);
    assert.equal(totals.tax, 29.29);
    assert.equal(totals.grand, 615);

    halfLitre.quantity = 0.7;
    try {
        syncFixedPack(half);
        assert.equal(half.quantity, 0.5);
        assert.equal(saleLine(half, 'intrastate').total, 215);
    } finally {
        halfLitre.quantity = 0.5;
    }
});

test('exclusive GST and discounts apply to the exact pack amount', () => {
    const item = fixedLine({ ...litre, quantity: 10, pack_price: 10.07 });
    Object.assign(item, { tax_inclusive: false, discount_type: 'percentage', discount_value: 10 });
    assert.deepEqual(saleLine(item, 'interstate'), {
        gross: 10.07, discount: 1.01, taxable: 9.06, tax: 0.45,
        cgst: 0, sgst: 0, igst: 0.45, cess: 0, total: 9.51,
    });
});

test('legacy rates keep per-unit meaning and estimated cost stays off sale lines', () => {
    const item = { quantity: 0.5, rate_auto: true, usual_rate: 400, sale_packs: [halfLitre, { quantity: 0.5, rate: 215 }] };
    applyPackRate(item);
    assert.equal(saleLine(item, 'intrastate').gross, 107.5);
    assert.deepEqual(packProfit(215, 160), { profit: 55, margin: 55 / 215 * 100 });
    assert.deepEqual(packProfit(0, 10), { profit: -10, margin: null });
    assert.equal('pack_cost' in fixedLine(halfLitre).pack_snapshot, false);
});

test('POS keeps pack sizes on separate lines and checks their combined stock', () => {
    const pos = readFileSync(new URL('../../resources/js/Pages/Pos.vue', import.meta.url), 'utf8');
    const stock = pos.slice(pos.indexOf('const stockKey ='), pos.indexOf('const validatePaymentBeforeSave ='));
    const quantity = pos.slice(pos.indexOf('const roundQty ='), pos.indexOf('const updateBatchStock ='));
    const first = { product_id: 11, product: 'Groundnut Oil', unit: 'LTR', quantity: 1, available_stock: 1.5 };
    const form = { items: [first] };
    const messages = [];
    const setup = new Function('form', 'allowsFraction', 'applyPackRate', 'isFixedPack', 'selectFixedPack',
        'syncFixedPack', 'showStockHelp', 'showToast', 'syncPaymentAmount', 'highlightedRowKey', 'window', `
        ${stock}
        ${quantity}
        return { setPackQty, validateCartStock };
    `);
    const { setPackQty, validateCartStock } = setup(form, allowsFraction, applyPackRate, isFixedPack, selectFixedPack,
        syncFixedPack, (message) => messages.push(message), (message) => messages.push(message), () => {},
        { value: '' }, { setTimeout() {} });

    setPackQty({ item: first, pack: halfLitre });
    setPackQty({ item: first, pack: litre });
    assert.deepEqual(form.items.map((item) => [item.pack_snapshot.price, item.quantity]), [[215, 0.5], [400, 1]]);
    assert.equal(validateCartStock(), true);
    const scanned = { product_id: 11, product: 'Groundnut Oil', unit: 'LTR', quantity: 1, available_stock: 1.5 };
    form.items.push(scanned);
    setPackQty({ item: scanned, pack: halfLitre });
    assert.equal(form.items.length, 2);
    assert.equal(first.pack_snapshot.count, 2);
    assert.equal(validateCartStock(), false);
    assert.match(messages[0], /1.5 available, 2 needed/);
});
