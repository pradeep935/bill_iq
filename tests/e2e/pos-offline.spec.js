import { chromium, test, expect } from '@playwright/test';
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import { extname, resolve, sep } from 'node:path';

const types = {
    '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json',
    '.webmanifest': 'application/manifest+json', '.png': 'image/png', '.svg': 'image/svg+xml',
};

async function servePos(base) {
    const publicDir = resolve('public');
    const manifest = JSON.parse(await readFile(resolve(publicDir, 'build/manifest.json'), 'utf8'));
    const entry = manifest['resources/js/app.js'].file;
    const pos = `${base}/app/sales/pos`;
    const endpoint = `${pos}/offline-catalog`;
    const scope = { operator_id: 1, business_id: 2, branch_id: 3, warehouse_id: 4 };
    const context = { business: { id: 2, name: 'Shop' }, branch: { id: 3, name: 'Main' }, settings: {} };
    const warehouse = { id: 4, branch_id: 3, name: 'Counter' };
    const payments = [{ id: 1, type: 'cash', name: 'Cash' }, { id: 2, type: 'upi', name: 'UPI' }];
    const appPage = {
        component: 'Pos', url: pos, version: 'test',
        props: {
            page: 'pos', auth: { user: { id: 1, role_id: 2 } }, app: { base_url: base }, csrf_token: 'private-session-token',
            context, endpoints: { references: `${pos}/references`, store: `${pos}/checkout`, productSearch: `${pos}/search` }, offlineCatalogUrl: endpoint,
        },
    };
    const state = { unavailable: false, rejectCustomers: false, workerVersion: 'test', productName: 'Test product', checkout: 'ok', requests: [], enabled: true };
    const logo = await readFile(resolve(publicDir, 'images/logos/hari-sivananda-logo.jpg'));
    const printProfile = {
        name: 'Snapshot Shop', phone: '9000000010', email: 'shop@example.test', gstin: 'PRINT-GSTIN',
        address: 'Main counter <address>', thermal_paper_width: '58mm', default_print_format: 'thermal',
        thermal_footer_text: 'Thank you from the counter', show_logo_on_invoice: true, show_logo_on_thermal_receipt: true,
        logo_data: `data:image/jpeg;base64,${logo.toString('base64')}`,
    };
    state.sync = { enabled: false, actions: [], sales: new Map() };
    const product = { id: 5, name: 'Counter Coffee', sku: 'COFFEE', selling_rate: 100, gst_rate: 5, cess_rate: 1, tax_inclusive: true, unit: 'PCS', available_stock: 10 };
    const server = createServer(async (request, response) => {
        const url = new URL(request.url, 'http://localhost');
        const send = (status, type, body) => response.writeHead(status, { 'Content-Type': type, 'Cache-Control': 'no-store' }).end(body);
        const json = (body) => send(200, 'application/json', JSON.stringify(body));
        if (url.pathname === pos) {
            appPage.props.offlineCatalogUrl = state.enabled ? endpoint : null;
            appPage.props.offlinePilotCounters = state.pilotCounters ?? null;
            const data = JSON.stringify(appPage).replaceAll('&', '&amp;').replaceAll("'", '&#39;');
            return send(200, 'text/html', `<!doctype html><link rel="manifest" href="${base}/manifest.webmanifest">
                ${state.enabled ? `<meta name="pos-service-worker" content="${base}/pos-service-worker.js?v=${state.workerVersion}">` : ''}
                <meta name="csrf-token" content="private-session-token">
                <script type="module" src="${base}/build/${entry}"></script>
                <div id="app" data-page='${data}'></div>`);
        }
        if (url.pathname === `${base}/login`) return send(200, 'text/html', '<h1>Private login response</h1>');
        if (url.pathname === `${base}/logout` && request.method === 'POST') {
            return response.writeHead(409, { 'X-Inertia-Location': `${base}/login` }).end();
        }
        if (url.pathname === `${pos}/references`) {
            return json({ customers: [], branches: [context.branch], warehouses: [warehouse], payment_methods: payments });
        }
        if (url.pathname === `${pos}/search`) return json([product]);
        if (url.pathname === `${base}/app/sales/invoices/9/print`) {
            const title = url.searchParams.get('format') === 'thermal' ? 'Online thermal invoice' : 'Online A4 invoice';
            return send(200, 'text/html', `<h1>${title}</h1>`);
        }
        if (url.pathname === `${pos}/offline-sync`) {
            if (!state.sync.enabled) return send(503, 'application/json', '{}');
            if (request.method === 'GET') return json({ token: 'private-sync-token' });
            if (request.headers['x-csrf-token'] !== 'private-sync-token') return send(419, 'application/json', '{}');
            const parts = [];
            for await (const chunk of request) parts.push(chunk);
            const bill = JSON.parse(Buffer.concat(parts));
            state.sync.actions.push({ action: bill.action, uuid: bill.transaction_uuid, manualRetry: Boolean(bill.manual_retry) });
            if (bill.action === 'register') return json({ registered: true });
            const previous = state.sync.sales.get(bill.transaction_uuid);
            if (bill.action === 'verify') return json(previous || {
                state: 'unknown', transaction_uuid: bill.transaction_uuid, reconciliation: 'not_found',
            });
            if (previous) return json(previous);
            if (state.sync.reject || state.sync.rejectReference === bill.temporary_reference
                || (state.sync.limit && state.sync.sales.size >= state.sync.limit)) {
                return send(409, 'application/json', JSON.stringify({
                    reason: 'stock_conflict', message: 'Only 0 are available.', verified_at: new Date().toISOString(),
                    details: { product_id: 5, product: 'Counter Coffee', product_variant_id: 55,
                        variant_sku: 'COFFEE-DARK', requested_quantity: 1, available_quantity: 0 },
                }));
            }
            const sale = {
                state: 'synced', transaction_uuid: bill.transaction_uuid, temporary_reference: bill.temporary_reference,
                sale_id: state.sync.sales.size + 1, invoice_number: `INV-OFF-${state.sync.sales.size + 1}`,
            };
            state.sync.sales.set(bill.transaction_uuid, sale);
            if (state.sync.loseResponse) {
                state.sync.loseResponse = false;
                return send(503, 'application/json', '{}');
            }
            return json(sale);
        }
        if (url.pathname === `${pos}/checkout` && request.method === 'POST') {
            state.requests.push(request.headers['x-billiq-transaction'] || null);
            request.resume();
            await new Promise((done) => request.on('end', done));
            if (state.checkout === 'drop') return response.destroy();
            return json({ sale: { id: 9, invoice_number: 'INV-9', grand_total: 100 } });
        }
        if (url.pathname === endpoint) {
            const section = url.searchParams.get('section');
            if (state.unavailable || (state.rejectCustomers && section === 'customers')) return send(503, 'application/json', '{}');
            if (section === 'status') return json({ available: true });
            if (section === 'settings') return json({ scope, settings: {
                offline_checkout_version: 1, default_print_format: 'a4',
                offline_max_catalog_age_minutes: state.maxCatalogAge || 0,
                offline_authorized_until: new Date(Date.now() + 480 * 60_000).toISOString(),
                business: context.business, branch: context.branch, warehouse, payment_methods: payments,
                print_profile: printProfile,
            } });
            if (section === 'customers') return json({ scope, items: [{ id: 7, customer_name: 'Test customer' }], next_after: null });
            const after = Number(url.searchParams.get('after'));
            if (state.checkoutCatalog) {
                return json({ scope, items: [
                    { ...product, variants: [{ id: 55, sku: 'COFFEE-DARK', barcode: 'DARK-55' }],
                        prices: { wholesale: 90 }, barcodes: [{ barcode: 'DARK-55', product_variant_id: 55 }],
                        stock: [{ product_variant_id: null, available_stock: state.variantStock ?? 2 },
                            { product_variant_id: 55, available_stock: state.variantStock ?? 2 }] },
                    { ...product, id: 6, name: 'Tracked Coffee', sku: 'TRACKED', serial_required: true,
                        variants: [], barcodes: [{ barcode: 'SERIAL-6' }], stock: [{ product_variant_id: null, available_stock: 10 }] },
                ], next_after: null });
            }
            return json({ scope, items: [{
                id: after ? 6 : 5, name: state.productName, variants: [], barcodes: [{ barcode: 'POS-TEST' }],
                stock: [{ product_variant_id: null, available_stock: 2 }],
            }], next_after: after ? null : 5 });
        }
        if (url.pathname === `${base}/test-modules`) {
            return send(200, 'text/html', `<!doctype html><script type="importmap">
                {"imports":{"dexie":"${base}/test-dexie.js"}}</script><h1>Offline storage test</h1>`);
        }
        let file = resolve(publicDir, `.${url.pathname.slice(base.length)}`);
        const module = url.pathname.match(/\/test-modules\/(offlineDatabase|offlineContext|offlineStorage|offlineSales|offlineSaleCalculation|offlineSync|packRates|saleTotals)\.js$/);
        if (module) file = resolve('resources/js/Support', `${module[1]}.js`);
        else if (url.pathname === `${base}/test-dexie.js`) file = resolve('node_modules/dexie/dist/dexie.mjs');
        else if (!url.pathname.startsWith(`${base}/`) || !file.startsWith(publicDir + sep)) return send(404, 'text/plain', 'Missing');
        try {
            send(200, types[extname(file)] || (extname(file) === '.mjs' ? 'text/javascript' : 'application/octet-stream'), await readFile(file));
        } catch {
            send(404, 'text/plain', 'Missing');
        }
    });
    await new Promise((done) => server.listen(0, '127.0.0.1', done));
    return {
        origin: `http://127.0.0.1:${server.address().port}`, pos, endpoint, scope, state, manifest,
        close: () => new Promise((done) => {
            server.close(done);
            server.closeAllConnections();
        }),
    };
}

