import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createScanReader } from '../../resources/js/Support/scanAnywhere.js';

const type = (reader, text, gap, from = 1000, loose = false) => { let at = from; for (const key of text) { reader.key(key, at, loose); at += gap; } return reader.key('Enter', at, loose); };

test('fast keys ending in Enter are a scan; a person typing is not', () => {
    assert.equal(type(createScanReader(), '8901234567890', 8), '8901234567890');
    assert.equal(type(createScanReader(), 'ITM-0071', 35), 'ITM-0071');
    assert.equal(type(createScanReader(), 'honey', 120), '');
    assert.equal(type(createScanReader(), 'honey', 70), '');
    assert.equal(type(createScanReader(), '12', 5), '');
    assert.equal(createScanReader().key('Enter', 5), '');
});

test('what was typed before the scan is not part of the code, and two scans stay apart', () => {
    const reader = createScanReader();
    reader.key('5', 100);
    assert.equal(type(reader, '89012345', 5, 1000), '89012345');
    assert.equal(type(reader, '11112222', 5, 1060), '11112222');
});

test('a slower scanner is taken when no field is being typed in', () => {
    assert.equal(type(createScanReader(), '8901234567890', 100, 1000, true), '8901234567890');
    assert.equal(type(createScanReader(), '8901234567890', 100), '');
    assert.equal(type(createScanReader(), 'honey', 400, 1000, true), '');
});
