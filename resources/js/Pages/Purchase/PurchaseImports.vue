<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import axios from 'axios'
import ImportReview from './ImportReview.vue'
import ImportSettings from './ImportSettings.vue'

defineProps({ references: Object })
const emit = defineEmits(['close', 'submitted'])
const base = '/app/purchase/imports'
const info = ref(null),
    filter = ref({}),
    review = ref(null),
    tab = ref('history')
const uploads = ref([]),
    pages = ref([]),
    error = ref(''),
    notice = ref(''),
    pending = ref(false)
const report = ref('history'),
    grouping = ref(false)
const can = (key) => info.value?.permissions.includes(key)
const details = (e) =>
    Object.values(e.response?.data?.errors || {})
        .flat()
        .join(' ') ||
    e.response?.data?.message ||
    'Request failed. Check your connection.'
const options = computed(() => [
    'history',
    'failed',
    'duplicates',
    'suppliers',
    ...(can('usage') ? ['usage', 'wallet', 'activity'] : []),
])
const metrics = {
    pending: 'Waiting for your check',
    submitted: 'Added to purchases',
    failed: 'Could not read',
}
const tabNames = { history: 'Imports', credits: 'Credits', settings: 'Settings' }
const busyStatus = (row) => !['ready', 'submitted', 'failed'].includes(row.status)
const statusText = (row) =>
    row.status === 'ready'
        ? 'Ready to check'
        : row.status === 'submitted'
          ? 'Added to purchases'
          : row.status === 'failed'
            ? 'Could not read'
            : 'Reading the invoice… ' + (row.progress || 0) + '%'
