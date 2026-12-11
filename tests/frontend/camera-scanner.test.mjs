import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { ref } from 'vue';

const component = readFileSync(new URL('../../resources/js/Components/Common/CameraScanner.vue', import.meta.url), 'utf8');
const script = component.split('<script setup>')[1].split('</script>')[0]
    .replace(/^import .*;$/gm, '').replaceAll('await import(', 'await load(');
const formats = ['code_128', 'ean_13', 'ean_8', 'upc_a', 'upc_e', 'qr_code'];

test('camera switches to ZXing after native decoding fails and looks up the label once', async () => {
    const codes = [];
    const timers = [];
    let decode;
    let stopped = 0;
    const window = {
        BarcodeDetector: class {
            static async getSupportedFormats() { return formats; }
            async detect() { throw new Error('Native barcode service unavailable'); }
        },
    };
    const load = async (module) => module === '@zxing/browser'
        ? { BrowserMultiFormatReader: class {
            constructor(hints) { assert.equal(hints.get('TRY_HARDER'), true); }
            async decodeFromVideoElement(video, callback) {
                decode = callback;
                return { stop: () => stopped++ };
            }
        } }
        : { BarcodeFormat: {}, DecodeHintType: { POSSIBLE_FORMATS: 'FORMATS', TRY_HARDER: 'TRY_HARDER' } };
    const setup = new Function('ref', 'nextTick', 'onMounted', 'onUnmounted', 'defineProps', 'defineEmits',
        'window', 'navigator', 'load', 'setTimeout', 'clearTimeout', script + `
        return { result, read, stop, video, attach(value) { stream = value; } };
    `);
    const scanner = setup(ref, async () => {}, () => {}, () => {}, () => ({
        onCode: async (code) => { codes.push(code); return { ok: true, text: 'Added' }; },
    }), () => {}, window, {}, load, (callback) => timers.push(callback), () => {});
    const stream = { getTracks: () => [] };
    scanner.attach(stream);
    scanner.video.value = {};
    await scanner.read(stream);
    await timers.shift()();
    await timers.shift()();

    const reading = { getText: () => '890064031102' };
    decode(reading);
    decode(reading);
    await Promise.resolve();
    decode(reading);
    assert.deepEqual(codes, ['890064031102']);
    assert.deepEqual(scanner.result.value, { code: '890064031102', ok: true, text: 'Added' });
    scanner.stop();
    assert.equal(stopped, 1);
});

test('a second reader joins when the phone reader finds nothing and reports no error', async () => {
    const timers = [];
    let backups = 0;
    let now = 1000;
    const window = {
        BarcodeDetector: class {
            static async getSupportedFormats() { return formats; }
            async detect() { return []; }
        },
    };
    const load = async (module) => module === '@zxing/browser'
        ? { BrowserMultiFormatReader: class {
            async decodeFromVideoElement() { backups++; return { stop: () => {} }; }
        } }
        : { BarcodeFormat: {}, DecodeHintType: {} };
    const setup = new Function('ref', 'nextTick', 'onMounted', 'onUnmounted', 'defineProps', 'defineEmits',
        'window', 'navigator', 'load', 'setTimeout', 'clearTimeout', 'Date', script + `
        return { engine, read, stop, video, attach(value) { stream = value; } };
    `);
    const scanner = setup(ref, async () => {}, () => {}, () => {}, () => ({ onCode: async () => ({ ok: true }) }), () => {},
        window, {}, load, (callback) => timers.push(callback), () => {}, { now: () => now });
    const stream = { getTracks: () => [] };
    scanner.attach(stream);
    scanner.video.value = {};
    const tick = async () => { await timers.shift()(); await new Promise((resolve) => setImmediate(resolve)); };

    await scanner.read(stream);
    await new Promise((resolve) => setImmediate(resolve));
    await tick();
    assert.equal(backups, 0);
    assert.equal(scanner.engine.value, 'phone');

    now += 4000;
    await tick();
    await tick();
    assert.equal(backups, 1);
    assert.equal(scanner.engine.value, 'phone + backup');
    // The phone reader keeps looking.
    assert.equal(timers.length, 1);
    scanner.stop();
});
