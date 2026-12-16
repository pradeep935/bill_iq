import test from 'node:test';
import assert from 'node:assert/strict';
import { applyBillRate, packFields } from '../../resources/js/Support/packRates.js';

const product = { selling_rate: 100, wholesale_rate: 80, mrp: 120 };
const line = (extra = {}) => ({ quantity: 1, selling_rate: 100, ...packFields(product), ...extra });

test('a B2B bill takes the wholesale rate and a retail bill the normal one again', () => {
    const item = line();
    applyBillRate(item, 'tax_invoice');
    assert.equal(item.selling_rate, 80);
    applyBillRate(item, 'retail_invoice');
    assert.equal(item.selling_rate, 100);
});

test('a typed rate, a fixed packet and other price lists are left alone', () => {
    const typed = line({ selling_rate: 95 });
    applyBillRate(typed, 'tax_invoice');
    assert.equal(typed.selling_rate, 95);
    const packet = line({ pack_snapshot: { count: 1 } });
    applyBillRate(packet, 'tax_invoice');
    assert.equal(packet.selling_rate, 100);
    assert.equal(packFields(product, 'dealer').wholesale_rate, undefined);
});
