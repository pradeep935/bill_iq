import test from 'node:test';
import assert from 'node:assert/strict';
import { BarcodeFormat, BinaryBitmap, DecodeHintType, HybridBinarizer, MultiFormatReader, RGBLuminanceSource } from '@zxing/library';
import { code128SvgMarkup } from '../../resources/js/Pages/Inventory/Shared/barcodeRenderer.js';

// Reads the drawn bars back with the same library the camera scanner uses, two pixels per bar width.
const read = (code) => {
    const svg = code128SvgMarkup(code, { height: 60, moduleWidth: 2 });
    const width = Number(svg.match(/viewBox="0 0 (\d+)/)[1]);
    const pixels = new Uint8ClampedArray(width * 40).fill(255);
    for (const [, x, bar] of svg.matchAll(/<rect x="(\d+)" y="0" width="(\d+)"/g)) {
        for (let row = 0; row < 40; row += 1) pixels.fill(0, row * width + Number(x), row * width + Number(x) + Number(bar));
    }
    const result = new MultiFormatReader().decode(new BinaryBitmap(new HybridBinarizer(new RGBLuminanceSource(pixels, width, 40))), new Map([[DecodeHintType.POSSIBLE_FORMATS, [BarcodeFormat.CODE_128, BarcodeFormat.EAN_13]]]));

    return { text: result.getText(), format: BarcodeFormat[result.getBarcodeFormat()], modules: width / 2 };
};

test('a company packet barcode prints as EAN-13, with wider bars than Code 128', () => {
    const result = read('8901234567890');
    assert.equal(result.text, '8901234567890');
    assert.equal(result.format, 'EAN_13');
    assert.equal(result.modules, 119);
});

test('other codes still read back exactly as typed', () => {
    // wrong EAN check digit, leading zero, other odd length, even length, SKU
    for (const code of ['8901234567894', '0012345678905', '123456789', '890000000071', 'SKU-12']) {
        const result = read(code);
        assert.equal(result.text, code);
        assert.equal(result.format, 'CODE_128');
    }
    // 13 digits stay short: Code C with one last digit in Code B, not 202 bar widths of Code B
    assert.equal(read('8901234567894').modules, 147);
});
