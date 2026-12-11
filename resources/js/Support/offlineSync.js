import { offlineScopeKey } from './offlineContext.js';
import { revokeOfflineAuthorization } from './offlineStorage.js';

const retryDelay = (attempt) => Math.min(300000, 5000 * 2 ** Math.min(attempt || 0, 6));
const conflicts = new Set([
    'stock_conflict', 'product_unavailable', 'customer_unavailable', 'product_changed', 'scope_changed',
    'device_unauthorized', 'registration_required', 'tracking_unsupported', 'tax_conflict', 'total_mismatch',
    'payment_unavailable', 'duplicate_payload',
]);

async function request(url, options = {}) {
    const response = await fetch(url, {
        credentials: 'same-origin', redirect: 'error', cache: 'no-store',
        signal: AbortSignal.timeout(15000), ...options,
        headers: { Accept: 'application/json', ...options.headers },
    });
    const result = await response.json().catch(() => null);
    if (!response.ok) {
        const error = new Error(result?.message || `Synchronization server returned HTTP ${response.status}.`);
        error.status = response.status;
        error.reason = result?.reason;
        error.details = result?.details;
        error.verifiedAt = result?.verified_at;
        throw error;
    }
    if (!result) throw new Error('The server response could not be verified.');
    return result;
}

async function credentials(db, scope, requiredUuid) {
    return db.transaction('rw', db.devices, async () => {
        let device = await db.devices.get(scope);
        if (requiredUuid && device?.device_uuid !== requiredUuid) {
            const error = new Error('The original device identity for this bill is missing.');
            error.reason = 'device_unauthorized';
            throw error;
        }
        device ??= { scope, device_uuid: crypto.randomUUID(), created_at: new Date().toISOString() };
        if (!device.sync_secret) {
            device.sync_secret = Array.from(crypto.getRandomValues(new Uint8Array(32)),
                (byte) => byte.toString(16).padStart(2, '0')).join('');
            await db.devices.put(device);
        }
        return device;
    });
}

async function deviceSession(db, endpoint, context, { token, original, register }) {
    const scope = offlineScopeKey(context);
    const device = await credentials(db, scope, original);
    const send = (body) => request(endpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
        body: JSON.stringify({ ...context, device_uuid: device.device_uuid, device_secret: device.sync_secret, ...body }),
    });
    if (!device.sync_registered && register) {
        await send({ action: 'register' });
        await db.devices.update(scope, { sync_registered: true });
    }
    return { device, send };
}

export async function authorizeRecoveryDevice(db, endpoint, context, sources = [], active = () => true) {
    if (!navigator.onLine || !active()) throw new Error('Sign in online to the authorized counter.');
    const { token } = await request(`${endpoint}?${new URLSearchParams(context)}`);
    if (!token || !active()) throw new Error('Sign in online to the authorized counter.');
    try {
        const { device, send } = await deviceSession(db, endpoint, context, { token, register: true });
        for (const source of new Set([device.device_uuid, ...sources])) {
            if (!active()) throw new Error('The counter changed. No bills were imported.');
            const result = await send({ action: 'recovery-check', recovery_source_uuid: source });
            if (!result.authorized || result.device_uuid !== device.device_uuid || result.source_uuid !== source) {
                throw new Error('The replacement device could not be verified.');
            }
        }
        return device.device_uuid;
    } catch (error) {
        if (['pilot_ineligible', 'device_unauthorized'].includes(error.reason)) await revokeOfflineAuthorization(db, context);
        throw error;
    }
}

async function outcome(db, bill, status, fields = {}) {
    await db.transaction('rw', db.salesQueue, db.syncLogs, db.stockAdjustments, async () => {
        const current = await db.salesQueue.get(bill.transaction_uuid);
        if (!current || ['synced', 'online_confirmed', 'online_rejected'].includes(current.status)) return;
        const createdAt = new Date().toISOString();
        const logId = await db.syncLogs.add({
            scope: bill.scope, transaction_uuid: bill.transaction_uuid, created_at: createdAt,
            event: status === 'synced' ? 'sales_synchronized' : `sales_${status}`,
            reason: fields.sync_reason, details: fields.sync_details, action: fields.sync_action,
        });
        if (status === 'synced' && bill.temporary_reference) {
            for (const item of bill.payload.items) {
                await db.stockAdjustments.update([bill.transaction_uuid, Number(item.product_id), Number(item.product_variant_id || 0)], {
                    synced_log_id: logId,
                });
            }
        }
        await db.salesQueue.update(bill.transaction_uuid, {
            ...fields, status, last_sync_at: createdAt,
            ...(status === 'synced' ? {
                synced_at: createdAt, last_verified_at: createdAt, next_retry_at: null,
                sync_error: null, sync_reason: null, sync_details: null, requires_verification: false,
            } : {}),
        });
    });
}

async function markSynced(db, bill, result, verified = false) {
    if (result.state !== 'synced' || result.transaction_uuid !== bill.transaction_uuid
        || !Number.isSafeInteger(result.sale_id) || result.sale_id < 1 || !result.invoice_number
        || (bill.temporary_reference && result.temporary_reference !== bill.temporary_reference)) {
        throw new Error('The server returned an incomplete or mismatched invoice mapping.');
    }
    await outcome(db, bill, 'synced', {
        server_invoice_id: result.sale_id, server_invoice_number: result.invoice_number,
        recorded_payments: result.recorded_payments ?? null,
        ...(verified && bill.recovery_archive_id ? { recovery_already_synchronized: true } : {}),
    });
}