const statusTone = (row) => (row.status === 'submitted' ? 'good' : row.status === 'failed' ? 'bad' : row.status === 'ready' ? 'warn' : 'wait')
const actionText = (row) => (row.voucher_id ? 'View purchase' : row.status === 'failed' ? 'Open' : 'Check & add')
const dateText = (value) => (value ? new Date(value).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' }) : '')
const statuses = [
    'uploaded',
    'queued',
    'ocr_processing',
    'ai_processing',
    'matching',
    'ready',
    'failed',
    'submitted',
]
let timer,
    version = 0
function resetFilters() {
    filter.value = {}
    load()
}
async function load(page = 1) {
    const current = ++version
    clearTimeout(timer)
    try {
        const result = await axios.get(base, { params: { ...filter.value, page } })
        if (current !== version) return
        info.value = result.data
        if (
            tab.value === 'history' &&
            !review.value &&
            result.data.list.data.some((r) => !['ready', 'submitted', 'failed'].includes(r.status))
        )
            timer = setTimeout(() => load(page), 4000)
    } catch (e) {
        error.value = details(e)
    }
}
onMounted(() => load())
onUnmounted(() => {
    version++
    clearTimeout(timer)
})
function add(event) {
    addFiles(Array.from(event.target.files))
    event.target.value = ''
}
function addFiles(files) {
    if (grouping.value) pages.value.push(...files)
    else {
        for (const file of files) queue([file])
        upload()
    }
}
function drop(event) {
    addFiles(Array.from(event.dataTransfer?.files || []))
}
function queue(files) {
    if (files.length) uploads.value.push({ files, key: crypto.randomUUID(), progress: 0 })
    pages.value = []
}
async function upload() {
    if (pending.value) return
    pending.value = true
    error.value = ''
    try {
        for (const item of uploads.value.filter((i) => !i.done)) {
            item.error = ''
            const body = new FormData()
            body.append('key', item.key)
            item.files.forEach((f) => body.append('files[]', f))
            try {
                await axios.post(base, body, {
                    onUploadProgress: (e) =>
                        (item.progress = Math.round((100 * e.loaded) / (e.total || e.loaded || 1))),
                })
                item.done = true
            } catch (e) {
                item.error = details(e)
            }
        }
        uploads.value = uploads.value.filter((i) => !i.done)
        filter.value = {}
        await load()
    } finally {
        pending.value = false
    }
    // Files added while the last upload was running.
    if (uploads.value.some((i) => !i.done && !i.error)) upload()
}
async function open(row) {
    error.value = notice.value = ''
    try {
        review.value = (await axios.get(base + '/' + row.id)).data
        clearTimeout(timer)
    } catch (e) {
        error.value = details(e)
    }
}
function closeReview(message) {
    review.value = null
    notice.value = message || ''
    load()
}
function exportFile(format) {
    window.location.assign(
        (axios.defaults.baseURL || '') +
            base +
            '/export?' +
            new URLSearchParams({ ...filter.value, format, report: report.value }),
    )
}
function switchTab(next) {
    tab.value = next
    error.value = ''
    load()
}
</script>
<template>
    <Teleport to="body">
        <div class="smart-import" role="dialog" aria-modal="true" aria-label="Smart purchase import">
            <header class="bar">
                <div>
                    <small>PURCHASES</small>
                    <h2>{{ review ? 'Check invoice' : 'Smart import' }}</h2>
                </div>
                <template v-if="!review">
                    <button
                        v-for="t in [
                            'history',
                            ...(can('wallet') ? ['credits'] : []),
                            ...(can('settings') ? ['settings'] : []),
                        ]"
                        :key="t"
                        :class="{ main: t === tab }"
                        @click="switchTab(t)"
                    >
                        {{ tabNames[t] }}
                    </button>
                    <button :disabled="pending" @click="emit('close')">Close</button>
                </template>
                <button v-else @click="closeReview()">Back to list</button>
            </header>
            <div v-if="error" role="alert" class="warn">{{ error }}</div>
            <div v-if="notice" class="ok">{{ notice }}</div>
            <div v-if="!info" class="card">Loading…</div>
            <ImportReview
                v-else-if="review"
                :record="review"
                :info="info"
                :references="references"
                @back="closeReview"
                @submitted="
                    (id) => {
                        emit('submitted')
                        closeReview('Purchase #' + id + ' posted. Stock updated.')
                    }
                "
            />
            <ImportSettings v-else-if="tab !== 'history'" :key="tab" :tab="tab" :info="info" @refresh="load()" />
            <main v-else>
                <section v-if="can('upload')" class="card drop" @dragover.prevent @drop.prevent="drop">
                    <div class="dz">
                        <strong>Add supplier invoices</strong>
                        <span>Photo, PDF, Excel or CSV. Nothing is added to stock until you check it.</span>
                        <div class="flow center">
                            <label class="btn main big"
                                >Choose files<input
                                    class="sr"
                                    type="file"
                                    accept=".png,.jpg,.jpeg,.webp,.pdf,.xlsx,.xls,.csv"
                                    multiple
                                    @change="add"
                            /></label>
                            <label class="btn big"
                                >Take a photo<input class="sr" type="file" capture="environment" accept="image/*" @change="add"
                            /></label>
                        </div>
                        <small>or drop files here · up to {{ info.options.mb }} MB and {{ info.options.pages }} pages each</small>
                    </div>
                    <div class="queue" v-for="(item, i) in uploads" :key="item.key">
                        <span>{{ item.files.map((f) => f.name).join(' + ') }}</span>
                        <progress v-if="!item.error" :value="item.progress" max="100" />
                        <span class="warn" v-if="item.error">{{ item.error }}</span>
                        <button class="quiet" :disabled="pending" @click="uploads.splice(i, 1)">Remove</button>
                    </div>
                    <div v-if="uploads.some((i) => i.error) && !pending" class="flow">
                        <button class="main" @click="upload">Try upload again</button>
                    </div>
                    <details>
                        <summary>Several photos of the same invoice?</summary>
                        <label class="check"
                            ><input type="checkbox" v-model="grouping" />Combine the files I choose into one invoice
                            (choose pages in order)</label
                        >
                        <div v-for="(p, i) in pages" :key="i" class="queue">
                            <span>Page {{ i + 1 }} · {{ p.name }}</span>
                            <button class="quiet" @click="pages.splice(i, 1)">Remove</button>
                        </div>
                        <div class="flow" v-if="pages.length">
                            <button class="main" @click="queue([...pages]); upload()">
                                Upload these {{ pages.length }} pages as one invoice
                            </button>
                        </div>
                    </details>
                </section>
                <div class="metrics">
                    <div class="card" v-for="(label, key) in metrics" :key="key">
                        <small>{{ label }}</small
                        ><strong>{{ Number(info.summary[key] || 0).toLocaleString('en-IN') }}</strong>
                    </div>
                </div>
                <section class="card">
                    <h3>Your imports</h3>
                    <details class="filters">
                        <summary>Search and filters</summary>
                        <form class="flow" @submit.prevent="load()">
                            <label>Search<input v-model="filter.q" placeholder="Supplier, invoice, file name" /></label>
                            <label v-for="field in ['from', 'to']" :key="field"
                                >{{ field }}<input type="date" v-model="filter[field]"
                            /></label>
                            <label
                                >Status<select v-model="filter.status">
                                    <option value="">All</option>
                                    <option v-for="s in statuses" :key="s" :value="s">
                                        {{ s.replaceAll('_', ' ') }}
                                    </option>
                                </select></label
                            >
                            <label
                                >Reading method<select v-model="filter.ocr_type">
                                    <option value="">All</option>
                                    <option v-for="m in ['manual', 'local', 'normal', 'advanced']" :key="m">
                                        {{ m }}
                                    </option>
                                </select></label
                            >
                            <button class="main">Apply</button
                            ><button type="button" @click="resetFilters">Reset</button>
                            <label v-for="key in ['min', 'max', 'credits', 'uploaded_by']" :key="key"
                                >{{ key.replace('_', ' ') }}<input type="number" v-model="filter[key]"
                            /></label>
                        </form>
                    </details>
                    <div class="rows">
                        <div class="irow" v-for="row in info.list.data" :key="row.id">
                            <div class="who">
                                <strong>{{ row.supplier_name || row.filename }}</strong>
                                <small
                                    >{{ row.invoice_number ? 'Invoice ' + row.invoice_number + ' · ' : ''
                                    }}{{ row.filename }} · {{ dateText(row.created_at) }}</small
                                >
                                <span class="warn" v-if="row.failure">{{ row.failure }}</span>
                            </div>
                            <div class="amt">{{ row.amount ? '₹' + row.amount : '' }}</div>
                            <div class="state">
                                <span class="pill" :class="statusTone(row)">{{ statusText(row) }}</span>
                                <span v-if="row.duplicate" class="pill warn">Possible duplicate</span>
                                <progress v-if="busyStatus(row)" :value="row.progress" max="100" />
                            </div>
                            <div class="act">
                                <button
                                    v-if="
                                        !row.purged_at &&
                                        can('review') &&
                                        ['ready', 'submitted', 'failed'].includes(row.status)
                                    "
                                    :class="{ main: row.status === 'ready' }"
                                    @click="open(row)"
                                >
                                    {{ actionText(row) }}
                                </button>
                            </div>
                        </div>
                        <p v-if="!info.list.total" class="empty">No invoices yet. Choose a file above to start.</p>
                    </div>
                    <div class="flow" v-if="info.list.last_page > 1">
                        <button :disabled="info.list.current_page === 1" @click="load(info.list.current_page - 1)">
                            Previous
                        </button>
                        {{ info.list.current_page }} / {{ info.list.last_page }}
                        <button
                            :disabled="info.list.current_page === info.list.last_page"
                            @click="load(info.list.current_page + 1)"
                        >
                            Next
                        </button>
                    </div>
                </section>
                <details class="card">
                    <summary>Reports and activity</summary>
                    <div class="flow" v-if="can('export')">
                        <label
                            >Report<select v-model="report">
                                <option v-for="name in options" :key="name">{{ name }}</option>
                            </select></label
                        >
                        <button @click="exportFile('csv')">Download CSV</button
                        ><button @click="exportFile('xlsx')">Download Excel</button>
                    </div>
                    <div class="columns">
                        <div>
                            <h3>Purchases by supplier</h3>
                            <p v-for="s in info.suppliers" :key="s.supplier_name">
                                {{ s.supplier_name }} · {{ s.bills }} bills · ₹{{ s.total }}
                            </p>
                            <p v-if="!info.suppliers.length">Nothing yet.</p>
                        </div>
                        <div>
                            <h3>Recent activity</h3>
                            <p v-for="(e, i) in info.events" :key="i">
                                #{{ e.import_id }} · {{ e.event }} · {{ e.created_at }}
                            </p>
                            <p v-if="!info.events.length">Nothing yet.</p>
                        </div>
                    </div>
                </details>
            </main>
        </div>
    </Teleport>