async function openOfflinePrint(page, label, format, path) {
    const opened = page.context().waitForEvent('page');
    await page.getByRole('button', { name: label, exact: true }).click();
    const popup = await opened;
    await expect(popup.locator('main')).toHaveAttribute('data-format', format);
    await expect(popup.getByRole('button', { name: 'Print / Save PDF' })).toBeVisible();
    await expect.poll(() => popup.locator('#paper-size').textContent()).toContain(format === 'a4' ? 'A4 portrait' : `size: ${format}`);
    if (path) {
        const pdf = await popup.pdf({ path, preferCSSPageSize: true, printBackground: true });
        const boxes = [...pdf.toString('latin1').matchAll(/\/MediaBox\s*\[\s*0\s+0\s+([\d.]+)\s+([\d.]+)\s*\]/g)];
        expect(boxes.length).toBeGreaterThan(0);
        for (const [, width, height] of boxes) {
            const expectedWidth = (format === 'a4' ? 210 : Number.parseInt(format, 10)) * 72 / 25.4;
            expect(Math.abs(Number(width) - expectedWidth)).toBeLessThan(1.5);
            if (format === 'a4') expect(Math.abs(Number(height) - 297 * 72 / 25.4)).toBeLessThan(1.5);
        }
        return { popup, pages: boxes.length };
    }
    return { popup };
}

