import assert from 'node:assert/strict';
import { test } from 'node:test';
import { challanPackPayload, fixedPacksOf, packKey } from '../../resources/js/Support/challanPacks.js';
import { documentHtml } from '../../resources/js/Support/printDocument.js';

const honey = { name: 'Honey', sale_packs: [{ quantity: 0.5, label: '500GM', pack_price: 360 }, { quantity: 0.5, label: '500GM(REFILL)', pack_price: 345 }, { quantity: 1, rate: 600 }] };

test('a challan line sends the chosen pack, also when two packs share a size', () => {
    assert.equal(fixedPacksOf(honey).length, 2);
    const line = { product_id: 1, dispatch_quantity: 3, pack: packKey(honey.sale_packs[1]) };
    assert.deepEqual(challanPackPayload(line, honey), { product_id: 1, dispatch_quantity: 3, pack: { quantity: 0.5, label: '500GM(REFILL)', count: 3 } });
    assert.deepEqual(challanPackPayload({ dispatch_quantity: 1.25, pack: 'loose' }, honey), { dispatch_quantity: 1.25 });
    assert.deepEqual(challanPackPayload({ dispatch_quantity: 2, pack: '' }, { name: 'Pen' }), { dispatch_quantity: 2 });
});

test('the size must be chosen and packs are whole', () => {
    assert.throws(() => challanPackPayload({ dispatch_quantity: 1, pack: '' }, honey), /Choose the pack size of Honey/);
    assert.throws(() => challanPackPayload({ dispatch_quantity: 1.5, pack: '0.5|500GM' }, honey), /how many packs/);
});

test('the printed challan names the pack', () => {
    const html = documentHtml('Delivery Challan', 'DC-1', { items: [{ product: { name: 'Honey' }, dispatch_quantity: 1.5, package_snapshot: { label: '500GM', count: 3 } }] });
    assert.match(html, /Honey \(500GM × 3\)/);
});
