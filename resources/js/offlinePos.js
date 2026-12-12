import { createApp } from 'vue';
import Pos from './Pages/Pos.vue';
import { hasOfflineAccess, unlockOfflineAccess } from './Support/offlineAccess.js';
import { createOfflineDatabase } from './Support/offlineDatabase.js';
import { offlineReferences } from './Support/offlineSales.js';

const base = window.location.pathname.replace(/\/(?:app\/sales\/pos|pos-offline\.html)$/, '') || '/';
const endpoint = `${base === '/' ? '' : base}/app/sales/pos/offline-catalog`;
const intro = document.getElementById('offline-intro');
const errorText = document.getElementById('offline-unlock-error');
document.getElementById('offline-retry').href = endpoint.replace('/offline-catalog', '');
window.addEventListener('storage', (event) => {
    if (event.key === `billiq-offline-access:${base}` || event.key === null) window.location.reload();
});

async function openCounter() {
    const db = createOfflineDatabase(base);
    try {
        const scope = await unlockOfflineAccess(base);
        const { record } = await offlineReferences(db, scope);
        const { settings } = record;
        if (settings.offline_checkout_version !== 1) throw new Error('Reconnect and refresh the offline catalog.');
        createApp(Pos, {
            context: { business: settings.business, branch: settings.branch, settings },
            offlineCatalogUrl: endpoint,
            offlineWorkspace: scope,
        }).mount('#offline-checkout');
        intro.hidden = true;
    } catch (error) {
        errorText.textContent = error.message;
    } finally {
        db.close();
    }
}

if (hasOfflineAccess(base)) {
    void openCounter();
} else {
    errorText.textContent = 'Open Bill IQ once with the internet on, so this device can work offline.';
}