for (const base of ['', '/bl']) {
    test(`production POS installs and loads a private-data-free shell at ${base || '/'}`, async ({ page, context }) => {
        const fixture = await servePos(base);
        try {
            const cdp = await context.newCDPSession(page);
            const workerErrors = [];
            cdp.on('ServiceWorker.workerErrorReported', ({ errorMessage }) => workerErrors.push(errorMessage.errorMessage));
            await cdp.send('ServiceWorker.enable');
            await page.goto(fixture.origin + fixture.pos);
            await expect(page.getByRole('complementary', { name: 'Offline POS status' })).toContainText('Online');
            await expect.poll(async () => ({
                active: await page.evaluate(() => Boolean(navigator.serviceWorker.controller)),
                workerErrors,
            }), { message: 'POS service worker activates' }).toEqual({ active: true, workerErrors: [] });

            const { installabilityErrors } = await cdp.send('Page.getInstallabilityErrors');
            expect(installabilityErrors).toEqual([]);
            expect(await page.evaluate(async () => (await navigator.serviceWorker.ready).scope)).toBe(`${fixture.origin}${base}/`);

            await page.evaluate((url) => fetch(url), `${base}/login`);
            const cached = await page.evaluate(async () => {
                const keys = await caches.keys();
                return (await (await caches.open(keys[0])).keys()).map((request) => new URL(request.url).pathname);
            });
            expect(cached).toContain(`${base}/pos-offline.html`);
            expect(cached).toContain(`${base}/build/${fixture.manifest['resources/js/offlinePos.js'].file}`);
            expect(cached).not.toContain(fixture.pos);
            expect(cached).not.toContain(`${base}/login`);
            expect(cached).not.toContain(fixture.endpoint);

            fixture.state.workerVersion = 'upgrade';
            await page.reload();
            await page.waitForFunction(async () => Boolean((await navigator.serviceWorker.getRegistration())?.waiting), null, { timeout: 10000 });
            const upgrade = context.serviceWorkers().find((worker) => worker.url().endsWith('v=upgrade'));
            expect(upgrade).toBeDefined();
            await page.goto('about:blank');
            await expect.poll(() => upgrade.evaluate(() => self.registration.active?.scriptURL), { timeout: 15000 }).toMatch(/v=upgrade$/);
            const offlinePage = await context.newPage();
            await offlinePage.goto(fixture.origin + fixture.pos);
            await offlinePage.waitForFunction(() => navigator.serviceWorker.controller?.scriptURL.endsWith('v=upgrade'), null, { timeout: 10000 });
            await expect.poll(() => offlinePage.evaluate(() => caches.keys())).toEqual([
                `billiq-pos:${fixture.origin}${base}/:2:upgrade`,
            ]);

            await context.setOffline(true);
            await offlinePage.reload();
            await expect(offlinePage.getByRole('heading', { name: 'Bill IQ POS' })).toBeVisible();
            await expect(offlinePage.getByRole('status')).toHaveText('The billing server is unreachable.');
            expect(await offlinePage.content()).not.toContain('private-session-token');
            await expect(offlinePage.goto(`${fixture.origin}${base}/login`)).rejects.toThrow();
            await context.setOffline(false);
            await offlinePage.goto(fixture.origin + fixture.pos);
            await expect(offlinePage.getByRole('heading', { name: 'POS Billing', exact: true })).toBeVisible();
        } finally {
            await fixture.close();
        }
    });
}

test('POS downloads paginated data and preserves scoped catalog and queue on failure', async ({ page, context }) => {
    const fixture = await servePos('');
    try {
        await page.goto(fixture.origin + fixture.pos);
        const status = page.getByRole('complementary', { name: 'Offline POS status' });
        await expect(status).toContainText('Initial data not downloaded');
        await status.getByRole('button', { name: 'Download catalog' }).click();
        await expect(status).toContainText('Catalog downloaded');
        await expect(status).toContainText('Last successful synchronization —');
        await page.reload();
        await expect(status).toContainText('Catalog downloaded');

        const storagePage = await context.newPage();
        await storagePage.goto(`${fixture.origin}/test-modules`);
        const initial = await storagePage.evaluate(async () => {
            const { createOfflineDatabase } = await import('/test-modules/offlineDatabase.js');
            const db = createOfflineDatabase('/');
            const record = await db.settings.get('1:2:3:4');
            const pending = { transaction_uuid: crypto.randomUUID(), scope: record.scope, status: 'pending' };
            await db.salesQueue.add(pending);
            const duplicate = await db.salesQueue.add(pending).then(() => false, (error) => error.name === 'ConstraintError');
            const catalog = await db.products.where('[scope+generation]').equals([record.scope, record.generation]).toArray();
            return { duplicate, catalog: catalog.map(({ id, name }) => ({ id, name })), otherScope: await db.settings.get('9:2:3:4') };
        });
        expect(initial).toEqual({
            duplicate: true, catalog: [{ id: 5, name: 'Test product' }, { id: 6, name: 'Test product' }], otherScope: undefined,
        });

        fixture.state.rejectCustomers = true;
        fixture.state.productName = 'Incomplete refresh';
        await status.getByRole('button', { name: 'Refresh catalog' }).click();
        await expect(status).toContainText('Catalog download failed');
        const persisted = await storagePage.evaluate(async () => {
            const { createOfflineDatabase } = await import('/test-modules/offlineDatabase.js');
            const db = createOfflineDatabase('/');
            return { queue: await db.salesQueue.count(), products: (await db.products.toArray()).map(({ name }) => name) };
        });
        expect(persisted).toEqual({ queue: 1, products: ['Test product', 'Test product'] });

        fixture.state.unavailable = true;
        await page.reload();
        await expect(status).toContainText('API unavailable');
        await expect(status).toContainText('Catalog downloaded');
        await context.setOffline(true);
        await expect(status.getByText('Offline', { exact: true })).toBeVisible();
        await context.setOffline(false);
        const logoutPage = await context.newPage();
        await logoutPage.goto(fixture.origin + fixture.pos);
        await logoutPage.getByRole('button', { name: 'Logout', exact: true }).click();
        await expect(logoutPage.getByRole('heading', { name: 'Private login response' })).toBeVisible();
        await expect(status).toContainText('Reload POS to verify your session');
        await expect(status).not.toContainText('Catalog downloaded');
        expect(await storagePage.evaluate(async () => {
            const { createOfflineDatabase } = await import('/test-modules/offlineDatabase.js');
            return createOfflineDatabase('/').salesQueue.count();
        })).toBe(1);
    } finally {
        await fixture.close();
    }
});

test('two browser counters sell the last downloaded unit and the second retains its conflict', async ({ browser }) => {
    const fixture = await servePos('');
    fixture.state.checkoutCatalog = true;
    fixture.state.variantStock = 1;
    fixture.state.sync.enabled = true;
    fixture.state.sync.limit = 1;
    const contexts = [await browser.newContext(), await browser.newContext()];
    try {
        const pages = await Promise.all(contexts.map(async (context) => {
            const page = await context.newPage();
            await page.goto(fixture.origin + fixture.pos);
            await page.getByRole('button', { name: 'Download catalog' }).click();
            await expect(page.getByText('Catalog downloaded', { exact: false })).toBeVisible();
            await context.setOffline(true);
            await page.getByRole('button', { name: 'Open offline checkout' }).click();
            await expect(page.getByText('Offline checkout · Cash only')).toBeVisible();
            await page.getByPlaceholder('Search products or barcode').fill('dark-55');
            await page.getByPlaceholder('Search products or barcode').press('Enter');
            await page.getByRole('button', { name: /Save Offline Cash Bill/ }).click();
            await page.getByText('Pending bills (1)').click();
            return page;
        }));
        const references = await Promise.all(pages.map((page) => page.getByRole('button', { name: /^OFF-/ }).innerText()));
        expect(references[0]).not.toBe(references[1]);
        await contexts[0].setOffline(false);
        await expect(pages[0].getByText('Invoice INV-OFF-1')).toBeVisible();
        await contexts[1].setOffline(false);
        await expect(pages[1].getByText('Conflict', { exact: true })).toBeVisible();
        await expect(pages[1].getByRole('button', { name: references[1] })).toBeVisible();
        expect(fixture.state.sync.sales.size).toBe(1);
    } finally {
        await Promise.all(contexts.map((context) => context.close()));
        await fixture.close();
    }
});