</template>
<style>
.smart-import {
    position: fixed;
    inset: 0;
    background: #f2f6fb;
    color: #16263d;
    overflow: auto;
    z-index: 12000;
    font: 14px/1.45 system-ui;
    overscroll-behavior: contain;
}
.smart-import * {
    box-sizing: border-box;
}
.smart-import main {
    display: grid;
    gap: 16px;
    max-width: 1600px;
    margin: auto;
    padding: 20px;
    grid-template-columns: minmax(0, 1fr);
}
.smart-import .bar,
.smart-import .flow {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: end;
}
.smart-import .bar {
    padding: 14px 24px;
    background: white;
    border-bottom: 1px solid #d7e1ef;
    align-items: center;
    position: sticky;
    top: 0;
    z-index: 4;
}
.smart-import .bar > div {
    margin-right: auto;
}
.smart-import h2,
.smart-import h3 {
    font-weight: 750;
    color: #102844;
    margin: 0;
    font-size: 20px;
}
.smart-import h3 {
    font-size: 16px;
    margin-bottom: 10px;
}
.smart-import .card {
    background: white;
    border: 1px solid #dfe6f0;
    border-radius: 14px;
    padding: 16px;
    min-width: 0;
    box-shadow: 0 3px 10px #16356106;
}
.smart-import .metrics,
.smart-import .columns,
.smart-import .fields {
    display: grid;
    gap: 12px;
    grid-template-columns: repeat(auto-fit, minmax(min(145px, 100%), 1fr));
}
.smart-import .columns {
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
}
.smart-import .metrics strong {
    font-size: 20px;
}
.smart-import small {
    display: block;
    color: #50647c;
    font-size: 12px;
    margin: 4px 0;
}
.smart-import label {
    display: flex;
    flex-direction: column;
    gap: 4px;
    font-size: 12px;
    font-weight: 600;
    color: #405674;
    min-width: 0;
    max-width: 100%;
}
.smart-import :is(input, select, button, textarea) {
    background: white;
    border: 1px solid #bdcbde;
    border-radius: 8px;
    color: #102844;
    padding: 8px;
    min-height: 38px;
    max-width: 100%;
    font: inherit;
    font-size: 14px;
}
.smart-import input:not([type='checkbox']),
.smart-import select {
    width: 100%;
    min-width: 0;
}
.smart-import label:has(input[type='checkbox']) {
    flex-direction: row;
    align-items: center;
}
.smart-import button,
.smart-import summary {
    cursor: pointer;
    font-weight: 650;
    text-transform: none;
}
.smart-import button:hover {
    border-color: #265ace;
}
.smart-import button:disabled {
    opacity: 0.5;
    cursor: default;
}
.smart-import button.main {
    background: #2255c7;
    color: white;
    border-color: #2255c7;
}
.smart-import .scroll {
    overflow: auto;
    margin: 14px 0;
}
.smart-import table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13px;
}
.smart-import td,
.smart-import th {
    padding: 10px 8px;
    text-align: left;
    border-bottom: 1px solid #e5eaf1;
    vertical-align: top;
    overflow-wrap: anywhere;
    min-width: 80px;
}
.smart-import th {
    background: #f4f7fb;
    color: #50647c;
}
.smart-import .warn,
.smart-import .ok {
    display: block;
    padding: 8px 10px;
    border-radius: 8px;
    background: #fff2dc;
    color: #86420b;
    overflow-wrap: anywhere;
}
.smart-import .ok {
    background: #e4f7ee;
    color: #146345;
}
.smart-import .card + .card {
    margin-top: 0;
}
.smart-import .bill-layout {
    display: grid;
    grid-template-columns: minmax(260px, 32%) minmax(0, 1fr);
    gap: 16px;
    align-items: start;
}
.smart-import .original {
    position: sticky;
    top: 95px;
    max-height: calc(100vh - 115px);
    overflow: auto;
}
.smart-import .original img,
.smart-import .original iframe {
    width: 100%;
    border: 0;
}
.smart-import .original iframe {
    height: 56vh;
}
.smart-import .original pre {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    max-height: 45vh;
    overflow: auto;
}
.smart-import .review {
    display: grid;
    gap: 12px;
    min-width: 0;
}
.smart-import .sticky-actions {
    position: sticky;
    bottom: 0;
    background: #fff;
    border-top: 1px solid #d7e1ef;
    padding: 12px;
}
.smart-import .flow + *,
.smart-import .fields + * {
    margin-top: 10px;
}

