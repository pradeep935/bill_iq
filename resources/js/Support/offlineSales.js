import { offlineScopeKey } from './offlineContext.js';
import { calculateOfflineSale } from './offlineSaleCalculation.js';
import { allowsFraction, fixedPackOf, readPackBarcode } from './packRates.js';
import { catalogExpired } from './offlineStorage.js';
import { filledDispatch } from './dispatchDetails.js';

const number = (value) => Number(value || 0);
const milli = (value) => Math.round(value * 1000);
const itemKey = (product, variant) => [Number(product), Number(variant || 0)];
const normalized = (value) => String(value ?? '').trim().toLowerCase();
const inventoryScope = (scope) => scope.slice(scope.indexOf(':') + 1);
const plain = (value) => JSON.parse(JSON.stringify(value));
const catalogTables = (db) => [db.settings, db.products, db.variants, db.stockSnapshots, db.stockAdjustments];

export async function offlineReferences(db, context) {
    const scope = offlineScopeKey(context);
    return db.transaction('r', db.settings, db.customers, async () => {
        const record = await db.settings.get(scope);
        if (!record) throw new Error('Download the catalog for this counter first.');
        const customers = await db.customers.where('[scope+generation]').equals([scope, record.generation]).toArray();
        const { branch, warehouse, payment_methods } = record.settings;
        return { record, references: { customers, branches: [branch], warehouses: [warehouse], payment_methods } };
    });
}

export function unsupportedOfflineInventory(product, batchId) {
    return Boolean(batchId || product.batch_required || product.serial_required || product.requires_packing_selection
        || ['batch', 'batch_expiry', 'batch_serial', 'serial'].includes(product.tracking_type));
}

async function localStock(db, scope, generation, product, variant, stockSyncThrough = 0) {
    const snapshot = await db.stockSnapshots.get([scope, generation, product, variant]);
    if (!snapshot) throw new Error('Stock was not downloaded for this item. Refresh the offline catalog.');
    if (snapshot.available_stock === null) return null;
    const adjustments = await db.stockAdjustments.where('[inventory_scope+product_id+variant_id]').equals([inventoryScope(scope), product, variant]).toArray();
    return (milli(snapshot.available_stock) - adjustments
        .filter((record) => !record.synced_log_id || record.synced_log_id > stockSyncThrough)
        .reduce((sum, record) => sum + record.quantity_milli, 0)) / 1000;
}

export async function findOfflineProducts(db, context, query, priceType, scan = false) {
    const scope = offlineScopeKey(context);
    const needle = normalized(query);
    if (!needle) return [];
    return db.transaction('r', catalogTables(db), async () => {
        const settings = await db.settings.get(scope);
        if (!settings) throw new Error('Download the catalog for this counter first.');
        if (catalogExpired(settings)) throw new Error('Refresh the catalog online before starting another offline bill.');
        const { generation } = settings;
        const key = [scope, generation];
        const productQuery = db.products.where('[scope+generation]').equals(key);
        const variantQuery = db.variants.where('[scope+generation]').equals(key);
        const matches = (field) => scan ? normalized(field) === needle : normalized(field).includes(needle);
        const packCode = scan ? readPackBarcode(query) : null;
        const isScannedPack = (product) => Boolean(packCode && product.id === packCode.productId && fixedPackOf(product.sale_packs, packCode.quantity));
        const products = await productQuery.filter((product) => (
            isScannedPack(product) || matches(product.sku) || product.barcodeMappings.some((mapping) => matches(mapping.barcode))
            || (!scan && [product.name, product.short_name].some(matches))
        )).limit(30).toArray();
        const matchingVariants = await variantQuery.filter((variant) => matches(variant.sku) || matches(variant.barcode)).limit(30).toArray();
        const missingParentIds = [...new Set(matchingVariants.map((variant) => variant.product_id))].filter((id) => !products.some((product) => product.id === id));
        products.push(...(await db.products.bulkGet(missingParentIds.map((id) => [...key, id]))).filter(Boolean));
        const rows = [];

        for (const product of products) {
            const variants = await db.variants.where('[scope+generation+product_id]').equals([...key, product.id]).toArray();
            const mapped = product.barcodeMappings.filter((mapping) => matches(mapping.barcode));
            const productMatch = isScannedPack(product) || matches(product.sku) || (!scan && [product.name, product.short_name].some(matches));
            const options = variants.length ? variants : [{ id: 0, sku: product.sku, barcode: product.barcode }];
            for (const variant of options) {
                const mapping = mapped.find((entry) => Number(entry.product_variant_id || 0) === variant.id);
                const exactBarcode = mapping || (matches(variant.barcode) && variant.barcode);
                const genericBarcode = mapped.some((entry) => !entry.product_variant_id);
                if (!productMatch && !exactBarcode && !matches(variant.sku) && !genericBarcode) continue;
                rows.push({
                    ...product,
                    ...(isScannedPack(product) ? { scanned_pack: packCode.quantity } : {}),
                    name: variant.id && variant.sku ? `${product.name} (${variant.sku})` : product.name,
                    sku: variant.sku || product.sku,
                    barcode: mapping?.barcode || variant.barcode || product.barcode,
                    product_variant_id: variant.id || null,
                    batch_id: mapping?.batch_id || null,
                    selling_rate: product.prices?.[priceType] ?? product.selling_rate,
                    available_stock: await localStock(db, scope, generation, product.id, variant.id, settings.stockSyncThrough),
                    batches: [],
                    matchPriority: exactBarcode ? 0 : (genericBarcode ? 1 : 2),
                });
                if (!scan && rows.length >= 30) return rows;
            }
        }

        rows.sort((left, right) => left.matchPriority - right.matchPriority);
        if (scan && rows.length > 1 && rows[0].matchPriority === rows[1].matchPriority) {
            throw new Error('This code matches multiple items or variants. Search and select the specific variant.');
        }
        return scan ? rows.slice(0, 1) : rows;
    });
}