test('offline cash checkout reopens after refresh and browser restart', async ({}, testInfo) => {
    const fixture = await servePos('/bl');
    const address = fixture.origin + fixture.pos;
    const profile = testInfo.outputPath('offline-profile');
    fixture.state.checkoutCatalog = true;
    let browser = await chromium.launchPersistentContext(profile);
    try {
        let page = browser.pages()[0];
        await page.goto(address);
        await page.getByRole('button', { name: 'Download catalog' }).click();
        await expect(page.getByText('Catalog downloaded', { exact: false })).toBeVisible();
        await page.getByRole('button', { name: 'Enable offline reopening' }).click();
        await page.getByLabel('Offline passphrase').fill('offline-test-123');
        await page.getByRole('button', { name: 'Enable reopening', exact: true }).click();
        await expect(page.getByText('Offline reopening enabled for this counter.', { exact: true })).toBeVisible();
        await page.waitForFunction(() => Boolean(navigator.serviceWorker.controller));
        await browser.setOffline(true);
        await page.getByRole('button', { name: 'Open offline checkout' }).click();
        await expect(page.getByText('Offline checkout · Cash only')).toBeVisible();
        // The offline page links the POS styles itself; without them the screen comes up unstyled.
        await expect(page.locator('link[rel=stylesheet][href*="/build/assets/Pos-"]')).toHaveCount(1);
        await expect(page.getByRole('button', { name: 'UPI', exact: true })).toHaveCount(0);
        await page.getByPlaceholder('Type customer name or mobile').fill('Test customer');
        await page.getByRole('option', { name: 'Test customer' }).click();
        const search = page.getByPlaceholder('Search products or barcode');
        await search.fill('serial-6');
        await search.press('Enter');
        await expect(page.getByText('This item requires online batch or serial validation.')).toBeVisible();
        await search.fill('coffee');
        await expect(page.getByRole('button', { name: /Counter Coffee \(COFFEE-DARK\)/ })).toBeVisible();
        await search.fill('dark-55');
        await search.press('Enter');
        await expect(page.getByText('1 Items in Cart')).toBeVisible();
        await page.getByRole('button', { name: /Save Offline Cash Bill/ }).click();
        await expect(page.getByText('Pending bills (1)')).toBeVisible();
        await page.getByText('Pending bills (1)').click();
        await page.getByRole('button', { name: /^OFF-/ }).click();
        const reference = await page.getByRole('button', { name: /^OFF-/ }).innerText();
        await expect(page.getByRole('region', { name: 'Saved bill details' })).toContainText('Counter Coffee');
        await expect(page.getByRole('region', { name: 'Saved bill details' })).toContainText('Test customer');
        const thermal = await openOfflinePrint(page, 'Print last offline bill', '58mm', testInfo.outputPath('pending-58mm.pdf'));
        expect(thermal.pages).toBe(1);
        await expect(thermal.popup.getByText('Pending synchronization', { exact: false })).toBeVisible();
        await expect(thermal.popup.getByText(reference, { exact: true })).toBeVisible();
        await expect(thermal.popup.getByText('Invoice No.')).toHaveCount(0);
        await expect(thermal.popup.getByText('9000000010')).toBeVisible();
        await expect(thermal.popup.getByRole('img', { name: 'Company logo' })).toBeVisible();
        await thermal.popup.close();
        expect(fixture.state.requests).toEqual([]);
        await page.reload();
        await expect(page.getByRole('button', { name: 'Unlock offline POS' })).toBeVisible();
        await expect(page.getByText('Pending bills (1)')).toHaveCount(0);
        await page.getByLabel('Offline passphrase').fill('offline-test-123');
        await page.getByRole('button', { name: 'Unlock offline POS' }).click();
        await page.getByText('Pending bills (1)').click();
        await page.getByRole('button', { name: reference }).click();
        const afterRefresh = await openOfflinePrint(page, 'Print 80 mm', '80mm', testInfo.outputPath('pending-80mm.pdf'));
        expect(afterRefresh.pages).toBe(1);
        await expect(afterRefresh.popup.getByText(reference, { exact: true })).toBeVisible();
        await afterRefresh.popup.close();
        await browser.close();

        browser = await chromium.launchPersistentContext(profile, { offline: true });
        page = browser.pages()[0];
        await page.goto(address);
        await page.getByLabel('Offline passphrase').fill('wrong-password');
        await page.getByRole('button', { name: 'Unlock offline POS' }).click();
        await expect(page.getByRole('alert')).toHaveText('Offline access could not be unlocked.');
        await page.getByLabel('Offline passphrase').fill('offline-test-123');
        await page.getByRole('button', { name: 'Unlock offline POS' }).click();
        await expect(page.getByText('Pending bills (1)')).toBeVisible();
        await page.getByText('Pending bills (1)').click();
        await page.getByRole('button', { name: reference }).click();
        const afterRestart = await openOfflinePrint(page, 'Print A4', 'a4', testInfo.outputPath('pending-a4.pdf'));
        expect(afterRestart.pages).toBe(1);
        await expect(afterRestart.popup.getByText(reference, { exact: true })).toBeVisible();
        await afterRestart.popup.close();
        await page.getByPlaceholder('Search products or barcode').fill('COFFEE-DARK');
        await expect(page.getByRole('button', { name: /Counter Coffee \(COFFEE-DARK\).*Stock 1/ })).toBeVisible();
        fixture.state.sync.enabled = true;
        fixture.state.sync.reject = true;
        await browser.setOffline(false);
        await page.reload();
        await expect(page.getByRole('complementary', { name: 'Offline POS status' })).toContainText('Online');
        await page.getByText('Pending bills (1)').click();
        await page.getByRole('button', { name: reference }).click();
        await page.getByRole('button', { name: 'Sync bills', exact: true }).click();
        await expect(page.getByRole('region', { name: 'Saved bill details' })).toContainText('Conflict');
        await browser.close();
        browser = await chromium.launchPersistentContext(profile, { offline: true });
        page = browser.pages()[0];
        await page.goto(address);
        await page.getByLabel('Offline passphrase').fill('offline-test-123');
        await page.getByRole('button', { name: 'Unlock offline POS' }).click();
        await page.getByText('Pending bills (1)').click();
        await page.getByRole('button', { name: /^OFF-/ }).click();
        const detail = page.getByRole('region', { name: 'Saved bill details' });
        await expect(detail).toContainText('Last verified');
        await expect(detail).toContainText('Variant COFFEE-DARK · Requested 1 · Available at server verification 0');
        await expect(detail).toContainText('Device ');
        fixture.state.sync.reject = false;
        await browser.setOffline(false);
        await page.getByRole('button', { name: 'Retry this bill' }).click();
        await expect(page.getByText('Synced bills')).toBeVisible();
        expect(fixture.state.sync.actions.some(({ manualRetry }) => manualRetry)).toBe(true);
        await expect(detail.getByText('Invoice INV-OFF-1')).toBeVisible();
        await browser.setOffline(true);
        const synced = await openOfflinePrint(page, 'Print A4', 'a4', testInfo.outputPath('synced-a4.pdf'));
        await expect(synced.popup.getByText('Synced invoice copy')).toBeVisible();
        await expect(synced.popup.getByText('INV-OFF-1', { exact: true })).toBeVisible();
        await expect(synced.popup.getByText(reference, { exact: true })).toBeVisible();
        await synced.popup.close();
    } finally {
        await browser.close();
        await fixture.close();
    }
});