.smart-import .sr {
    position: absolute;
    width: 1px;
    height: 1px;
    opacity: 0;
    overflow: hidden;
}
.smart-import .btn {
    display: inline-flex;
    flex-direction: row;
    align-items: center;
    justify-content: center;
    padding: 9px 16px;
    border: 1px solid #bdcbde;
    border-radius: 10px;
    background: #fff;
    color: #102844;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
}
.smart-import .btn.main {
    background: #2255c7;
    border-color: #2255c7;
    color: #fff;
}
.smart-import .btn.big {
    min-height: 48px;
    padding: 10px 22px;
    font-size: 15px;
}
.smart-import .btn:focus-within {
    outline: 2px solid #265ace;
    outline-offset: 2px;
}
.smart-import .dz {
    display: grid;
    gap: 8px;
    justify-items: center;
    text-align: center;
    padding: 22px 12px;
    border: 2px dashed #b7c7de;
    border-radius: 14px;
    background: #f8fbff;
}
.smart-import .dz strong {
    font-size: 18px;
    color: #102844;
}
.smart-import .flow.center {
    justify-content: center;
    align-items: center;
}
.smart-import .queue {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: center;
    margin-top: 10px;
}
.smart-import .metrics {
    grid-template-columns: repeat(3, minmax(0, 1fr));
}
.smart-import .rows {
    display: grid;
    margin-top: 6px;
}
.smart-import .irow {
    display: grid;
    grid-template-columns: minmax(0, 2fr) 110px minmax(150px, 1.2fr) 130px;
    gap: 12px;
    align-items: center;
    padding: 12px 4px;
    border-bottom: 1px solid #e5eaf1;
}
.smart-import .irow .who strong {
    display: block;
    overflow-wrap: anywhere;
}
.smart-import .irow .amt {
    text-align: right;
    font-weight: 700;
}
.smart-import .irow .state {
    display: grid;
    gap: 4px;
    justify-items: start;
}
.smart-import .irow .act {
    text-align: right;
}
.smart-import .empty {
    padding: 22px;
    text-align: center;
    color: #50647c;
}
.smart-import .pill {
    display: inline-block;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 700;
    background: #eef2f8;
    color: #405674;
}
.smart-import .pill.good {
    background: #e4f7ee;
    color: #146345;
}
.smart-import .pill.bad {
    background: #fde8e8;
    color: #a12525;
}
.smart-import .pill.warn {
    background: #fff2dc;
    color: #86420b;
    padding: 3px 10px;
}
.smart-import details {
    margin-top: 10px;
}
.smart-import summary {
    text-transform: none;
    color: #265ace;
    font-size: 13px;
}
.smart-import button.quiet {
    border-color: transparent;
    background: transparent;
    color: #265ace;
    min-height: 32px;
}
.smart-import .step {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 24px;
    height: 24px;
    margin-right: 8px;
    border-radius: 50%;
    background: #2255c7;
    color: #fff;
    font-size: 13px;
}
.smart-import .step:empty {
    display: none;
}
.smart-import .intro {
    display: grid;
    gap: 2px;
    padding: 12px 14px;
    border-radius: 12px;
    background: #eaf1ff;
    color: #17407f;
}
.smart-import .head {
    align-items: center;
}
.smart-import .head h3 {
    margin: 0;
    margin-right: auto;
}
.smart-import .fields .wide {
    grid-column: span 2;
}
.smart-import label.check {
    display: flex;
    flex-direction: row;
    align-items: center;
}
.smart-import .fields .check {
    align-self: end;
    min-height: 38px;
}
.smart-import .calc {
    margin: 0;
    padding: 8px 10px;
    border-radius: 8px;
    background: #f1f5fb;
    color: #263d5c;
}
.smart-import .tt th,
.smart-import .tt td {
    padding: 6px 8px;
    min-width: 0;
}
.smart-import .tt td:nth-child(3),
.smart-import .tt td:nth-child(4) {
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
    width: 1%;
}
.smart-import .tt tr.good td:last-child {
    color: #146345;
    font-weight: 700;
}
.smart-import .tt tr.bad td:last-child {
    color: #a12525;
    font-weight: 700;
}
.smart-import .tt input {
    max-width: 150px;
}
.smart-import .final {
    margin-top: 12px;
    padding: 10px;
    border-radius: 10px;
    background: #f1f5fb;
}
.smart-import .todo {
    margin: 0 0 8px;
    padding: 8px 10px 8px 26px;
    border-radius: 8px;
    background: #fff2dc;
    color: #86420b;
    font-size: 13px;
}
@media (max-width: 850px) {
    .smart-import .irow {
        grid-template-columns: minmax(0, 1fr) auto;
    }
    .smart-import .irow .state,
    .smart-import .irow .act {
        grid-column: 1 / -1;
        text-align: left;
    }
    .smart-import .fields .wide {
        grid-column: auto;
    }
    .smart-import .tt input {
        width: 100%;
        min-width: 0;
    }
    .smart-import .bill-layout,
    .smart-import .columns {
        grid-template-columns: minmax(0, 1fr);
    }
    .smart-import .original {
        position: static;
        max-height: 45vh;
    }
    .smart-import main {
        padding: 10px;
    }
    .smart-import .bar {
        padding: 10px;
        position: static;
    }
    .smart-import .sticky-actions {
        position: static;
    }
    .smart-import .metrics {
        grid-template-columns: 1fr 1fr;
    }
    .smart-import input {
        font-size: 16px;
    }
}
</style>
