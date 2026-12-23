// Run with node tests/frontend/purchase-import.browser.mjs [Vite build directory].
import { chromium } from 'playwright'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import { resolve } from 'node:path'
const dir = resolve(process.argv[2] || 'public/build')
const manifest = JSON.parse(fs.readFileSync(resolve(dir, 'manifest.json')))
const entry = manifest['resources/js/app.js'].file
const browser = await chromium.launch()
const url = '/app/purchase/bills'
const props = {
    auth: { user: { id: 1, role_id: 1, name: 'Test' } },
    role_id: 1,
    app: { base_url: '' },
    context: { business: { id: 1, name: 'Test' }, branch: { id: 1 } },
    csrf_token: 'test',
    errors: {},
    flash: {},
    importsEnabled: true,
}
const data = JSON.stringify({ component: 'Purchase/Purchases', props, url, version: '1' })
const amount = {
    taxable_amount: 250,
    cgst_amount: 6.25,
    sgst_amount: 6.25,
    igst_amount: 0,
    round_off: 0.5,
    grand_total: 263,
}
const fields = {
    ...amount,
    tax_type: 'intrastate',
    purchase_type: 'credit',
    supplier_name: 'Demo',
    invoice_number: 'X1',
    invoice_date: '2026-12-10',
    items: [
        { name: 'Oil', quantity: 5, rate: 50, unit: 'PACK', packing: '500ml', gst_rate: 5, discount_value: 0 },
    ],
}
const bill = {
    id: 1,
    filename: 'oil.csv',
    pages: 1,
    created_at: '2026-12-10',
    status: 'ready',
    progress: 100,
    credits: 0,
    ocr_type: 'local',
    attempt: 1,
    extraction: { fields, pages: [{ raw: 'Oil,5,50' }] },
}
try {
    for (const width of [1440, 390]) {
        const page = await browser.newPage({ viewport: { width, height: 840 } })
        const errors = []
        page.on('pageerror', (e) => errors.push(e.message))
        page.setDefaultTimeout(5000)
        let submissions = 0
        await page.route('**/*', async (r) => {
            const path = new URL(r.request().url()).pathname
            if (path.startsWith('/build/')) return r.fulfill({ path: resolve(dir, path.slice(7)) })
            if (path === url)
                return r.fulfill({
                    contentType: 'text/html',
                    body:
                        '<div id="app" data-page=\'' +
                        data +
                        '\'></div><script type="module" src="/build/' +
                        entry +
                        '"></script>',
                })
            let json = {}
            if (path.endsWith('/references'))
                json = { suppliers: [{ id: 1, supplier_name: 'Demo' }], branches: [], warehouses: [] }
            if (path.endsWith('/imports'))
                json = {
                    list: { data: [bill], total: 1, current_page: 1, last_page: 1 },
                    summary: { uploaded: 1 },
                    events: [],
                    suppliers: [],
                    options: { pages: 10, mb: 5, permissions: [], confidence: 85, rate_change: 5 },
                    permissions: ['upload', 'history', 'submit', 'review', 'settings'],
                    pricing: { normal: 0, packages: [] },
                }
            if (path.endsWith('/imports/1'))
                json = { bill, files: [{ name: 'oil.csv', ext: 'csv', pages: 1 }], same: [] }
            if (path.endsWith('/preview'))
                json = {
                    supplier_id: 1,
                    suppliers: [],
                    duplicates: [],
                    items: [
                        {
                            product_id: 2,
                            suggestions: [{ name: 'Oil', id: 2 }],
                            variants: [],
                            unit: 'LTR',
                            factor: 0.5,
                            previous: 90,
                        },
                    ],
                }
            if (path.endsWith('/preview-totals')) json = { ...amount, items: [{ line_total: 262.5 }] }
            if (path.endsWith('/submit')) {
                submissions++
                assert.equal(r.request().postDataJSON().items[0].factor, 0.5)
                json = { voucher_id: 123 }
            }
            return r.fulfill({ json })
        })
        await page.goto('http://localhost' + url)
        const button = (name) => page.getByRole('button', { name, exact: true }).last()
        await button('Smart Import').click()
        await button('Check & add').click()
        await page.getByText(/2.5 LTR/).waitFor()
        const modal = page.locator('.smart-import')
        assert.equal(await modal.evaluate((el) => el.scrollWidth <= el.clientWidth + 1), true)
        assert.equal(await button('Add to purchases').isDisabled(), true)
        await page.getByLabel(/I checked the items/).check()
        await button('Add to purchases').click()
        await page.getByText(/Purchase #123 posted/).waitFor()
        assert.equal(submissions, 1)
        assert.deepEqual(errors, [])
        console.log(width, 'review passed')
        await page.close()
    }
} finally {
    await browser.close()
}