test('sync retains stock conflicts and verifies a lost response without another submission', async ({ page, context }) => {
    const fixture = await servePos('');
    fixture.state.checkoutCatalog = true;
    fixture.state.sync.enabled = true;
    try {
        await page.goto(fixture.origin + fixture.pos);
        await page.getByRole('button', { name: 'Download catalog' }).click();
        await expect(page.getByText('Catalog downloaded', { exact: false })).toBeVisible();
        await context.setOffline(true);
        await page.getByRole('button', { name: 'Open offline checkout' }).click();
        await expect(page.getByText('Offline checkout · Cash only')).toBeVisible();
        const search = page.getByPlaceholder('Search products or barcode');
        await search.fill('dark-55');
        await search.press('Enter');
        await page.getByRole('button', { name: /Save Offline Cash Bill/ }).click();
        await page.getByText('Pending bills (1)').click();
        const reference = await page.getByRole('button', { name: /^OFF-/ }).innerText();
        fixture.state.sync.rejectReference = reference;
        await search.fill('dark-55');
        await search.press('Enter');
        await page.getByRole('button', { name: /Save Offline Cash Bill/ }).click();
        await expect(page.getByText('Pending bills (2)')).toBeVisible();
        await context.setOffline(false);
        await expect(page.getByText('Only 0 are available.')).toBeVisible();
        await expect(page.getByText('Conflict', { exact: true })).toBeVisible();
        await expect(page.getByText('Invoice INV-OFF-1')).toBeVisible();
        expect(fixture.state.sync.sales.size).toBe(1);
        const uuid = fixture.state.sync.actions.find(({ action }) => action === 'submit').uuid;
        fixture.state.sync.rejectReference = null;
        fixture.state.sync.loseResponse = true;
        await page.getByRole('button', { name: 'Sync bills' }).click();
        await expect(page.getByText('Verification Required', { exact: true })).toBeVisible();
        await page.getByRole('button', { name: 'Sync bills' }).click();
        await expect(page.getByText('Invoice INV-OFF-2')).toBeVisible();
        await expect(page.getByRole('button', { name: reference })).toBeVisible();
        expect(fixture.state.sync.actions.filter(({ uuid: id }) => id === uuid).map(({ action }) => action))
            .toEqual(['submit', 'submit', 'verify']);
        expect(fixture.state.sync.sales.size).toBe(2);
    } finally {
        await fixture.close();
    }
});

