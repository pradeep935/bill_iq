<script setup>
import { onBeforeUnmount, ref, shallowRef } from 'vue';
import { exportPendingBills, generateRecoveryKey, openRecoveryArchive, restorePendingBills } from '../../Support/offlineRecovery.js';
import { authorizeRecoveryDevice } from '../../Support/offlineSync.js';

const props = defineProps({
    db: { type: Object, required: true },
    context: { type: Object, required: true },
    endpoint: { type: String, required: true },
    online: Boolean,
});
const emit = defineEmits(['restored']);
const key = ref('');
const generatedKey = ref('');
const file = shallowRef(null);
const archive = shallowRef(null);
const target = ref('');
const sources = ref([]);
const status = ref('');
const busy = ref(false);
let mounted = true;
onBeforeUnmount(() => {
    mounted = false;
    key.value = '';
    generatedKey.value = '';
    archive.value = null;
});

async function perform(operation) {
    if (busy.value) return;
    const context = props.context;
    const active = () => mounted && props.context === context;
    busy.value = true;
    status.value = '';
    try {
        await operation(context, active);
    } catch (error) {
        if (active()) status.value = error.message;
    } finally {
        busy.value = false;
    }
}

function download() {
    return perform(async (context, active) => {
        const text = await exportPendingBills(props.db, context, key.value);
        if (!active()) return;
        const url = URL.createObjectURL(new Blob([text], { type: 'application/json' }));
        const link = document.createElement('a');
        link.href = url;
        link.download = `billiq-recovery-${new Date().toISOString().slice(0, 10)}.billiq`;
        link.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
        key.value = '';
        generatedKey.value = '';
        status.value = 'Encrypted backup downloaded. Store it separately from the recovery key.';
    });
}

function inspectArchive() {
    return perform(async (context, active) => {
        if (!file.value || file.value.size > 45 * 1024 * 1024) throw new Error('Choose a recovery archive under 45 MB.');
        const data = await openRecoveryArchive(await file.value.text(), context, key.value);
        if (!active()) return;
        archive.value = data;
        sources.value = [...new Set(data.entries.map((entry) => entry.source_uuid).filter(Boolean))];
        key.value = '';
        generatedKey.value = '';
        status.value = `${data.entries.length} transactions verified in the archive.`;
    });
}

function prepareDevice() {
    return perform(async (context, active) => {
        target.value = await authorizeRecoveryDevice(props.db, props.endpoint, context, [], active);
        status.value = 'Replacement device verified. Give its UUID and the source UUIDs to the supervisor.';
    });
}

function restore() {
    return perform(async (context, active) => {
        if (!archive.value) return;
        const result = await restorePendingBills(props.db, context, archive.value,
            (listed) => authorizeRecoveryDevice(props.db, props.endpoint, context, listed, active), active);
        if (!active()) return;
        status.value = `Restored ${result.restored}. Already present ${result.existing}. Verify invoice and cash records before resubmitting any bill.`;
        emit('restored');
    });
}
</script>

<template>
    <details class="pos-recovery">
        <summary>Pending bill backup and recovery</summary>
        <label>Recovery key <input v-model="key" type="password" autocomplete="off" spellcheck="false" :disabled="busy"></label>
        <button type="button" :disabled="busy" @click="generatedKey = generateRecoveryKey(); key = generatedKey">Generate recovery key</button>
        <label v-if="generatedKey">Copy this key to the approved vault
            <input :value="generatedKey" readonly autocomplete="off" spellcheck="false">
        </label>
        <button v-if="generatedKey" type="button" @click="generatedKey = ''">Hide generated key</button>
        <button type="button" :disabled="busy || !key" @click="download">Download encrypted backup</button>
        <label>Recovery archive
            <input type="file" accept=".billiq,application/json" :disabled="busy"
                @change="file = $event.target.files[0]; archive = null; sources = []">
        </label>
        <button type="button" :disabled="busy || !file || !key" @click="inspectArchive">Inspect archive</button>
        <button type="button" :disabled="busy || !online" @click="prepareDevice">Prepare replacement device</button>
        <p v-if="target">Replacement device {{ target }}</p>
        <ul v-if="sources.length">
            <li v-for="source in sources" :key="source">Original device {{ source }}</li>
        </ul>
        <button type="button" :disabled="busy || !online || !archive" @click="restore">Restore pending bills</button>
        <p v-if="status" role="status">{{ status }}</p>
    </details>
</template>

<style scoped>
.pos-recovery { margin: .5rem 0; padding: .8rem; background: #eef3f8; border-radius: .5rem; overflow-wrap: anywhere; }
summary { cursor: pointer; font-weight: 700; }
label, button { display: inline-block; margin: .3rem .5rem .3rem 0; }
button { color: #1749b9; text-decoration: underline; }
</style>
