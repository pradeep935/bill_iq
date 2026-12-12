<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { createOfflineDatabase } from '../../Support/offlineDatabase.js';
import { offlineBasePath, offlineScope } from '../../Support/offlineContext.js';
import { catalogRequest, catalogStatus, downloadCatalog, revokeOfflineAuthorization } from '../../Support/offlineStorage.js';

const props = defineProps({
    endpoint: { type: String, required: true },
    operatorId: { type: Number, required: true },
    businessId: { type: Number, required: true },
    branchId: { type: Number, required: true },
    warehouseId: { type: Number, required: true },
    lastSynchronizedAt: { type: String, default: null },
});
const emit = defineEmits(['state']);

const db = createOfflineDatabase(offlineBasePath(props.endpoint));
const browserOnline = ref(navigator.onLine);
const api = ref('checking');
const storage = ref('checking');
const locked = ref(false);
const downloading = ref(false);
const downloadedAt = ref(null);
const expired = ref(false);
const synchronizedAt = ref(null);
const lastSync = computed(() => props.lastSynchronizedAt || synchronizedAt.value);
const errorMessage = ref('');
const context = computed(() => offlineScope(props.operatorId, props.businessId, props.branchId, props.warehouseId));
const connection = computed(() => {
    if (!browserOnline.value) return 'Offline';
    if (api.value === 'checking') return 'Checking API';
    return api.value === 'available' ? 'Online' : 'API unavailable';
});
const catalogLabel = computed(() => {
    if (downloading.value) return 'Downloading catalog';
    if (downloadedAt.value) return `Catalog downloaded ${new Date(downloadedAt.value).toLocaleString()}${expired.value ? ' · Refresh required' : ''}`;
    return 'Initial data not downloaded';
});
const localStorageLabel = computed(() => ({
    checking: 'Checking local storage',
    available: 'Local storage available',
    persistent: 'Persistent local storage granted',
    unavailable: 'Local storage unavailable',
})[storage.value]);

watch([connection, locked, downloadedAt], () => emit('state', {
    connection: connection.value, locked: locked.value, downloaded: Boolean(downloadedAt.value),
}), { immediate: true });

let probe;
let download;
let timer;
let sessionChannel;
let disposed = false;

async function probeApi() {
    probe?.abort();
    if (!browserOnline.value || locked.value || !context.value) return;
    const request = new AbortController();
    const scope = context.value;
    probe = request;
    try {
        const result = await catalogRequest(props.endpoint, {
            section: 'status', ...scope,
        }, request.signal);
        if (!request.signal.aborted) api.value = result.available === true ? 'available' : 'unavailable';
    } catch (error) {
        if (request.signal.aborted) return;
        api.value = 'unavailable';
        if (error.reason === 'pilot_ineligible') await revokeOfflineAuthorization(db, scope).catch(() => {});
        if ([401, 403, 404, 409].includes(error.status)) lockSession();
    }
}

function lockSession() {
    locked.value = true;
    download?.abort();
    probe?.abort();
    downloadedAt.value = null;
    synchronizedAt.value = null;
    errorMessage.value = 'Reload POS to verify your session.';
}

function connectivityChanged() {
    browserOnline.value = navigator.onLine;
    api.value = 'checking';
    if (!browserOnline.value) download?.abort();
    void probeApi();
}

async function showSavedStatus(scope) {
    if (!scope || locked.value) return;
    try {
        const status = await catalogStatus(db, scope);
        if (scope !== context.value || locked.value) return;
        downloadedAt.value = status.downloadedAt;
        expired.value = status.expired;
        synchronizedAt.value = status.synchronizedAt;
    } catch {
        if (!locked.value) storage.value = 'unavailable';
    }
}

async function saveCatalog() {
    const scope = context.value;
    if (!scope || locked.value || downloading.value || api.value !== 'available') return;
    const request = new AbortController();
    download = request;
    downloading.value = true;
    errorMessage.value = '';
    navigator.storage?.persist?.().then((granted) => {
        if (granted && storage.value === 'available') storage.value = 'persistent';
    }).catch(() => {});
    try {
        await downloadCatalog(db, props.endpoint, scope, request.signal);
        await showSavedStatus(scope);
    } catch (error) {
        if (error.reason === 'pilot_ineligible') await revokeOfflineAuthorization(db, scope).catch(() => {});
        if ([401, 403, 404, 409].includes(error.status)) lockSession();
        if (!request.signal.aborted) {
            errorMessage.value = 'Catalog download failed. Try again when the API is available.';
            void probeApi();
        }
    } finally {
        downloading.value = false;
        if (disposed) db.close();
    }
}