test('offline print wraps long bill details across A4 pages and reprinting leaves the ledger and bill intact', async ({ page, context }, testInfo) => {
    const fixture = await servePos('');
    try {
        await page.goto(fixture.origin + fixture.pos);
        await page.getByRole('button', { name: 'Download catalog' }).click();
        await expect(page.getByText(/Catalog downloaded/)).toBeVisible();
        const storage = await context.newPage();
        await storage.goto(`${fixture.origin}/test-modules`);
        await storage.evaluate(async () => {
            await import('/test-modules/offlineDatabase.js');
            await import('/test-modules/offlineSales.js');
            await import('/test-modules/offlineSaleCalculation.js');
        });
        // Keep the POS in its offline workflow while headless Chromium opens
        // and prints other targets. The context also blocks network traffic.
        await page.evaluate(() => Object.defineProperty(navigator, 'onLine', { get: () => false }));
        await context.setOffline(true);
        const bills = await storage.evaluate(async () => {
            const { createOfflineDatabase } = await import('/test-modules/offlineDatabase.js');
            const { saveOfflineCashSale, offlineBillForPrint } = await import('/test-modules/offlineSales.js');
            const { calculateOfflineSale } = await import('/test-modules/offlineSaleCalculation.js');
            const db = createOfflineDatabase('/');
            const scope = { operator_id: 1, business_id: 2, branch_id: 3, warehouse_id: 4 };
            const [settings] = await db.settings.toArray();
            const keys = { scope: settings.scope, generation: settings.generation };
            const customer = 'Very long customer '.repeat(8) + '<script>window.__printInjected=true</script>';
            await db.customers.update([settings.scope, settings.generation, 7], { customer_name: customer, gstin: 'CUSTOMER-GSTIN' });
            const products = [71, 72].map((id) => ({
                ...keys, id, name: 'Long product', barcode: `BAR-${id}`, sku: `SKU-${id}`, gst_rate: 18, cess_rate: 2,
                product_type: 'service', item_type: 'non_stock', unit: 'PCS', tax_inclusive: id === 71,
            }));
            await db.products.bulkPut(products);
            await db.stockSnapshots.bulkPut(products.map(({ id }) => ({
                ...keys, product_id: id, variant_id: 0, available_stock: null, batches: [],
            })));
            const items = Array.from({ length: 85 }, (_, index) => {
                const product = products[index % 2];
                return {
                    product_id: product.id, product: `Item ${index + 1} ${'MultiPageLongProductName'.repeat(5)}${index === 84 ? ' LAST-MULTIPAGE-ITEM' : ''}`,
                    barcode: product.barcode, sku: product.sku, quantity: 2, unit: 'PCS', selling_rate: 75, gst_rate: 18, cess_rate: 2,
                    tax_inclusive: product.tax_inclusive, discount_type: 'amount', discount_value: 5,
                    remarks: index === 0 ? '<img src="https://example.test/injected.png" onerror="window.__printInjected=true">' : '',
                };
            });
            const draft = {
                branch_id: 3, warehouse_id: 4, customer_id: 7, invoice_date: '2026-12-07', status: 'approved',
                sale_type: 'cash', tax_type: 'intrastate', invoice_type: 'tax_invoice',
                voucher_discount_type: 'amount', voucher_discount_value: 10, items, payments: [],
            };
            const grand = calculateOfflineSale(draft).grand_total;
            const long = await saveOfflineCashSale(db, scope, settings.generation, crypto.randomUUID(), {
                ...draft, payments: [{ payment_method_id: 1, amount: grand + 10 }],
            });
            const free = await saveOfflineCashSale(db, scope, settings.generation, crypto.randomUUID(), {
                ...draft, items: items.slice(0, 1), voucher_discount_type: 'percentage', voucher_discount_value: 100,
            });
            const rejected = await offlineBillForPrint(db, { ...scope, operator_id: 99 }, long.transaction_uuid).then(() => false, () => true);
            await db.settings.update(settings.scope, { settings: { ...settings.settings, print_profile: { name: 'Updated profile' } } });
            return { long: long.temporary_reference, free: free.temporary_reference, grand, rejected };
        });
        expect(bills.rejected).toBe(true);
        const localState = () => storage.evaluate(async () => {
            const { createOfflineDatabase } = await import('/test-modules/offlineDatabase.js');
            const db = createOfflineDatabase('/');
            return Promise.all([db.salesQueue, db.syncLogs, db.devices, db.stockAdjustments, db.printProfiles].map((table) => table.toArray()));
        });
        const before = await localState();
        await page.getByRole('button', { name: 'Open offline checkout' }).click();
        await expect(page.getByText('Offline checkout · Cash only')).toBeVisible();
        await page.getByText('Pending bills (2)').click();
        await page.getByRole('button', { name: bills.long }).click();
        const multi = await openOfflinePrint(page, 'Print A4', 'a4', testInfo.outputPath('multi-page-a4.pdf'));
        expect(multi.pages).toBeGreaterThan(2);
        await expect(multi.popup.getByText('LAST-MULTIPAGE-ITEM', { exact: false })).toBeVisible();
        await expect(multi.popup.getByText('Tax incl.', { exact: true }).first()).toBeVisible();
        await expect(multi.popup.getByText('Tax excl.', { exact: true }).first()).toBeVisible();
        await expect(multi.popup.getByText('Item discounts', { exact: true })).toBeVisible();
        await expect(multi.popup.getByText('Bill discount', { exact: true })).toBeVisible();
        await expect(multi.popup.getByText('Snapshot Shop', { exact: true })).toBeVisible();
        await expect(multi.popup.getByText('Updated profile')).toHaveCount(0);
        await expect(multi.popup.getByText('<script>window.__printInjected=true</script>', { exact: false })).toBeVisible();
        await expect(multi.popup.locator('script, img[src^="http"]')).toHaveCount(0);
        const grand = `Rs. ${new Intl.NumberFormat('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(bills.grand)}`;
        await expect(multi.popup.getByRole('region', { name: 'Totals' })).toContainText(grand);
        await multi.popup.evaluate(() => { window.print = () => { window.__printClicked = true; }; });
        await multi.popup.getByRole('button', { name: 'Print / Save PDF' }).click();
        expect(await multi.popup.evaluate(() => window.__printClicked)).toBe(true);
        await multi.popup.close();
        const reprint = await openOfflinePrint(page, 'Print A4', 'a4');
        await expect(reprint.popup.getByText(bills.long, { exact: true })).toBeVisible();
        await reprint.popup.close();
        await page.getByRole('button', { name: bills.free }).click();
        const free = await openOfflinePrint(page, 'Print 58 mm', '58mm', testInfo.outputPath('fully-discounted-58mm.pdf'));
        expect(free.pages).toBe(1);
        await expect(free.popup.getByText('No payment due')).toBeVisible();
        await expect(free.popup.getByText('Cash received')).toHaveCount(0);
        await free.popup.close();
        expect(await localState()).toEqual(before);
        expect(fixture.state.requests).toEqual([]);
        expect(fixture.state.sync.actions).toEqual([]);
    } finally {
        await fixture.close();
    }
});