export function salePayloadSnapshot(data) {
    const {
        branch_id, warehouse_id, customer_id, invoice_date, sale_type, invoice_type,
        tax_type, voucher_discount_type, voucher_discount_value, shipping_amount,
        other_charges, remarks, reference_number, terms_and_conditions, status,
    } = data;
    return plain({
        branch_id, warehouse_id, customer_id, invoice_date, sale_type, invoice_type,
        tax_type, voucher_discount_type, voucher_discount_value, shipping_amount,
        other_charges, remarks, reference_number, terms_and_conditions, status,
        // Only filled-in dispatch fields, so a bill without them is saved exactly as before.
        ...filledDispatch(data),
        items: data.items.map((item) => ({
            product_id: item.product_id, product_variant_id: item.product_variant_id || null, batch_id: item.batch_id || null,
            unit_id: item.unit_id || null, unit: item.unit, hsn_code: item.hsn_code, product: item.product,
            sku: item.sku, quantity: item.quantity, free_quantity: item.free_quantity,
            selling_rate: item.selling_rate === '' ? 0 : item.selling_rate, mrp: item.mrp,
            discount_type: item.discount_type, discount_value: item.discount_value,
            gst_rate: item.gst_rate, cess_rate: item.cess_rate, tax_inclusive: item.tax_inclusive, remarks: item.remarks,
            // A fixed pack is billed as count x pack price; the server needs it to reach the same total.
            ...(item.pack_snapshot ? { pack_snapshot: {
                factor: item.pack_snapshot.factor, count: item.pack_snapshot.count, price: item.pack_snapshot.price, label: item.pack_snapshot.label,
            } } : {}),
        })),
        payments: data.payments.map((payment) => ({
            payment_method_id: payment.payment_method_id, amount: payment.amount, payment_date: payment.payment_date,
        })),
    });
}

