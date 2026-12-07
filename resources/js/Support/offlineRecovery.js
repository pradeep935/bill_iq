import { offlineScope, offlineScopeKey } from './offlineContext.js';

const format = 'BillIQ Offline POS Recovery';
const version = 1;
const schema = 3;
const byteLimit = 32 * 1024 * 1024;
const billLimit = 2000;
const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
const encoder = new TextEncoder();
const decoder = new TextDecoder('utf-8', { fatal: true });
const minimumFields = ['operator_id', 'business_id', 'branch_id', 'warehouse_id'];
const billFields = [...minimumFields, 'scope', 'transaction_uuid', 'temporary_reference', 'created_at', 'device_uuid',
    'status', 'customer', 'business', 'branch', 'warehouse', 'print_generation', 'print_items', 'print_time_zone',
    'payment_method', 'payload', 'totals', 'expected_payments', 'checkout_snapshot', 'recovery_source_uuid'];
const transient = new Set(['status', 'recovery_source_uuid']);
const finalStatuses = new Set(['synced', 'online_confirmed', 'online_rejected']);
const offlineStatuses = new Set(['pending', 'syncing', 'verification_required', 'conflict', 'failed']);
const pick = (value, fields) => Object.fromEntries(fields.filter((key) => Object.hasOwn(value, key)).map((key) => [key, value[key]]));
const stable = (value) => JSON.stringify(value, (_, item) => item && typeof item === 'object' && !Array.isArray(item)
    ? Object.fromEntries(Object.keys(item).sort().map((key) => [key, item[key]])) : item);
const immutable = (bill) => stable(pick(bill, billFields.filter((key) => !transient.has(key))));
const b64 = (bytes) => Array.from({ length: Math.ceil(bytes.length / 8192) }, (_, index) =>
    String.fromCharCode(...bytes.subarray(index * 8192, (index + 1) * 8192))).join('');
const encode = (bytes) => btoa(b64(bytes));
const decode = (text) => Uint8Array.from(atob(text), (byte) => byte.charCodeAt(0));
const metadata = (archive) => ({ format: archive.format, version: archive.version, cipher: archive.cipher, iv: archive.iv });
const scopeOf = (row) => offlineScope(...minimumFields.map((key) => row[key]));

async function deductionsFor(db, transactionUuid) {
    const rows = await db.stockAdjustments.where('[transaction_uuid+product_id+variant_id]')
        .between([transactionUuid, 0, 0], [transactionUuid, Infinity, Infinity], true, true).toArray();
    return rows.map((item) => pick(item, ['scope', 'inventory_scope', 'transaction_uuid', 'product_id', 'variant_id', 'quantity_milli']));
}

function assertSafeFields(value) {
    if (value === null || typeof value !== 'object') return;
    for (const [key, entry] of Object.entries(value)) {
        if (/secret|credential|password|csrf|token|^__proto__$|^constructor$|^prototype$/i.test(key)) {
            throw new Error('Recovery data contains a prohibited field.');
        }
        assertSafeFields(entry);
    }
}

function keyFrom(text) {
    if (typeof text !== 'string' || !/^[0-9a-f]{64}$/i.test(text.trim())) {
        throw new Error('Enter the 64-character recovery key from the approved vault.');
    }
    return crypto.subtle.importKey('raw', Uint8Array.from(text.trim().match(/../g), (part) => parseInt(part, 16)),
        'AES-GCM', false, ['encrypt', 'decrypt']);
}

export function generateRecoveryKey() {
    return Array.from(crypto.getRandomValues(new Uint8Array(32)), (byte) => byte.toString(16).padStart(2, '0')).join('');
}

