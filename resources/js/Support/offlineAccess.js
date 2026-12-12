const key = (base) => `billiq-offline-access:${base}`;

export function revokeOfflineAccess(base, operatorId, matching = true) {
    try {
        const entry = JSON.parse(localStorage.getItem(key(base)));
        if (entry && (Number(entry.operator_id) === Number(operatorId)) === matching) localStorage.removeItem(key(base));
    } catch {
        // Online POS remains usable when browser storage is blocked.
    }
}

// A counter that was set up online may reopen without the server. Logging out removes it again.
export async function enrollOfflineAccess(base, scope, stillAuthorized) {
    if (!stillAuthorized()) throw new Error('The POS session changed. Reload POS.');
    localStorage.setItem(key(base), JSON.stringify({ ...scope }));
}

export function hasOfflineAccess(base) {
    try {
        const entry = JSON.parse(localStorage.getItem(key(base)));
        // An entry from the old PIN version is not enough: it is replaced the next time POS opens online.
        return Boolean(entry && !entry.verifier);
    } catch {
        return false;
    }
}

export async function unlockOfflineAccess(base) {
    if (!hasOfflineAccess(base)) throw new Error('Offline access could not be unlocked.');
    const { operator_id, business_id, branch_id, warehouse_id } = JSON.parse(localStorage.getItem(key(base)));
    return { operator_id, business_id, branch_id, warehouse_id };
}