export async function saveOfflineCashSale(db, context, generation, uuid, draft) {
    const scope = offlineScopeKey(context);
    const payload = salePayloadSnapshot(draft);
    const createdAt = new Date().toISOString();

    return db.transaction('rw', ...catalogTables(db), db.devices, db.customers, db.salesQueue, db.syncLogs, db.printProfiles, async () => {
        if (await db.salesQueue.get(uuid)) throw new Error('This bill is already saved locally.');
        if (await db.salesQueue.where('[scope+status]').equals([scope, 'pending_verification']).first()) {
            throw new Error('An online checkout for this counter is pending verification.');
        }
        const catalog = await db.settings.get(scope);
        const device = await db.devices.get(scope);
        if (!device || !catalog || catalog.generation !== generation) {
            throw new Error('The catalog changed. Reopen offline checkout and check the cart.');
        }
        if (catalogExpired(catalog)) throw new Error('Refresh the catalog online before saving another offline bill.');
        if (Number(payload.branch_id) !== context.branch_id || Number(payload.warehouse_id) !== context.warehouse_id) {
            throw new Error('The bill belongs to a different counter.');
        }
        const [payment] = payload.payments;
        const cash = catalog.settings.payment_methods.find((method) => method.type === 'cash' && Number(method.id) === Number(payment?.payment_method_id));
        if (payload.status !== 'approved' || payload.sale_type !== 'cash'
            || payload.payments.length > 1 || (payment && !cash)) {
            throw new Error('Offline checkout requires a cash payment.');
        }
        const customer = payload.customer_id ? await db.customers.get([scope, generation, Number(payload.customer_id)]) : null;
        if (payload.customer_id && !customer) throw new Error('This customer is unavailable in the downloaded catalog.');
        const quantities = new Map();
        const printItems = [];
        for (const [index, item] of payload.items.entries()) {
            const [productId, variantId] = itemKey(item.product_id, item.product_variant_id);
            const product = await db.products.get([scope, generation, productId]);
            if (!product || unsupportedOfflineInventory(product, item.batch_id)) {
                throw new Error(`${item.product || 'This item'} requires online inventory validation.`);
            }
            const variants = await db.variants.where('[scope+generation+product_id]').equals([scope, generation, productId]).toArray();
            const variant = variants.find((entry) => entry.id === variantId);
            if ((variants.length || variantId) && !variant) throw new Error('Select a downloaded variant.');
            printItems.push({
                variant_sku: variant?.sku, barcode: draft.items[index].barcode || variant?.barcode || product.barcode,
            });
            const quantity = number(item.quantity);
            const free = number(item.free_quantity);
            if (quantity <= 0 || free < 0 || [quantity, free].some((value) => !Number.isFinite(value) || Math.abs(value - milli(value) / 1000) > 1e-8)
                || (!allowsFraction({ ...product, sale_packs: !customer?.price_type || customer.price_type === 'retail' ? product.sale_packs : [] }) && (!Number.isInteger(quantity) || !Number.isInteger(free)))) {
                throw new Error(`Enter a valid quantity for ${product.name}.`);
            }
            if ([item.selling_rate, item.mrp, item.discount_value, item.gst_rate, item.cess_rate].some((value) => !Number.isFinite(number(value)) || number(value) < 0)
                || number(item.gst_rate) > 100 || number(item.cess_rate) > 100
                // A fixed pack is compared with its own MRP, anything else with the unit MRP.
                || (item.pack_snapshot
                    ? number(item.mrp) > 0 && number(item.pack_snapshot.price) > number(item.mrp)
                    : number(item.mrp || product.mrp) > 0 && number(item.selling_rate) > number(item.mrp || product.mrp))) {
                throw new Error(`Check the rate, MRP, discount, and tax for ${product.name}.`);
            }
            item.tax_inclusive = product.tax_inclusive;
            const key = `${productId}:${variantId}`;
            const quantityMilli = milli(quantity) + milli(free);
            const existing = quantities.get(key);
            quantities.set(key, { product, variantId, quantityMilli: (existing?.quantityMilli || 0) + quantityMilli });
        }
        if (!payload.items.length || !payload.invoice_date) throw new Error('A bill requires a date and at least one item.');
        const totals = calculateOfflineSale(payload);
        const received = Number(payment?.amount ?? 0);
        if (!Number.isFinite(received) || received < totals.grand_total || (totals.grand_total === 0 && received !== 0)
            || Math.abs(received - Math.round(received * 100) / 100) > 1e-8) {
            throw new Error('Enter sufficient cash received for this bill.');
        }
        const adjustments = [];
        for (const { product, variantId, quantityMilli } of quantities.values()) {
            const available = await localStock(db, scope, generation, product.id, variantId, catalog.stockSyncThrough);
            if (available === null) continue;
            if (!product.allow_negative_stock && quantityMilli > milli(available)) {
                throw new Error(`${product.name} has only ${Math.max(0, available)} available at this counter.`);
            }
            adjustments.push({
                scope, inventory_scope: inventoryScope(scope), transaction_uuid: uuid,
                product_id: product.id, variant_id: variantId, quantity_milli: quantityMilli,
            });
        }
        const sequence = Number(device.sale_sequence || 0) + 1;
        if (!await db.printProfiles.get([scope, generation])) {
            // Preserve the shared profile once per counter and generation.
            const profile = catalog.settings.print_profile || {
                default_print_format: catalog.settings.default_print_format,
                thermal_paper_width: catalog.settings.thermal_paper_width,
                auto_print_after_payment: catalog.settings.auto_print_after_payment,
            };
            await db.printProfiles.add({ scope, generation, profile });
        }
        const bill = {
            ...context, scope, transaction_uuid: uuid,
            temporary_reference: `OFF-${device.device_uuid.replaceAll('-', '').toUpperCase()}-${String(sequence).padStart(6, '0')}`,
            created_at: createdAt, device_uuid: device.device_uuid, status: 'pending',
            server_invoice_id: null, server_invoice_number: null,
            customer: customer ? {
                id: customer.id, customer_name: customer.customer_name, gstin: customer.gstin,
            } : { id: null, customer_name: 'Walk-in Customer', gstin: null },
            business: catalog.settings.business, branch: catalog.settings.branch, warehouse: catalog.settings.warehouse,
            print_generation: generation,
            print_items: printItems,
            print_time_zone: Intl.DateTimeFormat().resolvedOptions().timeZone,
            payment_method: cash?.name || 'No payment due', payload, totals,
        };
        await db.salesQueue.add(bill);
        await db.stockAdjustments.bulkAdd(adjustments);
        await db.devices.update(scope, { sale_sequence: sequence });
        await db.syncLogs.add({ scope, event: 'offline_sale_saved', transaction_uuid: uuid, created_at: createdAt });
        return bill;
    });
}

