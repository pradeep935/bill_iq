import assert from 'node:assert/strict';
import { test } from 'node:test';
import { openBlockers, paymentOn, validateStore } from '../../resources/js/Pages/OnlineStore/storeRules.js';

const ctx = { branches: [{ id: 1, name: 'Main' }], warehouses: [{ id: 5, branch_id: 1, name: 'Store' }, { id: 6, branch_id: 2, name: 'Other' }] };
const good = () => ({ name: 'Spice Shop', slug: 'spice-shop', branch_id: 1, warehouse_id: 5, whatsapp: '9876543210', email: 'a@b.in', fssai: '', primary_color: '#2e7d32', delivery_charge: 0, minimum_order: 0, free_delivery_above: '', analytics_id: '', cod_enabled: true, upi_enabled: false, is_published: false });

test('a complete store has nothing to fix', () => {
    assert.deepEqual(validateStore(good(), ctx), {});
});

test('each mistake gets its own plain message', () => {
    const f = { ...good(), name: ' ', slug: 'My Shop', whatsapp: '12345', email: 'nope', fssai: '123', primary_color: 'green', delivery_charge: '', minimum_order: -5, analytics_id: 'abc' };
    const bad = validateStore(f, ctx);
    for (const key of ['name', 'slug', 'whatsapp', 'email', 'fssai', 'primary_color', 'delivery_charge', 'minimum_order', 'analytics_id']) assert.ok(bad[key], key);
});

test('the warehouse must belong to the chosen branch', () => {
    assert.ok(validateStore({ ...good(), warehouse_id: 6 }, ctx).warehouse_id);
    assert.ok(validateStore({ ...good(), warehouse_id: '' }, ctx).warehouse_id);
    assert.ok(validateStore(good(), { branches: [], warehouses: [] }).branch_id);
});

test('opening needs a way to pay; a closed store does not', () => {
    const none = { ...good(), cod_enabled: false, upi_enabled: false };
    assert.equal(paymentOn(none), false);
    assert.deepEqual(validateStore(none, ctx), {});
    assert.ok(validateStore({ ...none, is_published: true }, ctx).cod_enabled);
    assert.deepEqual(openBlockers(none, ctx).map((b) => b.key), ['cod_enabled']);
    assert.deepEqual(openBlockers(good(), ctx), []);
});

test('promises: a heading each, at most four, kept short', () => {
    assert.deepEqual(validateStore({ ...good(), highlights: 'Easy returns | Within 7 days\nHome delivery' }, ctx), {});
    assert.ok(validateStore({ ...good(), highlights: '| only a detail' }, ctx).highlights);
    assert.ok(validateStore({ ...good(), highlights: 'a\nb\nc\nd\ne' }, ctx).highlights);
    assert.ok(validateStore({ ...good(), highlights: 'x'.repeat(31) }, ctx).highlights);
    assert.ok(validateStore({ ...good(), highlights: 'Fine | ' + 'y'.repeat(61) }, ctx).highlights);
});