// The catalog downloads and refreshes by itself (nobody presses a button): on first use, when it expired, and
// when the data on this device is over six hours old. A failed try is repeated after ten minutes.
let lastAutoAt = 0;
function autoRefresh() {
    if (downloading.value || locked.value || api.value !== 'available' || !browserOnline.value) return;
    if (['checking', 'unavailable'].includes(storage.value)) return;
    if (Date.now() - lastAutoAt < 10 * 60 * 1000) return;
    const stale = downloadedAt.value && Date.now() - Date.parse(downloadedAt.value) > 6 * 3600 * 1000;
    if (downloadedAt.value && !expired.value && !stale) return;
    lastAutoAt = Date.now();
    void saveCatalog();
}
watch([api, downloadedAt, expired, storage], autoRefresh);

watch(context, (scope) => {
    lastAutoAt = 0;
    download?.abort();
    downloadedAt.value = null;
    synchronizedAt.value = null;
    void showSavedStatus(scope);
});

onMounted(async () => {
    if ('BroadcastChannel' in window) {
        sessionChannel = new BroadcastChannel(`billiq-pos-session:${offlineBasePath(props.endpoint)}`);
        sessionChannel.onmessage = ({ data }) => {
            if (data === props.operatorId) lockSession();
        };
    }
    window.addEventListener('online', connectivityChanged);
    window.addEventListener('offline', connectivityChanged);
    timer = window.setInterval(() => { void probeApi(); autoRefresh(); }, 30000);
    window.addEventListener('billiq-refresh-catalog', saveCatalog);
    void probeApi();
    try {
        await db.open();
        const persisted = await navigator.storage?.persisted?.().catch(() => false);
        storage.value = persisted ? 'persistent' : 'available';
        await showSavedStatus(context.value);
    } catch {
        storage.value = 'unavailable';
    }
});

onUnmounted(() => {
    disposed = true;
    probe?.abort();
    download?.abort();
    sessionChannel?.close();
    window.clearInterval(timer);
    window.removeEventListener('billiq-refresh-catalog', saveCatalog);
    window.removeEventListener('online', connectivityChanged);
    window.removeEventListener('offline', connectivityChanged);
    // Let an interrupted download finish rolling back its staged records.
    if (!downloading.value) db.close();
});
</script>

<template>
    <aside class="offline-pos-status" aria-label="Offline POS status">
        <Teleport to="#pos-net-slot" defer>
            <strong :class="['pos-net', connection === 'Online' ? 'on' : 'off']" :title="catalogLabel">{{ connection === 'Online' ? 'Online' : 'Offline' }}</strong>
        </Teleport>
        <div role="status">
            <span v-if="errorMessage" class="pos-net-error">{{ errorMessage }}</span>
            <span class="pos-net-sr">
                <span>{{ connection }}</span>
                <span>{{ catalogLabel }}</span>
                <span>{{ localStorageLabel }}</span>
                <span>Last successful synchronization {{ lastSync ? new Date(lastSync).toLocaleString() : '—' }}</span>
            </span>
        </div>
    </aside>
</template>

<style scoped>
.offline-pos-status { margin: 0; padding: 0; }
.pos-net-error { display: block; padding: .3rem .75rem; color: #b42318; font-size: .85rem; }
.pos-net-sr { position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; border: 0; }
</style>
<style>
.pos-net { display: inline-flex; align-items: center; gap: .4rem; padding: .25rem .75rem; border-radius: 999px; font-size: .85rem; font-weight: 700; white-space: nowrap; }
.pos-net::before { content: ''; width: .55rem; height: .55rem; border-radius: 50%; background: currentColor; }
.pos-net.on { color: #137a47; background: #e6f6ee; }
.pos-net.off { color: #b42318; background: #fdecea; }
</style>
