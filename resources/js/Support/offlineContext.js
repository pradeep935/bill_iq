const scopeFields = ['operator_id', 'business_id', 'branch_id', 'warehouse_id'];

export function offlineScope(operatorId, businessId, branchId, warehouseId) {
    const values = [operatorId, businessId, branchId, warehouseId].map(Number);
    if (values.some((value) => !Number.isSafeInteger(value) || value < 1)) return null;
    return Object.fromEntries(scopeFields.map((field, index) => [field, values[index]]));
}

export function offlineScopeKey(scope) {
    return scopeFields.map((field) => scope[field]).join(':');
}

export function offlineBasePath(endpoint) {
    return new URL(endpoint, window.location.origin).pathname.replace(/\/app\/sales\/pos\/offline-catalog$/, '') || '/';
}