test('expired authorization blocks new offline bills and leaves bills, deductions and audit history untouched', async ({ page, context }) => {
    const fixture = await servePos('');
    fixture.state.checkoutCatalog = true;
    try {
        await page.goto(fixture.origin + fixture.pos);
        await page.getByRole('button', { name: 'Download catalog' }).click();
        await expect(page.getByText('Catalog downloaded', { exact: false })).toBeVisible();
        const storage = await context.newPage();
        await storage.goto(`${fixture.origin}/test-modules`);
        await storage.evaluate(() => import('/test-modules/offlineDatabase.js'));
        await context.setOffline(true);
        await page.getByRole('button', { name: 'Open offline checkout' }).click();
        await expect(page.getByText('Offline checkout · Cash only')).toBeVisible();
        await page.getByPlaceholder('Search products or barcode').fill('dark-55');
        await page.getByPlaceholder('Search products or barcode').press('Enter');
        await page.getByRole('button', { name: /Save Offline Cash Bill/ }).click();
        await expect(page.getByText('Pending bills (1)')).toBeVisible();
        const saved = await storage.evaluate(async () => {
            const { createOfflineDatabase } = await import('/test-modules/offlineDatabase.js');
            const db = createOfflineDatabase('/');
            const [settings] = await db.settings.toArray();
            const [bill] = await db.salesQueue.toArray();
            await db.salesQueue.update(bill.transaction_uuid, { next_retry_at: Number.MAX_SAFE_INTEGER });
            await db.settings.update(settings.scope, { 'settings.offline_authorized_until': new Date(Date.now() - 1000).toISOString() });
            return {
                generation: settings.generation, bills: await db.salesQueue.toArray(),
                deductions: await db.stockAdjustments.toArray(), logs: await db.syncLogs.toArray(),
            };
        });

        await context.setOffline(false);
        await page.reload();
        await expect(page.getByText(/Catalog downloaded.*Refresh required/)).toBeVisible();
        await context.setOffline(true);
        await page.getByRole('button', { name: 'Open offline checkout' }).click();
        await expect(page.getByText('Offline checkout · Cash only')).toBeVisible();
        await expect(page.getByText('Refresh the catalog online before starting another offline bill.', { exact: true })).toBeVisible();
        await expect(page.getByText('Pending bills (1)')).toBeVisible();
        expect(await storage.evaluate(async () => {
            const { createOfflineDatabase } = await import('/test-modules/offlineDatabase.js');
            const db = createOfflineDatabase('/');
            return { bills: await db.salesQueue.toArray(), deductions: await db.stockAdjustments.toArray(), logs: await db.syncLogs.toArray() };
        })).toEqual({ bills: saved.bills, deductions: saved.deductions, logs: saved.logs });
        await context.setOffline(false);
        await page.reload();
        await page.getByRole('button', { name: 'Refresh catalog' }).click();
        await expect(page.getByText(/Catalog downloaded.*Refresh required/)).toHaveCount(0);
        // The old text also goes while the download is still running; wait for the new catalog.
        await expect(page.getByText('Catalog downloaded', { exact: false })).toBeVisible();
        await expect(page.getByText('Pending bills (1)')).toBeVisible();
        const result = await storage.evaluate(async ({ scope, previousGeneration }) => {
            const { createOfflineDatabase } = await import('/test-modules/offlineDatabase.js');
            const { findOfflineProducts } = await import('/test-modules/offlineSales.js');
            const db = createOfflineDatabase('/');
            const [product] = await findOfflineProducts(db, scope, 'dark-55', 'retail', true);
            return {
                onHand: product.available_stock, pending: await db.salesQueue.count(), deductions: await db.stockAdjustments.count(),
                refreshed: product.generation !== previousGeneration,
            };
        }, { scope: fixture.scope, previousGeneration: saved.generation });
        expect(result).toEqual({ onHand: 1, pending: 1, deductions: 1, refreshed: true });
    } finally {
        await fixture.close();
    }
});

test('offline checkout rolls back the bill, stock, and sequence together', async ({ page, context }) => {
    const fixture = await servePos('');
    fixture.state.checkoutCatalog = true;
    try {
        await page.goto(fixture.origin + fixture.pos);
        await page.getByRole('button', { name: 'Download catalog' }).click();
        await expect(page.getByText('Catalog downloaded', { exact: false })).toBeVisible();
        const storagePage = await context.newPage();
        await storagePage.goto(`${fixture.origin}/test-modules`);
        const results = await storagePage.evaluate(async (scope) => {
            const { createOfflineDatabase } = await import('/test-modules/offlineDatabase.js');
            const { findOfflineProducts, saveOfflineCashSale } = await import('/test-modules/offlineSales.js');
            const db = createOfflineDatabase('/');
            const [product] = await findOfflineProducts(db, scope, 'dark-55', 'wholesale', true);
            const draft = {
                branch_id: 3, warehouse_id: 4, invoice_date: '2026-12-07', sale_type: 'cash', status: 'approved',
                invoice_type: 'retail_invoice', tax_type: 'intrastate', payments: [{ payment_method_id: 1, amount: 90 }],
                items: [{ product_id: product.id, product: product.name, product_variant_id: 55,
                    quantity: 1, selling_rate: product.selling_rate, gst_rate: product.gst_rate, cess_rate: product.cess_rate }],
            };
            const uuid = crypto.randomUUID();
            const failure = () => { throw new Error('Injected storage failure'); };
            db.syncLogs.hook('creating', failure);
            const save = (id, data = draft) => saveOfflineCashSale(db, scope, product.generation, id, data).then(
                (bill) => bill.temporary_reference, (error) => error.message,
            );
            const failed = await save(uuid);
            db.syncLogs.hook('creating').unsubscribe(failure);
            const clean = [await db.salesQueue.count(), await db.stockAdjustments.count(), (await db.devices.toArray())[0].sale_sequence];
            const saved = await save(uuid);
            const duplicate = await save(uuid);
            const overstock = await save(crypto.randomUUID(), {
                ...draft, items: [{ ...draft.items[0], quantity: 2 }], payments: [{ payment_method_id: 1, amount: 180 }],
            });
            const noncash = await save(crypto.randomUUID(), { ...draft, payments: [{ payment_method_id: 2, amount: 90 }] });
            const [remaining] = await findOfflineProducts(db, scope, 'dark-55', 'retail', true);
            const records = await db.salesQueue.toArray();
            const zero = await saveOfflineCashSale(db, scope, product.generation, crypto.randomUUID(), {
                ...draft, voucher_discount_type: 'percentage', voucher_discount_value: 100, payments: [],
            });
            return {
                failed, clean, saved, duplicate, overstock, noncash, stock: remaining.available_stock, count: records.length,
                total: records[0].totals.grand_total, zero: [zero.totals.grand_total, zero.totals.payment_status, zero.payment_method],
            };
        }, fixture.scope);
        expect(results).toMatchObject({
            failed: 'Injected storage failure', clean: [0, 0, undefined],
            duplicate: 'This bill is already saved locally.', overstock: 'Counter Coffee has only 1 available at this counter.',
            noncash: 'Offline checkout requires a cash payment.', stock: 1, count: 1, total: 90,
            zero: [0, 'unpaid', 'No payment due'],
        });
        expect(results.saved).toMatch(/^OFF-[A-F0-9]{32}-000001$/);
    } finally {
        await fixture.close();
    }
});

