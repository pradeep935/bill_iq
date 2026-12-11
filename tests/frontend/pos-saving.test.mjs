import test from 'node:test';
import assert from 'node:assert/strict';
import { saleSaving } from '../../resources/js/Support/saleTotals.js';

const sale = (item, extra = {}) => ({ tax_type: 'intrastate', invoice_type: 'tax_invoice', items: [item], ...extra });

test('saving on MRP counts the GST the customer pays', () => {
    const pack = { quantity: 0.25, selling_rate: 600, mrp: 180, gst_rate: 5, pack_snapshot: { factor: 0.25, count: 1, price: 150 } };

    assert.equal(saleSaving(sale(pack)).saved, 22.5);
    assert.equal(saleSaving(sale({ ...pack, tax_inclusive: true })).saved, 30);
});

test('a line without MRP saves nothing, and a bill discount is a saving', () => {
    const item = { quantity: 2, selling_rate: 100, gst_rate: 5 };

    assert.equal(saleSaving(sale(item)).saved, 0);
    assert.equal(saleSaving(sale(item, { voucher_discount_type: 'amount', voucher_discount_value: 10 })).saved, 10.5);
});
