import test from 'node:test';
import assert from 'node:assert/strict';
import { labelEntries, priceWithTax } from '../../resources/js/Support/labelInfo.js';
import { readPackBarcode } from '../../resources/js/Support/packRates.js';

const packs = [
    { quantity: 0.5, label: '500GM', pack_price: 85, mrp: 110 },
    { quantity: 1, label: '1KG', pack_price: 160, mrp: 210 },
];

test('a product priced only by its packets gets one label per packet', () => {
    const entries = labelEntries({ name: 'MOTH', selling_price: 0, mrp: null, tax_inclusive: true, sale_packs: packs });

    assert.deepEqual(entries.map((e) => [e.net_qty, priceWithTax(e), e.mrp]), [['500GM', 85, 110], ['1KG', 160, 210]]);
});

test('a product with its own price keeps its own label too', () => {
    assert.equal(labelEntries({ name: 'MOTH', selling_price: 20, sale_packs: packs }).length, 3);
});

test('quantity rates and products without packets stay as they were', () => {
    const product = { name: 'Rice', selling_price: 90, sale_packs: [{ quantity: 0.5, rate: 100 }] };

    assert.deepEqual(labelEntries(product), [product]);
    assert.deepEqual(labelEntries({ name: 'Soap' }), [{ name: 'Soap' }]);
});

test('each packet gets its own barcode, which leads back to the product and the packet', () => {
    const entries = labelEntries({ id: 856, name: 'MOTH', selling_price: 0, primary_barcode: '890005681398', sale_packs: packs });

    assert.deepEqual(entries.map((e) => e.primary_barcode), ['21000856000500', '21000856001000']);
    assert.deepEqual(readPackBarcode('21000856000500'), { productId: 856, quantity: 0.5 });
    assert.equal(readPackBarcode('890005681398'), null);
});
