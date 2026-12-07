import Dexie from 'dexie';

export function createOfflineDatabase(basePath) {
    const db = new Dexie(`billiq-pos:${basePath}`);
    // Keep existing queue and log stores in subsequent versions. Migrate queued records in place.
    db.version(1).stores({
        products: '[scope+generation+id], [scope+generation], *barcodeKeys',
        variants: '[scope+generation+id], [scope+generation], [scope+generation+product_id]',
        customers: '[scope+generation+id], [scope+generation]',
        settings: 'scope',
        stockSnapshots: '[scope+generation+product_id+variant_id], [scope+generation]',
        salesQueue: '&transaction_uuid, [scope+status], [scope+created_at]',
        syncLogs: '++id, [scope+event+created_at], transaction_uuid',
        devices: 'scope, &device_uuid',
    });
    db.version(2).stores({
        salesQueue: '&transaction_uuid, [scope+status], [scope+created_at], &temporary_reference',
        stockAdjustments: '[transaction_uuid+product_id+variant_id], [inventory_scope+product_id+variant_id]',
    });
    db.version(3).stores({
        printProfiles: '[scope+generation]',
    });
    return db;
}