test('ambiguous online checkout keeps its UUID and prevents a second checkout', async ({ page }) => {
    const fixture = await servePos('');
    fixture.state.checkout = 'drop';
    fixture.state.sync.enabled = true;
    try {
        await page.goto(fixture.origin + fixture.pos);
        const search = page.getByPlaceholder('Search products or barcode');
        await search.fill('Coffee');
        await page.getByRole('button', { name: /Counter Coffee/ }).click();
        await page.getByRole('button', { name: /Complete Sale/ }).click();
        await expect(page.getByText('An online checkout is pending verification at this counter.')).toBeVisible();
        const firstAttemptCount = fixture.state.requests.length;
        expect(firstAttemptCount).toBeGreaterThan(0);
        expect(new Set(fixture.state.requests).size).toBe(1);
        expect(fixture.state.requests[0]).toMatch(/^[a-f0-9-]{36}$/);
        await page.reload();
        await search.fill('Coffee');
        await page.getByRole('button', { name: /Counter Coffee/ }).click();
        await expect(page.getByRole('button', { name: /Complete Sale/ })).toBeDisabled();
        await page.getByText('Pending bills (1)').click();
        await page.getByRole('button', { name: fixture.state.requests[0] }).click();
        await page.getByRole('button', { name: 'Verify checkout' }).click();
        await expect(page.getByLabel('Saved bill details')).toContainText('No matching server invoice was found.');
        await expect(page.getByLabel('Saved bill details')).toContainText('Expected payments');
        expect(fixture.state.sync.actions.filter((action) => action.action === 'submit')).toHaveLength(0);
        expect(fixture.state.requests).toHaveLength(firstAttemptCount);
    } finally {
        await fixture.close();
    }
});

test('a non-pilot warehouse keeps normal online checkout while the master flag is enabled', async ({ page }) => {
    const fixture = await servePos('');
    fixture.state.pilotCounters = [{ branch_id: 3, warehouse_id: 99 }];
    try {
        await page.goto(fixture.origin + fixture.pos);
        await expect(page.getByRole('complementary', { name: 'Offline POS status' })).toHaveCount(0);
        await page.getByPlaceholder('Search products or barcode').fill('Coffee');
        await page.getByRole('button', { name: /Counter Coffee/ }).click();
        await page.getByRole('button', { name: /Complete Sale/ }).click();
        await expect(page.getByText('Invoice INV-9')).toBeVisible();
        expect(fixture.state.requests).toEqual([null]);
    } finally {
        await fixture.close();
    }
});

test('POS downloads and inspects an encrypted pending-bill archive from the recovery panel', async ({ page, context }) => {
    const fixture = await servePos('');
    fixture.state.checkoutCatalog = true;
    try {
        await page.goto(fixture.origin + fixture.pos);
        await page.getByRole('button', { name: 'Download catalog' }).click();
        await expect(page.getByText('Catalog downloaded', { exact: false })).toBeVisible();
        await context.setOffline(true);
        await page.getByRole('button', { name: 'Open offline checkout' }).click();
        await expect(page.getByText('Offline checkout · Cash only')).toBeVisible();
        await page.getByPlaceholder('Search products or barcode').fill('dark-55');
        await page.getByPlaceholder('Search products or barcode').press('Enter');
        await page.getByRole('button', { name: /Save Offline Cash Bill/ }).click();
        await expect(page.getByText('Pending bills (1)')).toBeVisible();
        await page.getByText('Pending bill backup and recovery').click();
        await page.getByRole('button', { name: 'Generate recovery key' }).click();
        const key = await page.getByLabel('Copy this key to the approved vault').inputValue();
        expect(key).toMatch(/^[0-9a-f]{64}$/);
        const saved = page.waitForEvent('download');
        await page.getByRole('button', { name: 'Download encrypted backup' }).click();
        const file = await saved;
        expect(file.suggestedFilename()).toMatch(/\.billiq$/);
        const contents = await readFile(await file.path());
        expect(JSON.parse(contents.toString('utf8'))).toMatchObject({ cipher: 'AES-256-GCM', version: 1 });
        expect(contents.toString('utf8')).not.toContain(key);
        await expect(page.getByLabel('Recovery key', { exact: true })).toHaveValue('');
        await page.getByLabel('Recovery archive', { exact: true }).setInputFiles({
            name: 'drill.billiq', mimeType: 'application/json', buffer: contents,
        });
        await page.getByLabel('Recovery key', { exact: true }).fill(key);
        await page.getByRole('button', { name: 'Inspect archive' }).click();
        await expect(page.getByText('1 transactions verified in the archive.')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Restore pending bills' })).toBeDisabled();
        await expect(page.getByText('Pending bills (1)')).toBeVisible();
    } finally {
        await fixture.close();
    }
});

test('feature-disabled POS posts online without offline controls or a transaction header', async ({ page }) => {
    const fixture = await servePos('');
    fixture.state.enabled = false;
    try {
        await page.goto(fixture.origin + fixture.pos);
        await expect(page.getByRole('complementary', { name: 'Offline POS status' })).toHaveCount(0);
        await page.getByPlaceholder('Search products or barcode').fill('Coffee');
        await page.getByRole('button', { name: /Counter Coffee/ }).click();
        await page.getByRole('button', { name: /Complete Sale/ }).click();
        await expect(page.getByText('Invoice INV-9')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Print last offline bill' })).toHaveCount(0);
        for (const [label, name, suffix] of [
            ['Print A4 Invoice', 'Online A4 invoice', ''],
            ['Print Receipt', 'Online thermal invoice', '?format=thermal'],
        ]) {
            const opened = page.context().waitForEvent('page');
            await page.getByRole('button', { name: label, exact: true }).click();
            const printed = await opened;
            await expect(printed.getByRole('heading', { name })).toBeVisible();
            expect(printed.url()).toBe(`${fixture.origin}/app/sales/invoices/9/print${suffix}`);
            await printed.close();
        }
        expect(fixture.state.requests).toEqual([null]);
    } finally {
        await fixture.close();
    }
});
