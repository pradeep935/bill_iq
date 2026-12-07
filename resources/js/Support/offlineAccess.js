const key = (base) => `billiq-offline-access:${base}`;

export function revokeOfflineAccess(base, operatorId, matching = true) {
    try {
        const entry = JSON.parse(localStorage.getItem(key(base)));
        if (entry && (Number(entry.operator_id) === Number(operatorId)) === matching) localStorage.removeItem(key(base));
    } catch {
        // Online POS remains usable when browser storage is blocked.
    }
}

async function verifier(passphrase, salt) {
    const material = await crypto.subtle.importKey('raw', new TextEncoder().encode(passphrase), 'PBKDF2', false, ['deriveBits']);
    const bits = await crypto.subtle.deriveBits({
        name: 'PBKDF2', hash: 'SHA-256', salt: new Uint8Array(salt), iterations: 600000,
    }, material, 256);
    return Array.from(new Uint8Array(bits)).join(',');
}

export async function enrollOfflineAccess(base, scope, passphrase, stillAuthorized) {
    if (passphrase.length < 8) throw new Error('Use an offline passphrase of at least 8 characters.');
    const salt = Array.from(crypto.getRandomValues(new Uint8Array(16)));
    const hash = await verifier(passphrase, salt);
    if (!stillAuthorized()) throw new Error('The POS session changed. Reload POS.');
    localStorage.setItem(key(base), JSON.stringify({ ...scope, salt, verifier: hash }));
}

export function hasOfflineAccess(base) {
    return Boolean(localStorage.getItem(key(base)));
}

export async function unlockOfflineAccess(base, passphrase) {
    const raw = localStorage.getItem(key(base));
    const entry = JSON.parse(raw);
    if (!entry || !passphrase || await verifier(passphrase, entry.salt) !== entry.verifier
        || raw !== localStorage.getItem(key(base))) {
        throw new Error('Offline access could not be unlocked.');
    }
    const { operator_id, business_id, branch_id, warehouse_id } = entry;
    return { operator_id, business_id, branch_id, warehouse_id };
}
