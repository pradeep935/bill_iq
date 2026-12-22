import { hasAmbiguousPackSize, hasFixedPackPricing, stockPackOptions } from '../../resources/js/Support/packRates.js';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { allowsFraction, applyPackRate, isFixedPack, packProfit, selectFixedPack, syncFixedPack } from '../../resources/js/Support/packRates.js';
import { saleLine, saleSums } from '../../resources/js/Support/saleTotals.js';

test('fixed packs and quantity rates all draw from one bulk balance', () => {
    const packs = [0.25, 0.5, 1].map(quantity => ({ fixed: true, quantity }));
    packs.push({ quantity: 2 }, { quantity: 0 });
    const counts = stock => stockPackOptions(packs, stock, 'KG').map(row => row.count);
    assert.deepEqual(counts(30), [120, 60, 30, 15]);
    assert.deepEqual(counts(29.5), [118, 59, 29, 14]);
    assert.deepEqual(counts(0), [0, 0, 0, 0]);
});

test('a new product can omit its base price when all fixed packs have prices', () => {
    const packs = [
        { fixed: true, quantity: '0.5', label: '500GM', pack_price: '85', mrp: 110, pack_cost: 71.5 },
        { fixed: true, quantity: 1, label: '1KG', pack_price: 160, mrp: 210, pack_cost: 141 },
    ];
    assert.equal(hasFixedPackPricing(packs), true);
    assert.equal(hasFixedPackPricing([]), false);
    assert.equal(hasFixedPackPricing([...packs, { quantity: 2 }]), false);
    assert.equal(hasFixedPackPricing([packs[0], { ...packs[1], pack_price: '' }]), false);
    assert.equal(hasFixedPackPricing([{ ...packs[0], quantity: 0 }]), false);
});

const halfLitre = { quantity: 0.5, label: '500 ml', pack_price: 215, pack_cost: 160 };
const litre = { quantity: 1, label: '1 L', pack_price: 400 };

test('a size-only barcode cannot distinguish a bottle from its refill', () => {
    const packs = [halfLitre, litre, { ...halfLitre, label: 'Refill', pack_price: 195 }];
    assert.equal(hasAmbiguousPackSize(packs, '0.5'), true);
    assert.equal(hasAmbiguousPackSize(packs, 1), false);
});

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

    first.sale_packs = [halfLitre, litre];
    assert.equal(validateCartStock(), false);
    assert.match(messages.shift(), /Select a pack/);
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
    setPackQty({ item: first, pack: { ...halfLitre, label: '500ML Refill', pack_price: 200 } });
    assert.deepEqual(form.items.map(item => item.pack_snapshot.price), [215, 400, 200]);
});

test('a bottle and its refill of one size are told apart by name', async () => {
    const { fixedPackOf, fixedPacksOfSize } = await import('../../resources/js/Support/packRates.js');
    const packs = [{ ...halfLitre, quantity: 0.25, label: '250ML', pack_price: 125 }, { ...halfLitre, quantity: 0.25, label: '250ML(REFILL)', pack_price: 110 }, litre];
    assert.equal(fixedPacksOfSize(packs, 0.25).length, 2);
    assert.equal(fixedPackOf(packs, 0.25, '250ML(REFILL)', 'LTR').pack_price, 110);
    assert.equal(fixedPackOf(packs, 0.25, '250ML', 'LTR').pack_price, 125);
    assert.equal(fixedPackOf(packs, 0.25).pack_price, 125);
    assert.equal(fixedPackOf(packs, 0.25, 'Nope', 'LTR'), null);
    assert.equal(fixedPackOf(packs, 1).label, '1 L');
});
