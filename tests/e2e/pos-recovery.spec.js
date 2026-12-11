import { chromium, expect, test } from '@playwright/test';

const origin = process.env.BILLIQ_RECOVERY_DRILL_URL;
const endpoint = '/app/sales/pos/offline-sync';

async function drillPage(profile) {
    const page = await profile.newPage();
    await page.goto(origin + '/__drill');
    await page.evaluate(async () => {
        const modules = await Promise.all(['offlineDatabase', 'offlineStorage', 'offlineSales',
            'offlineSaleCalculation', 'offlineRecovery', 'offlineSync'].map((name) => import(`/__drill-modules/${name}.js`)));
        const lib = Object.assign({}, ...modules);
        window.drill = { ...lib, db: lib.createOfflineDatabase('/') };
    });
    return page;
}

test('portable recovery drill against Laravel and disposable MariaDB', async ({ playwright }) => {
    test.skip(!origin, 'Set BILLIQ_RECOVERY_DRILL_URL to the isolated loopback recovery runner.');
    expect(new URL(origin).hostname).toBe('127.0.0.1');
    test.setTimeout(280_000);
    const headers = { 'X-Drill-Run': String(Date.now()), Accept: 'application/json' };
    const request = await playwright.request.newContext({ extraHTTPHeaders: headers });
    const seedResponse = await request.post(origin + '/__drill/seed', { timeout: 180_000, headers: { Accept: 'application/json' } });
    expect(seedResponse.ok(), `Seed returned ${seedResponse.status()}: ${(await seedResponse.text()).slice(0, 700)}`).toBeTruthy();
    const fixture = await seedResponse.json();
    const browser = await chromium.launch();
    try {
        const original = await browser.newContext({ extraHTTPHeaders: headers });
        const source = await drillPage(original);
        const prepared = await source.evaluate(async (fixture) => {
            const lib = window.drill;
            await lib.downloadCatalog(lib.db, '/app/sales/pos/offline-catalog', fixture.scope, new AbortController().signal);
            const [catalog] = await lib.db.settings.toArray();
            const device = await lib.authorizeRecoveryDevice(lib.db, '/app/sales/pos/offline-sync', fixture.scope);
            return { catalog, device };
        }, fixture);
        await original.setOffline(true);
        const archive = await source.evaluate(async ({ fixture, prepared }) => {
            const lib = window.drill;
            const base = { branch_id: fixture.scope.branch_id, warehouse_id: fixture.scope.warehouse_id,
                invoice_date: new Date().toISOString().slice(0, 10), sale_type: 'cash', status: 'approved',
                invoice_type: 'retail_invoice', tax_type: 'intrastate' };
            const bills = [];
            let draft;
            for (const index of [0, 1, 1]) {
                const product = fixture.products[index];
                draft = { ...base, customer_id: fixture.customers[index], items: [{
                    product_id: product.id, product_variant_id: product.variant || null, product: index ? 'Drill Tea' : 'Drill Coffee',
                    quantity: 1, selling_rate: product.price, tax_inclusive: true, gst_rate: product.gst, cess_rate: product.cess,
                    discount_type: index ? 'percentage' : 'amount', discount_value: index ? 5 : 2,
                }], payments: [] };
                const total = lib.calculateOfflineSale(draft).grand_total;
                draft.payments.push({ payment_method_id: fixture.cash, amount: total });
                bills.push(await lib.saveOfflineCashSale(lib.db, fixture.scope, prepared.catalog.generation, crypto.randomUUID(), draft));
            }
            const online = crypto.randomUUID();
            await lib.beginOnlineAttempt(lib.db, fixture.scope, online, 98, draft);
            const key = lib.generateRecoveryKey();
            const before = await Promise.all([lib.db.salesQueue.toArray(), lib.db.stockAdjustments.toArray(), lib.db.syncLogs.toArray()]);
            const text = await lib.exportPendingBills(lib.db, fixture.scope, key);
            const after = await Promise.all([lib.db.salesQueue.toArray(), lib.db.stockAdjustments.toArray(), lib.db.syncLogs.toArray()]);
            const verified = await lib.openRecoveryArchive(text, fixture.scope, key);
            const [device] = await lib.db.devices.toArray();
            return { key, text, billIds: bills.map((bill) => bill.transaction_uuid), online, before, after, verified, draft,
                credentialExcluded: !JSON.stringify(verified).includes(device.sync_secret) && !JSON.stringify(verified).includes('sync_secret') };
        }, { fixture, prepared });
        expect(archive.before).toEqual(archive.after);
        expect(archive.before.map((rows) => rows.length)).toEqual([4, 3, 4]);
        expect(archive.credentialExcluded).toBe(true);
        expect(archive.text).not.toContain(archive.billIds[0]);
        expect(archive.text).not.toContain(archive.key);
        await original.setOffline(false);
        const syncOne = (page, id) => page.evaluate(({ scope, endpoint, id }) => window.drill.syncOfflineCounter(window.drill.db, endpoint, scope,
            { manual: true, onlyUuid: id, active: () => true, changed: () => {} }), { scope: fixture.scope, endpoint, id });
        await syncOne(source, archive.billIds[0]);
        const originalServer = await (await request.get(origin + '/__drill/state')).json();
        expect(originalServer.invoices).toHaveLength(1);
        await original.close();

        const replacement = await browser.newContext({ extraHTTPHeaders: headers });
        const target = await drillPage(replacement);
        const identity = await target.evaluate(async ({ scope, endpoint }) => {
            const lib = window.drill;
            const empty = await lib.db.salesQueue.count();
            await lib.downloadCatalog(lib.db, '/app/sales/pos/offline-catalog', scope, new AbortController().signal);
            const uuid = await lib.authorizeRecoveryDevice(lib.db, endpoint, scope);
            return { empty, uuid };
        }, { scope: fixture.scope, endpoint });
        expect(identity.empty).toBe(0);
        expect(identity.uuid).not.toBe(prepared.device);
        const approve = async () => {
            const admin = { 'X-Drill-Supervisor': 'yes' };
            const session = await request.get(origin + '/__drill/token', { headers: admin });
            const { token } = await session.json();
            return request.put(origin + `/app/platform/companies/${fixture.scope.business_id}/offline-pos/recovery`, {
                headers: { ...admin, 'X-CSRF-TOKEN': token },
                data: { source_uuid: prepared.device, target_uuid: identity.uuid, enabled: true },
            });
        };
        const data = { scope: fixture.scope, endpoint, key: archive.key, text: archive.text };
        const opened = await target.evaluate(async ({ scope, key, text }) => {
            const lib = window.drill;
            const open = (value, secret, counter = scope) => lib.openRecoveryArchive(value, counter, secret).then(() => 'accepted', (error) => error.message);
            const tampered = JSON.parse(text);
            tampered.ciphertext = (tampered.ciphertext[0] === 'A' ? 'B' : 'A') + tampered.ciphertext.slice(1);
            return Promise.all([open(JSON.stringify(tampered), key), open(text, lib.generateRecoveryKey()),
                open(text, ''), open(text, key, { ...scope, warehouse_id: scope.warehouse_id + 1 })]);
        }, data);
        expect(opened).toEqual([
            expect.stringMatching(/damaged/), expect.stringMatching(/incorrect/), expect.stringMatching(/approved vault/), expect.stringMatching(/another counter/),
        ]);
        const restore = (options = {}) => target.evaluate(async ({ scope, endpoint, key, text, options }) => {
            const lib = window.drill;
            const snapshot = await lib.openRecoveryArchive(text, scope, key);
            const authorize = (sources) => lib.authorizeRecoveryDevice(lib.db, endpoint, scope, sources);
            if (options.conflict) {
                const { bill } = snapshot.entries[1];
                await lib.db.salesQueue.add({ ...bill, totals: { ...bill.totals, grand_total: bill.totals.grand_total + 1 } });
            }
            const fail = () => { throw new Error('Injected partial import failure'); };
            if (options.partial) lib.db.stockAdjustments.hook('creating', fail);
            try {
                return { result: await lib.restorePendingBills(lib.db, scope, snapshot, authorize) };
            } catch (error) {
                return { error: error.message, queue: await lib.db.salesQueue.count(), deductions: await lib.db.stockAdjustments.count() };
            } finally {
                if (options.partial) lib.db.stockAdjustments.hook('creating').unsubscribe(fail);
                if (options.conflict) await lib.db.salesQueue.delete(snapshot.entries[1].bill.transaction_uuid);
            }
        }, { ...data, options });
        expect(await restore()).toMatchObject({ error: expect.stringContaining('supervisor'), queue: 0 });
        const approval = await approve();
        expect(approval.ok(), await approval.text()).toBeTruthy();
        await request.post(origin + '/__drill/control', { data: { action: 'expire', target: identity.uuid } });
        expect(await restore()).toMatchObject({ error: expect.stringContaining('expired'), queue: 0 });
        expect((await approve()).ok()).toBeTruthy();
        expect(await restore({ partial: true })).toEqual({ error: 'Injected partial import failure', queue: 0, deductions: 0 });
        expect(await restore({ conflict: true })).toMatchObject({ error: expect.stringContaining('already uses this UUID'), queue: 1, deductions: 0 });
        expect(await restore()).toEqual({ result: { restored: 4, existing: 0 } });
        const restored = await target.evaluate(async ({ fixture, draft }) => {
            const lib = window.drill;
            const [catalog] = await lib.db.settings.toArray();
            const blocked = await lib.saveOfflineCashSale(lib.db, fixture.scope, catalog.generation, crypto.randomUUID(), draft)
                .then(() => 'allowed', (error) => error.message);
            return { blocked, expired: lib.catalogExpired(catalog), bills: await lib.db.salesQueue.toArray(), adjustments: await lib.db.stockAdjustments.toArray(),
                audit: await lib.db.syncLogs.toArray() };
        }, { fixture, draft: archive.draft });
        expect(restored.blocked).toMatch(/refresh|pending verification/i);
        expect(restored.expired).toBe(true);
        for (const entry of archive.verified.entries) {
            const record = restored.bills.find((bill) => bill.transaction_uuid === entry.bill.transaction_uuid);
            const { status, ...properties } = entry.bill;
            expect(record).toMatchObject(properties);
            for (const log of entry.logs) {
                const { id, ...details } = log;
                expect(restored.audit).toContainEqual(expect.objectContaining({ ...details, origin_log_id: id }));
            }
        }
        expect(restored.adjustments).toEqual(archive.before[1]);
        expect(restored.audit.filter((log) => log.event === 'offline_recovery_restored')).toHaveLength(4);
        await syncOne(target, archive.billIds[0]);
        for (const id of archive.billIds.slice(1)) {
            await syncOne(target, id);
            await syncOne(target, id);
        }
        await syncOne(target, archive.online);
        const afterSync = await target.evaluate(() => window.drill.db.salesQueue.toArray());
        expect(afterSync.filter((row) => row.status === 'synced')).toHaveLength(3);
        expect(afterSync.find((row) => row.transaction_uuid === archive.billIds[0])).toMatchObject({
            server_invoice_id: originalServer.invoices[0].id, recovery_already_synchronized: true,
        });
        expect(afterSync.find((row) => row.transaction_uuid === archive.online)).toMatchObject({ status: 'pending_verification', reconciliation: 'not_found' });
        expect(await restore()).toEqual({ result: { restored: 0, existing: 4 } });
        const final = await (await request.get(origin + '/__drill/state')).json();
        expect(final.engine).toContain('MariaDB');
        expect(final.invoices).toHaveLength(3);
        expect(final.payments).toHaveLength(3);
        expect(final.movements).toBe(3);
        expect(final.recorded.filter((row) => row.action === 'recovery')).toHaveLength(2);
        expect(final.mappings.map((row) => row.transaction_uuid).sort()).toEqual([...archive.billIds].sort());
        expect(final.mappings.map((row) => row.temporary_reference)).toEqual(archive.billIds.map((id) =>
            archive.verified.entries.find((entry) => entry.bill.transaction_uuid === id).bill.temporary_reference));
        expect(final.payments.map((row) => Number(row.amount))).toEqual(final.invoices.map((row) => Number(row.grand_total)));
        await request.post(origin + '/__drill/control', { data: { action: 'revoke', target: identity.uuid } });
        expect(await restore()).toMatchObject({ error: expect.stringContaining('not authorized'), queue: 4 });
        expect((await (await request.get(origin + '/__drill/state')).json()).invoices).toHaveLength(3);
    } finally {
        await browser.close();
        await request.dispose();
    }
});
