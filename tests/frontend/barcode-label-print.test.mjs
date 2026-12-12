import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { chromium } from '@playwright/test';
import { computed, ref, watch } from 'vue';
import { code128DataUri } from '../../resources/js/Pages/Inventory/Shared/barcodeRenderer.js';
import { labelEntries, packSize, priceWithTax, rupees } from '../../resources/js/Support/labelInfo.js';

const modal = readFileSync(new URL('../../resources/js/Pages/Product/LabelModal.vue', import.meta.url), 'utf8');
const script = modal.split('<script setup>')[1].split('</script>')[0].replace(/^import .*;\r?\n/gm, '');
const product = { name: 'Forest Honey 250gm', mrp: 280, selling_price: 185, barcode: '890064031102' };

function render(paperSize, labelSize = 'custom', products = [product]) {
    const setup = new Function('computed', 'ref', 'watch', 'onMounted', 'onUnmounted', 'defineProps', 'defineEmits', 'defineExpose',
        'localStorage', 'code128DataUri', 'packSize', 'priceWithTax', 'rupees', 'labelEntries', 'paperSize', 'labelSize', `
        ${script}
        size.value = labelSize;
        width.value = 104.1;
        height.value = 25;
        paper.value = paperSize;
        batchNumber.value = 'B-123';
        madeDate.value = '2026-11-12';
        expiryDate.value = '2028-11-12';
        return printHtml();
    `);
    return setup(computed, ref, watch, () => {}, () => {}, () => ({ modelValue: true, products }), () => {}, () => {},
        { getItem: () => null, setItem: () => {} }, code128DataUri, packSize, priceWithTax, rupees, labelEntries, paperSize, labelSize);
}

test('barcode preview and PDF share layout, with dates clear of barcode on label and 5 × 8 sheet', async () => {
    assert.ok(modal.includes(':srcdoc="printHtml()"'));
    assert.ok(modal.includes('win.document.write(printHtml())'));
    const browser = await chromium.launch().catch(() => chromium.launch({ channel: 'chrome' }));
    try {
        const screen = await browser.newPage();
        const printed = await browser.newPage();
        for (const [paperSize, labelSize, width, height] of [
            ['label', 'custom', 104.1, 25],
            ['5x8', 'custom', 127, 203.2],
            ['label', '38x25', 38, 25],
        ]) {
            const html = render(paperSize, labelSize);
            await screen.setContent('<iframe width="800" height="900"></iframe>');
            await screen.locator('iframe').evaluate((frame, source) => { frame.srcdoc = source; }, html);
            const source = screen.frameLocator('iframe').locator('article');
            await source.waitFor();
            await printed.setContent(html);
            await printed.emulateMedia({ media: 'print' });
            const paperLabel = printed.locator('article');
            const measure = (article) => {
                const barcode = article.querySelector('.barcode');
                const dates = [...article.querySelectorAll('.dates span')].map((element) => {
                    const range = document.createRange();
                    range.selectNodeContents(element);
                    return range.getBoundingClientRect();
                });
                const bar = barcode.getBoundingClientRect();
                const details = article.querySelector('.details').getBoundingClientRect();
                return {
                    labelWidth: article.offsetWidth,
                    labelHeight: article.offsetHeight,
                    clipped: dates.some((date) => date.right > details.right + 1 || date.bottom > details.bottom + 1),
                    overlap: dates.some((date) => date.right > bar.left && date.left < bar.right && date.bottom > bar.top && date.top < bar.bottom),
                    batch: article.querySelector('.batch').textContent,
                    barcode: barcode.querySelector('img').getAttribute('src'),
                };
            };
            const previewLayout = await source.evaluate(measure);
            assert.deepEqual(await paperLabel.evaluate(measure), previewLayout);
            assert.equal(previewLayout.overlap, false);
            assert.equal(previewLayout.clipped, false);
            assert.equal(previewLayout.batch, 'Batch: B-123');
            assert.equal(previewLayout.barcode, code128DataUri(product.barcode, { height: 60, moduleWidth: 2 }));
            const pdf = (await printed.pdf({ preferCSSPageSize: true })).toString('latin1');
            const dimensions = [...pdf.matchAll(/\/MediaBox\s*\[0 0 ([\d.]+) ([\d.]+)\]/g)];
            assert.equal(dimensions.length, 1);
            const [, pointsW, pointsH] = dimensions[0];
            assert.ok(Math.abs(Number(pointsW) * 25.4 / 72 - width) < 0.4, pointsW);
            assert.ok(Math.abs(Number(pointsH) * 25.4 / 72 - height) < 0.4, pointsH);
        }
    } finally {
        await browser.close();
    }
});

test('mixed products keep a printable page and use an available scannable code', async () => {
    const products = [
        { name: 'Stock row with placeholder barcode', barcode: '-', barcode_fallback: '12345678' },
        { name: 'SKU fallback', primary_barcode: '\u2013', sku: 'ITEM-002', selling_price: 0 },
        { name: 'No code product' },
    ];
    const browser = await chromium.launch().catch(() => chromium.launch({ channel: 'chrome' }));
    try {
        const page = await browser.newPage();
        await page.setContent(render('label', 'custom', products));
        assert.deepEqual(await page.locator('.barcode b').allTextContents(), ['12345678', 'ITEM-002', 'No scannable code']);
        assert.equal(await page.locator('.barcode img').count(), 2);
        // A zero or missing price is left off the label.
        assert.equal(await page.getByText('Price', { exact: false }).count(), 0);
        const pdf = (await page.pdf({ preferCSSPageSize: true })).toString('latin1');
        assert.equal([...pdf.matchAll(/\/MediaBox\s*\[/g)].length, 3);
    } finally {
        await browser.close();
    }
});

test('a roll prints 2, 3 or 4 stickers in one row', async () => {
    const browser = await chromium.launch().catch(() => chromium.launch({ channel: 'chrome' }));
    try {
        const page = await browser.newPage();
        for (const count of [2, 3, 4]) {
            const setup = new Function('computed', 'ref', 'watch', 'onMounted', 'onUnmounted', 'defineProps', 'defineEmits', 'defineExpose',
                'code128DataUri', 'packSize', 'priceWithTax', 'rupees', 'labelEntries', 'count', `
                ${script}
                size.value = 'custom'; width.value = 32; height.value = 25; paper.value = 'roll3';
                across.value = count; columnGap.value = 2; leftOffset.value = 0; rollWidth.value = count * 34;
                copies.value = count + 1;
                return [printHtml(), fitsPaper.value, (rollWidth.value = count * 34 - 3, fitsPaper.value)];
            `);
            const [html, fits, tooNarrow] = setup(computed, ref, watch, () => {}, () => {}, () => ({ modelValue: true, products: [product] }), () => {}, () => {},
                code128DataUri, packSize, priceWithTax, rupees, labelEntries, count);
            assert.equal(fits, true);
            assert.equal(tooNarrow, false);
            await page.setContent(html);
            assert.deepEqual(await page.locator('section').evaluateAll((rows) => rows.map((row) => row.children.length)), [count, 1]);
        }
    } finally {
        await browser.close();
    }
});
