import { offlineScopeKey } from './offlineContext.js';

const catalogTables = (db) => [db.products, db.variants, db.customers, db.stockSnapshots];

export function catalogExpired(record, now = Date.now()) {
    if (!record) return false;
    const limit = Number(record?.settings?.offline_max_catalog_age_minutes || 0);
    const start = Date.parse(record?.snapshotStartedAt || record?.downloadedAt);
    const expires = Date.parse(record.settings?.offline_authorized_until);
    return !Number.isFinite(expires) || now >= expires || !Number.isFinite(start) || now < start
        || (limit > 0 && now - start >= limit * 60000);
}

async function clearGeneration(db, scope, generation) {
    for (const table of catalogTables(db)) {
        await table.where('[scope+generation]').equals([scope, generation]).delete();
    }
}

async function catalogAttempt(endpoint, params, signal, timeout) {
    const url = new URL(endpoint, window.location.origin);
    url.search = new URLSearchParams(params);
    const response = await fetch(url, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
        redirect: 'error',
        cache: 'no-store',
        signal: AbortSignal.any([signal, AbortSignal.timeout(timeout)].filter(Boolean)),
    });
    if (!response.ok) {
        const error = new Error(`Catalog request failed (${response.status}).`);
        error.status = response.status;
        error.reason = (await response.json().catch(() => null))?.reason;
        throw error;
    }
    return response.json();
}

// The catalog is many small pages, and one slow answer from a busy server used to fail the whole download.
// A page that timed out, was throttled or hit a server error is asked for again; a refusal (401, 403, 404, 409) is not.
export async function catalogRequest(endpoint, params, signal, { timeout = 15000, retries = 0, delay = 1500 } = {}) {
    for (let attempt = 0; ; attempt++) {
        try {
            return await catalogAttempt(endpoint, params, signal, timeout);
        } catch (error) {
            const temporary = !error.status || error.status === 429 || error.status >= 500;
            if (signal?.aborted || !temporary || attempt >= retries) throw error;
            await new Promise((resolve) => setTimeout(resolve, delay * (attempt + 1)));
        }
    }
}

export async function revokeOfflineAuthorization(db, context) {
    if (context) await db.settings.update(offlineScopeKey(context), { 'settings.offline_authorized_until': null });
}

export async function downloadCatalog(db, endpoint, context, signal) {
    const scope = offlineScopeKey(context);
    const generation = crypto.randomUUID();
    const snapshotStartedAt = new Date().toISOString();
    // Only deductions acknowledged before the download began are guaranteed
    // to be reflected in every page of the server stock snapshot.
    const stockSyncThrough = (await db.syncLogs.orderBy('id').last())?.id ?? 0;
    const download = async (section, after) => {
        const page = await catalogRequest(endpoint, { ...context, section, after, limit: 50 }, signal, { timeout: 30000, retries: 3 });
        if (!page.scope || offlineScopeKey(page.scope) !== scope) throw new Error('POS catalog scope changed.');
        return page;
    };
    const downloadPages = async (section, write) => {
        let after = 0;
        do {
            const page = await download(section, after);
            signal.throwIfAborted();
            await write(page.items);
            after = page.next_after;
        } while (after !== null);
    };

    try {
        const { settings } = await download('settings', 0);
        await downloadPages('products', async (items) => {
            const products = [];
            const variants = [];
            const snapshots = [];
            for (const { variants: productVariants, stock, barcodes, ...product } of items) {
                products.push({
                    ...product, scope, generation,
                    barcodeKeys: barcodes.map((mapping) => [scope, generation, mapping.barcode]),
                    barcodeMappings: barcodes,
                });
                for (const variant of productVariants) {
                    variants.push({ ...variant, product_id: product.id, scope, generation });
                }
                for (const snapshot of stock) {
                    snapshots.push({
                        ...snapshot, product_id: product.id, variant_id: snapshot.product_variant_id ?? 0, scope, generation,
                    });
                }
            }
            await db.transaction('rw', db.products, db.variants, db.stockSnapshots, async () => {
                await db.products.bulkPut(products);
                await db.variants.bulkPut(variants);
                await db.stockSnapshots.bulkPut(snapshots);
            });
        });
        await downloadPages('customers', (items) => db.customers.bulkPut(items.map((item) => ({ ...item, scope, generation }))));
        signal.throwIfAborted();

        const downloadedAt = new Date().toISOString();
        await db.transaction('rw', ...catalogTables(db), db.settings, db.devices, db.syncLogs, async () => {
            signal.throwIfAborted();
            const previous = await db.settings.get(scope);
            if (previous && (previous.snapshotStartedAt || previous.downloadedAt) > snapshotStartedAt) {
                await clearGeneration(db, scope, generation);
                return;
            }
            await db.settings.put({ scope, generation, downloadedAt, snapshotStartedAt, stockSyncThrough, settings });
            if (!await db.devices.get(scope)) {
                await db.devices.add({ scope, device_uuid: crypto.randomUUID(), created_at: downloadedAt });
            }
            await db.syncLogs.add({ scope, event: 'catalog_downloaded', created_at: downloadedAt });
            if (previous) await clearGeneration(db, scope, previous.generation);
        });
    } catch (error) {
        await db.transaction('rw', catalogTables(db), () => clearGeneration(db, scope, generation)).catch(() => {});
        throw error;
    }
}

export async function catalogStatus(db, context) {
    const scope = offlineScopeKey(context);
    const [settings, sync] = await db.transaction('r', db.settings, db.syncLogs, () => Promise.all([
        db.settings.get(scope),
        db.syncLogs.where('[scope+event+created_at]').between(
            [scope, 'sales_synchronized', ''], [scope, 'sales_synchronized', '\uffff'], true, true,
        ).last(),
    ]));
    return { downloadedAt: settings?.downloadedAt, synchronizedAt: sync?.created_at, expired: catalogExpired(settings) };
}