export async function offlineBillForPrint(db, context, uuid) {
    const scope = offlineScopeKey(context);
    return db.transaction('r', db.salesQueue, db.printProfiles, async () => {
        const bill = await db.salesQueue.get(uuid);
        if (bill?.scope !== scope || !bill.temporary_reference || !bill.totals?.items?.length) {
            throw new Error('The saved offline bill is unavailable for this counter.');
        }
        const saved = bill.print_generation && await db.printProfiles.get([scope, bill.print_generation]);
        return { bill, profile: saved?.profile || null };
    });
}

export async function pendingBills(db, context) {
    const scope = offlineScopeKey(context);
    return db.salesQueue.where('[scope+created_at]').between([scope, ''], [scope, '\uffff'], true, true)
        .reverse().filter((bill) => !['online_confirmed', 'online_rejected'].includes(bill.status)).toArray();
}

export async function beginOnlineAttempt(db, context, uuid, total, bill) {
    const scope = offlineScopeKey(context);
    return db.transaction('rw', db.salesQueue, async () => {
        if (await db.salesQueue.where('[scope+status]').equals([scope, 'pending_verification']).first()) {
            throw new Error('This counter has a checkout pending verification. Review it before completing another sale.');
        }
        await db.salesQueue.add({
            ...context, scope, transaction_uuid: uuid, status: 'pending_verification',
            created_at: new Date().toISOString(), totals: { grand_total: total },
            expected_payments: (bill.payments ?? []).map(({ payment_method_id, amount }) => ({ payment_method_id, amount })),
            checkout_snapshot: {
                invoice_date: bill.invoice_date,
                invoice_type: bill.invoice_type,
                existing_sale_id: bill.id || null,
                customer_id: bill.customer_id,
                tax_type: bill.tax_type,
                items: bill.items.map((item) => ({
                    product_id: item.product_id, product: item.product, product_variant_id: item.product_variant_id,
                    quantity: item.quantity, free_quantity: item.free_quantity, selling_rate: item.selling_rate,
                    discount_type: item.discount_type, discount_value: item.discount_value,
                    gst_rate: item.gst_rate, cess_rate: item.cess_rate,
                })),
            },
        });
    });
}

export function resolveOnlineAttempt(db, uuid, status, sale = null) {
    return db.transaction('rw', db.salesQueue, async () => {
        if ((await db.salesQueue.get(uuid))?.status !== 'pending_verification') return;
        await db.salesQueue.update(uuid, {
            status, server_invoice_id: sale?.id ?? null, server_invoice_number: sale?.invoice_number ?? null,
        });
    });
}
