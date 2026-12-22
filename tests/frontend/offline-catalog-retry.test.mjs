import assert from 'node:assert/strict';
import { test } from 'node:test';

globalThis.window = { location: { origin: 'https://app.example.test' } };
const { catalogRequest } = await import('../../resources/js/Support/offlineStorage.js');
const answer = (status, body = {}) => ({ ok: status < 400, status, json: async () => body });
const fakeFetch = (...results) => {
    let calls = 0;
    globalThis.fetch = async () => {
        const result = results[Math.min(calls++, results.length - 1)];
        if (result instanceof Error) throw result;
        return result;
    };
    return () => calls;
};
const quick = { retries: 3, delay: 1 };

test('a page that times out or hits a server error is asked for again', async () => {
    const calls = fakeFetch(new DOMException('timed out', 'TimeoutError'), answer(503), answer(200, { items: [1] }));
    assert.deepEqual(await catalogRequest('/pos/offline-catalog', { section: 'products' }, undefined, quick), { items: [1] });
    assert.equal(calls(), 3);
});

test('a busy server (429) is retried, then the error is reported', async () => {
    const calls = fakeFetch(answer(429));
    await assert.rejects(catalogRequest('/x', {}, undefined, quick), (error) => error.status === 429);
    assert.equal(calls(), 4);
});

test('a refusal is not retried, and neither is a cancelled download', async () => {
    let calls = fakeFetch(answer(409, { reason: 'session' }));
    await assert.rejects(catalogRequest('/x', {}, undefined, quick), (error) => error.status === 409 && error.reason === 'session');
    assert.equal(calls(), 1);

    const stop = new AbortController();
    stop.abort();
    calls = fakeFetch(new DOMException('aborted', 'AbortError'));
    await assert.rejects(catalogRequest('/x', {}, stop.signal, quick));
    assert.equal(calls(), 1);
});

test('the status check still gives up after one try', async () => {
    const calls = fakeFetch(answer(503));
    await assert.rejects(catalogRequest('/x', { section: 'status' }, undefined));
    assert.equal(calls(), 1);
});
