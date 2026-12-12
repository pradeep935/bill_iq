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

// Download (or refresh an expired) catalog by itself as soon as the server is reachable.
let autoTried = false;
watch([api, downloadedAt, expired, storage], () => {
    if (autoTried || downloading.value || locked.value || api.value !== 'available') return;
    if (['checking', 'unavailable'].includes(storage.value)) return;
    if (downloadedAt.value && !expired.value) return;
    autoTried = true;
    void saveCatalog();
});

watch(context, (scope) => {
    autoTried = false;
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
    timer = window.setInterval(probeApi, 30000);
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
    window.removeEventListener('online', connectivityChanged);
    window.removeEventListener('offline', connectivityChanged);
    // Let an interrupted download finish rolling back its staged records.
    if (!downloading.value) db.close();
});
</script>

<template>
    <aside class="offline-pos-status" aria-label="Offline POS status">
        <div role="status">
            <strong>{{ connection }}</strong>
            <span>{{ catalogLabel }}</span>
            <span>{{ localStorageLabel }}</span>
            <span>Last successful synchronization {{ lastSync ? new Date(lastSync).toLocaleString() : '—' }}</span>
            <span v-if="errorMessage">{{ errorMessage }}</span>
        </div>
        <button
            type="button"
            :disabled="!context || locked || !browserOnline || api !== 'available' || downloading || ['checking', 'unavailable'].includes(storage)"
            @click="saveCatalog"
        >{{ downloadedAt ? 'Refresh catalog' : 'Download catalog' }}</button>
    </aside>
</template>

<style scoped>
.offline-pos-status { display: flex; flex-wrap: wrap; align-items: center; gap: .65rem; padding: .55rem .75rem; background: #eef3f8; border-radius: .5rem; font-size: .82rem; }
.offline-pos-status div { display: flex; flex: 1; flex-wrap: wrap; align-items: center; gap: .4rem .8rem; }
.offline-pos-status button { color: #1749b9; font-weight: 600; }
.offline-pos-status button:disabled { opacity: .55; cursor: default; }
</style>