function validate(data, context) {
    const scope = offlineScopeKey(context);
    if (data?.schema !== schema || !data.context || !scopeOf(data.context) || offlineScopeKey(scopeOf(data.context)) !== scope
        || !uuid.test(data.archive_id) || !Number.isFinite(Date.parse(data.created_at))
        || !Array.isArray(data.entries) || !data.entries.length || data.entries.length > billLimit
        || !Array.isArray(data.profiles)) {
        throw new Error('This recovery archive has an unsupported schema or belongs to another counter.');
    }
    assertSafeFields(data);
    const ids = new Set();
    const refs = new Set();
    const generations = new Set();
    for (const row of data.profiles) {
        if (row?.scope !== scope || !uuid.test(row.generation) || !row.profile || generations.has(row.generation)) {
            throw new Error('The archive contains an invalid or duplicate print profile.');
        }
        generations.add(row.generation);
    }
    for (const { bill, source_uuid: source, adjustments, logs } of data.entries) {
        if (!bill || !scopeOf(bill) || offlineScopeKey(scopeOf(bill)) !== scope || bill.scope !== scope
            || !uuid.test(bill.transaction_uuid) || ids.has(bill.transaction_uuid) || (source !== null && !uuid.test(source))
            || !Number.isFinite(Date.parse(bill.created_at)) || !Number.isFinite(bill.totals?.grand_total)
            || bill.totals.grand_total < 0 || !Array.isArray(adjustments) || !Array.isArray(logs)) {
            throw new Error('The archive contains an invalid or duplicate transaction UUID.');
        }
        ids.add(bill.transaction_uuid);
        if (bill.temporary_reference) {
            const prefix = source && 'OFF-' + source.replaceAll('-', '').toUpperCase() + '-';
            if (!prefix || bill.device_uuid !== source || !bill.temporary_reference.startsWith(prefix)
                || !/^[0-9]{6,26}$/.test(bill.temporary_reference.slice(prefix.length)) || refs.has(bill.temporary_reference)
                || !offlineStatuses.has(bill.status) || !bill.payload?.items?.length || !Array.isArray(bill.payload.payments)
                || bill.payload.sale_type !== 'cash' || bill.payload.status !== 'approved'
                || Number(bill.payload.branch_id) !== context.branch_id || Number(bill.payload.warehouse_id) !== context.warehouse_id
                || (bill.print_generation && !generations.has(bill.print_generation))) {
                throw new Error('The archive contains an invalid or duplicate offline bill reference.');
            }
            refs.add(bill.temporary_reference);
        } else if (bill.status !== 'pending_verification' || adjustments.length) {
            throw new Error('The archive contains an invalid online attempt.');
        }
        const adjustmentKeys = new Set();
        for (const row of adjustments) {
            const key = [row.product_id, row.variant_id].join(':');
            const items = bill.payload?.items.filter((item) => Number(item.product_id) === row.product_id
                && Number(item.product_variant_id || 0) === row.variant_id);
            const quantity = items?.reduce((sum, item) => sum + Math.round(Number(item.quantity) * 1000)
                + Math.round(Number(item.free_quantity || 0) * 1000), 0);
            if (row.scope !== scope || row.inventory_scope !== scope.slice(scope.indexOf(':') + 1)
                || row.transaction_uuid !== bill.transaction_uuid || row.quantity_milli !== quantity
                || !Number.isSafeInteger(quantity) || quantity <= 0 || adjustmentKeys.has(key)) {
                throw new Error('The archive contains an invalid stock deduction.');
            }
            adjustmentKeys.add(key);
        }
        const logIds = new Set();
        for (const log of logs) {
            if (log.scope !== scope || log.transaction_uuid !== bill.transaction_uuid || typeof log.event !== 'string'
                || !Number.isFinite(Date.parse(log.created_at)) || !Number.isSafeInteger(log.id) || logIds.has(log.id)) {
                throw new Error('The archive contains an invalid audit event.');
            }
            logIds.add(log.id);
        }
    }
    return data;
}

export async function exportPendingBills(db, context, keyText) {
    const key = await keyFrom(keyText);
    const scope = offlineScopeKey(context);
    const captured = await db.transaction('r', db.salesQueue, db.stockAdjustments, db.syncLogs, db.printProfiles, db.devices, async () => {
        const device = await db.devices.get(scope);
        const keys = [];
        const entries = [];
        const bills = await db.salesQueue.where('[scope+created_at]').between([scope, ''], [scope, '\uffff'], true, true).toArray();
        for (const row of bills) {
            if (finalStatuses.has(row.status)) continue;
            const bill = pick(row, billFields);
            if (bill.print_generation) keys.push(bill.print_generation);
            const adjustments = await deductionsFor(db, bill.transaction_uuid);
            const logs = (await db.syncLogs.where('transaction_uuid').equals(bill.transaction_uuid).toArray())
                .map((item) => pick(item, ['id', 'scope', 'transaction_uuid', 'created_at', 'event', 'reason', 'details', 'action',
                    'origin_log_id', 'origin_archive_id']));
            entries.push({ bill, source_uuid: row.recovery_source_uuid || row.device_uuid || device?.device_uuid || null, adjustments, logs });
        }
        if (!entries.length) throw new Error('There are no pending bills to back up.');
        const profiles = await db.printProfiles.bulkGet([...new Set(keys)].map((generation) => [scope, generation]));
        return { entries, profiles };
    });
    const data = JSON.parse(JSON.stringify({ ...captured, schema, context, archive_id: crypto.randomUUID(), created_at: new Date().toISOString() }));
    validate(data, context);
    const plain = encoder.encode(JSON.stringify(data));
    if (plain.byteLength > byteLimit) throw new Error('This recovery archive exceeds the size limit.');
    const iv = crypto.getRandomValues(new Uint8Array(12));
    const envelope = { format, version, cipher: 'AES-256-GCM', iv: encode(iv) };
    const ciphertext = await crypto.subtle.encrypt({ name: 'AES-GCM', iv, additionalData: encoder.encode(JSON.stringify(envelope)) }, key, plain);
    return JSON.stringify({ ...envelope, ciphertext: encode(new Uint8Array(ciphertext)) });
}

