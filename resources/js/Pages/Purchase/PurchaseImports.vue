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
    uploaded: 'Uploaded',
    submitted: 'Submitted',
    pending: 'For review',
    failed: 'Failed',
    duplicates: 'Duplicates',
    products: 'New products',
    total: 'Purchases (₹)',
}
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
    const files = Array.from(event.target.files)
    if (grouping.value) pages.value.push(...files)
    else for (const file of files) queue([file])
    event.target.value = ''
}
function queue(files) {
    if (files.length) uploads.value.push({ files, key: crypto.randomUUID(), progress: 0 })
    pages.value = []
}
async function upload() {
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
                    <small>PURCHASE MANAGEMENT</small>
                    <h2>{{ review ? 'Review invoice' : 'Smart purchase import' }}</h2>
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
                        {{ t }}
                    </button>
                    <button :disabled="pending" @click="emit('close')">Close</button>
                </template>
                <button v-else @click="closeReview()">Back to imports</button>
            </header>
            <div v-if="error" role="alert" class="warn">{{ error }}</div>
            <div v-if="notice" class="ok">{{ notice }}</div>
            <div v-if="!info" class="card">Loading import history…</div>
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
                <div class="metrics">
                    <div class="card" v-for="(label, key) in metrics" :key="key">
                        <small>{{ label }}</small
                        ><strong>{{ Number(info.summary[key] || 0).toLocaleString('en-IN') }}</strong>
                    </div>
                </div>
                <section v-if="can('upload')" class="card">
                    <h3>Upload invoices</h3>
                    <div class="flow">
                        <label
                            >File grouping<select v-model="grouping">
                                <option :value="false">One invoice per file</option>
                                <option :value="true">Combine pages of one invoice</option>
                            </select></label
                        >
                        <label
                            >Photos, PDF, Excel or CSV<input
                                type="file"
                                accept=".png,.jpg,.jpeg,.webp,.pdf,.xlsx,.xls,.csv"
                                multiple
                                @change="add"
                        /></label>
                        <label
                            >Camera<input type="file" capture="environment" accept="image/*" @change="add"
                        /></label>
                        <button v-if="pages.length" @click="queue([...pages])">
                            Group {{ pages.length }} files
                        </button>
                        <button
                            class="main"
                            :disabled="pending || !uploads.length || pages.length > 0"
                            @click="upload"
                        >
                            {{ pending ? 'Uploading…' : 'Upload (' + uploads.length + ')' }}
                        </button>
                    </div>
                    <small
                        >{{ info.options.mb }} MB per file · {{ info.options.pages }} pages per invoice · Upload
                        does not post stock or use paid credits.</small
                    >
                    <div v-for="(p, i) in pages" :key="i">
                        {{ i + 1 }}. {{ p.name }} <button @click="pages.splice(i, 1)">Remove</button>
                    </div>
                    <div class="flow" v-for="(item, i) in uploads" :key="item.key">
                        {{ item.files.map((f) => f.name).join(' + ') }}
                        <progress :value="item.progress" max="100" /><span class="warn" v-if="item.error">{{
                            item.error
                        }}</span
                        ><button :disabled="pending" @click="uploads.splice(i, 1)">Remove</button>
                    </div>
                </section>
                <section class="card">
                    <form class="flow" @submit.prevent="load()">
                        <label>Search<input v-model="filter.q" placeholder="Supplier, invoice, filename" /></label>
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
                            >OCR<select v-model="filter.ocr_type">
                                <option value="">All</option>
                                <option v-for="m in ['manual', 'local', 'normal', 'advanced']" :key="m">
                                    {{ m }}
                                </option>
                            </select></label
                        >
                        <button class="main">Apply</button
                        ><button
                            type="button"
                            @click="resetFilters"
                        >
                            Reset
                        </button>
                        <details>
                            <summary>More filters</summary>
                            <div class="flow">
                                <label v-for="key in ['min', 'max', 'credits', 'uploaded_by']" :key="key"
                                    >{{ key.replace('_', ' ') }}<input type="number" v-model="filter[key]"
                                /></label>
                            </div>
                        </details>
                    </form>
                    <div class="scroll">
                        <table>
                            <thead>
                                <tr>
                                    <th>File / user</th>
                                    <th>Invoice</th>
                                    <th>Supplier</th>
                                    <th>Amount</th>
                                    <th>Processing</th>
                                    <th>Credits</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in info.list.data" :key="row.id">
                                    <td>
                                        {{ row.filename
                                        }}<small
                                            >#{{ row.id }} · User {{ row.uploaded_by }} ·
                                            {{ new Date(row.created_at).toLocaleString() }}</small
                                        >
                                    </td>
                                    <td>
                                        {{ row.invoice_number
                                        }}<span v-if="row.duplicate" class="warn">Possible duplicate</span>
                                    </td>
                                    <td>{{ row.supplier_name }}</td>
                                    <td>{{ row.amount || '—' }}</td>
                                    <td>
                                        {{ row.status.replaceAll('_', ' ') }} · {{ row.progress }}% ·
                                        {{ row.ocr_type }}<progress :value="row.progress" max="100" />
                                        <small
                                            >{{ row.started_at }}
                                            {{ row.completed_at ? ' → ' + row.completed_at : '' }}</small
                                        ><span class="warn" v-if="row.failure">{{ row.failure }}</span>
                                    </td>
                                    <td>{{ row.credits }}</td>
                                    <td>
                                        <button
                                            v-if="
                                                !row.purged_at &&
                                                can('review') &&
                                                ['ready', 'submitted', 'failed'].includes(row.status)
                                            "
                                            @click="open(row)"
                                        >
                                            {{ row.voucher_id ? 'View #' + row.voucher_id : 'Review' }}
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <p v-if="!info.list.total">No invoices found.</p>
                    </div>
                    <div class="flow">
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
                        <template v-if="can('export')"
                            ><label
                                >Report<select v-model="report">
                                    <option v-for="name in options" :key="name">{{ name }}</option>
                                </select></label
                            >
                            <button @click="exportFile('csv')">CSV</button
                            ><button @click="exportFile('xlsx')">XLSX</button></template
                        >
                    </div>
                </section>
                <div class="columns">
                    <section class="card">
                        <h3>Purchases by supplier</h3>
                        <p v-for="s in info.suppliers" :key="s.supplier_name">
                            {{ s.supplier_name }} · {{ s.bills }} bills · ₹{{ s.total }}
                        </p>
                    </section>
                    <section class="card">
                        <h3>Recent activity</h3>
                        <p v-for="(e, i) in info.events" :key="i">
                            #{{ e.import_id }} · {{ e.event }} · {{ e.created_at }}
                        </p>
                    </section>
                </div>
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
    text-transform: capitalize;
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
@media (max-width: 850px) {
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