async function syncCounter(db, endpoint, context, { manual, onlyUuid, active, changed }) {
    const scope = offlineScopeKey(context);
    const bills = await db.salesQueue.where('[scope+created_at]').between([scope, ''], [scope, '\uffff'], true, true).toArray();
    const candidates = bills.filter((bill) => {
        if (onlyUuid && onlyUuid !== bill.transaction_uuid) return false;
        if (['synced', 'online_confirmed', 'online_rejected'].includes(bill.status)) return false;
        if (manual) return true;
        return !['conflict', 'failed'].includes(bill.status) && (bill.next_retry_at ?? 0) <= Date.now();
    });
    if (!candidates.length || !active()) return;

    let token;
    for (const bill of candidates) {
        if (!active() || !navigator.onLine) break;
        const online = !bill.temporary_reference;
        const manualRetry = Boolean(manual && ['conflict', 'failed', 'verification_required', 'syncing'].includes(bill.status));
        const action = manualRetry ? 'manual_retry' : 'submit';
        const count = (bill.sync_attempts ?? 0) + 1;
        let dispatched = false;
        let verifying = online || bill.requires_verification || ['syncing', 'verification_required'].includes(bill.status);
        const submission = online ? {} : {
            temporary_reference: bill.temporary_reference, created_at: bill.created_at,
            grand_total: bill.totals.grand_total, payload: bill.payload,
        };
        if (bill.recovery_source_uuid) submission.recovery_source_uuid = bill.recovery_source_uuid;
        try {
            token ??= (await request(`${endpoint}?${new URLSearchParams(context)}`)).token;
            if (!token) throw new Error('Sign in online before synchronizing this counter.');
            const { send } = await deviceSession(db, endpoint, context, { token,
                original: bill.recovery_source_uuid ? undefined : bill.device_uuid, register: true });
            if (!active()) break;
            if (verifying) {
                const result = await send({ ...submission, action: 'verify', source: online ? 'online' : 'offline', transaction_uuid: bill.transaction_uuid });
                if (result.state === 'synced') {
                    await markSynced(db, bill, result, true);
                    continue;
                }
                if (result.state !== 'unknown' || result.transaction_uuid !== bill.transaction_uuid) {
                    throw new Error('The server could not verify the saved transaction UUID.');
                }
                if (online || result.reconciliation !== 'not_found' || !manual || onlyUuid !== bill.transaction_uuid
                    || bill.reconciliation !== 'not_found') {
                    const resultState = result.reconciliation === 'not_found' ? 'not_found' : 'manual_review';
                    await outcome(db, bill, online ? 'pending_verification' : 'verification_required', {
                        reconciliation: resultState,
                        sync_error: resultState === 'not_found'
                            ? 'No matching server invoice was found. Reconcile the original payment and reference before any retry.'
                            : 'Manual review required. Keep the original reference and compare invoice, payment, and cash records.',
                        sync_attempts: count, next_retry_at: Date.now() + retryDelay(count), last_verified_at: new Date().toISOString(),
                    });
                    continue;
                }
                verifying = false;
            }
            if (!active()) break;
            await outcome(db, bill, 'syncing', { sync_attempts: count, sync_action: action });
            await changed();
            if (!active()) break;
            dispatched = true;
            const result = await send({ ...submission, action: 'submit', transaction_uuid: bill.transaction_uuid, manual_retry: manualRetry });
            await markSynced(db, bill, result);
        } catch (error) {
            if (['pilot_ineligible', 'device_unauthorized'].includes(error.reason)) {
                await revokeOfflineAuthorization(db, context);
            }
            const transient = !error.status || error.status === 408 || error.status === 429 || error.status >= 500;
            const authorization = [401, 419].includes(error.status);
            const conflict = conflicts.has(error.reason) || error.status === 403 || error.status === 409;
            // An interrupted verification cannot clear uncertainty from an earlier request.
            const requiresVerification = verifying || (dispatched && transient);
            const status = online ? 'pending_verification' : (conflict ? 'conflict'
                : (!transient && !authorization ? 'failed' : (requiresVerification ? 'verification_required' : 'pending')));
            await outcome(db, bill, status, {
                requires_verification: requiresVerification,
                ...(dispatched && transient ? { reconciliation: null } : {}),
                sync_action: action,
                ...(error.verifiedAt ? { last_verified_at: error.verifiedAt, sync_details: error.details || null } : {}),
                sync_attempts: count, sync_reason: error.reason || (authorization ? 'session_required' : (transient ? 'network_or_server' : 'validation')),
                sync_error: authorization ? 'Sign in online to synchronize this counter.'
                    : (error.status || error.reason ? error.message : 'The server could not be reached or did not confirm the result.'),
                next_retry_at: Date.now() + retryDelay(count),
            });
        } finally {
            await changed();
        }
    }
}

export function syncOfflineCounter(db, endpoint, context, options) {
    const run = () => syncCounter(db, endpoint, context, options);
    // Locks across POS tabs where available; the server UUID constraint is the
    // final guard even when a browser cannot provide a lock.
    return navigator.locks?.request(`${endpoint}:${offlineScopeKey(context)}`, { ifAvailable: true },
        (lock) => lock && run()) ?? run();
}