export async function openRecoveryArchive(text, context, keyText) {
    const key = await keyFrom(keyText);
    try {
        if (text.length > byteLimit * 1.4) throw new Error();
        const envelope = JSON.parse(text);
        if (envelope.format !== format || envelope.version !== version || envelope.cipher !== 'AES-256-GCM'
            || decode(envelope.iv).length !== 12) throw new Error();
        const raw = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: decode(envelope.iv),
            additionalData: encoder.encode(JSON.stringify(metadata(envelope))) }, key, decode(envelope.ciphertext));
        if (raw.byteLength > byteLimit) throw new Error();
        return validate(JSON.parse(decoder.decode(raw)), context);
    } catch {
        throw new Error('The key is incorrect or the archive is damaged, unsupported, or for another counter.');
    }
}

export async function restorePendingBills(db, context, data, authorize, active = () => true) {
    validate(data, context);
    const scope = offlineScopeKey(context);
    const sources = [...new Set(data.entries.map((entry) => entry.source_uuid).filter(Boolean))];
    const target = await authorize(sources);
    if (!uuid.test(target) || !active()) throw new Error('Stay signed in to the authorized replacement counter.');
    return db.transaction('rw', db.devices, db.settings, db.salesQueue, db.stockAdjustments, db.syncLogs, db.printProfiles, async () => {
        if (!active() || (await db.devices.get(scope))?.device_uuid !== target) {
            throw new Error('The replacement device or counter changed. No bills were imported.');
        }
        let restored = 0;
        let existing = 0;
        for (const { bill, source_uuid: source, adjustments, logs } of data.entries) {
            const previous = await db.salesQueue.get(bill.transaction_uuid);
            if (previous) {
                if (immutable(previous) !== immutable(bill)) throw new Error('A different bill already uses this UUID. Supervisor review required.');
                const saved = await deductionsFor(db, bill.transaction_uuid);
                if (stable(saved) !== stable(adjustments)) throw new Error('The existing bill has different stock deductions. Supervisor review required.');
                existing++;
                continue;
            }
            if (bill.temporary_reference && await db.salesQueue.where('temporary_reference').equals(bill.temporary_reference).first()) {
                throw new Error('A different bill already uses this OFF reference. Supervisor review required.');
            }
            const profile = data.profiles.find((entry) => entry.generation === bill.print_generation);
            if (profile) {
                const saved = await db.printProfiles.get([scope, profile.generation]);
                if (saved && stable(saved) !== stable(profile)) throw new Error('A print profile differs. Supervisor review required.');
                if (!saved) await db.printProfiles.add(profile);
            }
            const { status, ...record } = bill;
            await db.salesQueue.add({ ...record, recovery_source_uuid: source, recovery_archive_id: data.archive_id,
                status: bill.temporary_reference ? 'verification_required' : 'pending_verification', requires_verification: true,
                sync_error: 'Restored. Verify the original transaction before posting or reconciling payments.' });
            await db.stockAdjustments.bulkAdd(adjustments);
            await db.syncLogs.bulkAdd(logs.map(({ id, ...log }) => ({
                ...log, origin_log_id: log.origin_log_id ?? id, origin_archive_id: log.origin_archive_id ?? data.archive_id,
            })));
            await db.syncLogs.add({ scope, transaction_uuid: bill.transaction_uuid,
                event: 'offline_recovery_restored', reason: status, details: { archive_id: data.archive_id, source_uuid: source, target_uuid: target },
                created_at: new Date().toISOString() });
            restored++;
        }
        if (restored) {
            // Recovery never grants authority for new offline checkout.
            await db.settings.update(scope, { 'settings.offline_authorized_until': null });
        }
        if (!active()) throw new Error('The counter changed. No bills were imported.');
        return { restored, existing };
    });
}
