<script setup>
import { onMounted, reactive, ref } from 'vue';
import axios from 'axios';
import Layout from '../Layout.vue';
import ProformaForm from './ProformaForm.vue';
import RowActionMenu from '../../Components/Common/RowActionMenu.vue';
import { formatDate } from '../../Support/dateFormat.js';

defineProps({ page: { type: String, default: 'proforma' }, title: { type: String, default: 'Proforma Invoices' } });

const base = () => `${window.location.pathname.split('/sales')[0]}/sales`;
const money = (value) => `Rs. ${Number(value || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

const rows = ref([]);
const cards = ref({});
const meta = ref({ current_page: 1, last_page: 1, total: 0 });
const references = ref({ branches: [], warehouses: [] });
const filters = reactive({ search: '', status: '', date_from: '', date_to: '' });
const showDates = ref(false);
const loading = ref(false);
const busy = ref(false);
const message = ref('');
const error = ref('');
const editing = ref(null); // null = closed, {} = new, record = edit or copy
const menu = ref(null);

const chips = [
    { key: '', label: 'All' },
    { key: 'open', label: 'Open' },
    { key: 'expired', label: 'Expired' },
    { key: 'converted', label: 'Billed' },
    { key: 'cancelled', label: 'Cancelled' },
];

const firstError = (e, fallback) => Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || fallback;

let request = 0;
const load = async (page = 1) => {
    const current = ++request;
    loading.value = true;
    try {
        const { data } = await axios.get('/app/sales/proforma/list', { params: { ...filters, page } });
        if (current !== request) return;
        rows.value = data.proformas;
        cards.value = data.cards;
        meta.value = data.meta;
    } catch (e) {
        error.value = firstError(e, 'Could not load the list. Please refresh.');
    } finally {
        if (current === request) loading.value = false;
    }
};
const filterBy = (status) => { filters.status = status; load(); };
const clearFilters = () => { Object.assign(filters, { search: '', status: '', date_from: '', date_to: '' }); load(); };

const label = (row) => {
    if (row.invoice?.status === 'draft') return { text: 'Bill in draft', tone: 'draft' };
    if (row.status === 'converted') return { text: 'Billed', tone: 'ok' };
    if (row.status === 'cancelled' || row.status === 'rejected') return { text: row.status === 'rejected' ? 'Rejected' : 'Cancelled', tone: 'off' };
    if (row.status === 'draft') return { text: 'Draft', tone: 'draft' };
    if (row.expired) return { text: 'Expired', tone: 'wait' };
    return { text: row.status === 'accepted' ? 'Accepted' : 'Open', tone: '' };
};
const isOpen = (row) => !['converted', 'cancelled', 'rejected'].includes(row.status);

const run = async (task, fallback) => {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    message.value = '';
    menu.value = null;
    try {
        await task();
    } catch (e) {
        error.value = firstError(e, fallback);
    } finally {
        busy.value = false;
    }
};

const open = (row, copy = false) => run(async () => {
    const { data } = await axios.get(`/app/sales/proforma/${row.id}`);
    editing.value = copy
        ? { ...data.proforma, id: null, number: null, status: 'sent', quotation_date: null, valid_until: null }
        : data.proforma;
}, 'Could not open this proforma.');

const print = (row) => { menu.value = null; window.open(`${base()}/proforma/${row.id}/print`, '_blank', 'noopener'); };
const pdf = (row) => { menu.value = null; window.location.href = `${base()}/proforma/${row.id}/pdf`; };

const whatsapp = (row) => {
    // Opened before the request so the browser does not block it as a popup.
    const tab = window.open('', '_blank');
    run(async () => {
        try {
            const { data } = await axios.post(`/app/sales/proforma/${row.id}/whatsapp`);
            if (tab) tab.location.href = data.url;
            else window.location.href = data.url;
        } catch (e) {
            tab?.close();
            throw e;
        }
    }, 'Could not share on WhatsApp.');
};

const makeInvoice = (row) => {
    if (!window.confirm(`Make a sales invoice from ${row.number}?\n\nA draft bill is created. Stock and accounts change only when you post it.`)) return;
    run(async () => {
        const { data } = await axios.post(`/app/sales/proforma/${row.id}/invoice`);
        window.location.href = `${base()}/invoices?edit=${data.sale.id}`;
    }, 'Could not make the invoice.');
};

const setStatus = (row, status) => {
    if (status === 'cancelled' && !window.confirm(`Cancel ${row.number}?`)) return;
    run(async () => {
        const { data } = await axios.post(`/app/sales/proforma/${row.id}/status`, { status });
        message.value = data.message;
        await load(meta.value.current_page);
    }, 'Could not update this proforma.');
};

const makeOrder = (row) => {
    if (!window.confirm(`Make a sales order from ${row.number}? The goods are reserved for this customer.`)) return;
    run(async () => {
        const { data } = await axios.post(`/app/sales/quotations/${row.id}/convert`);
        message.value = data.message;
        await load(meta.value.current_page);
    }, 'Could not make the sales order.');
};

const saved = async (result) => {
    editing.value = null;
    message.value = result.message;
    await load(result.isNew ? 1 : meta.value.current_page);
};

onMounted(async () => {
    load();
    try {
        references.value = (await axios.get('/app/sales/proforma/references')).data;
    } catch (e) {
        error.value = firstError(e, 'Could not load branches.');
    }
    if (new URLSearchParams(window.location.search).get('action') === 'create') editing.value = {};
});
</script>

<template>
    <Layout :page="page" :title="title">
        <template #topbar-title>
            <div class="bill-page-title"><span>SALES MANAGEMENT</span><h1>Proforma Invoices</h1><p>Send the price to a customer first. Bill it when they agree.</p></div>
        </template>

        <div class="proforma-page">
            <ProformaForm v-if="editing" :record="editing" :references="references" @close="editing = null" @saved="saved" />

            <section class="bq-cards" aria-label="Summary">
                <button type="button" class="bq-card" @click="filterBy('open')"><span>Open</span><strong>{{ cards.open?.count || 0 }}</strong><small>{{ money(cards.open?.amount) }} waiting for the customer</small></button>
                <button type="button" class="bq-card due" @click="filterBy('expired')"><span>Expired</span><strong>{{ cards.expired?.count || 0 }}</strong><small>Validity date has passed</small></button>
                <button type="button" class="bq-card draft" @click="filterBy('converted')"><span>Billed</span><strong>{{ cards.converted?.count || 0 }}</strong><small>{{ money(cards.converted?.amount) }}</small></button>
                <button type="button" class="bq-card" @click="clearFilters"><span>This Month</span><strong>{{ cards.month?.count || 0 }}</strong><small>{{ money(cards.month?.amount) }}</small></button>
            </section>

            <p v-if="message" class="pf-message" role="status">{{ message }}</p>
            <p v-if="error" class="pf-error" role="alert">{{ error }}</p>

            <section class="panel">
                <div class="pf-top"><button type="button" class="bq-primary pf-new" @click="editing = {}">+ New Proforma Invoice</button></div>
                <form class="bq-search" role="search" @submit.prevent="load()">
                    <input v-model="filters.search" type="search" aria-label="Search proforma invoices" placeholder="Search number, customer name or mobile" />
                    <button type="submit" class="primary">Search</button>
                    <button type="button" :aria-expanded="showDates" @click="showDates = !showDates">Filters<b v-if="filters.date_from || filters.date_to">{{ [filters.date_from, filters.date_to].filter(Boolean).length }}</b></button>
                </form>
                <div class="bq-chips">
                    <button v-for="chip in chips" :key="chip.key" type="button" :class="{ active: filters.status === chip.key }" :aria-pressed="filters.status === chip.key" @click="filterBy(chip.key)">{{ chip.label }}</button>
                </div>
                <div v-if="showDates" class="bq-filters">
                    <label>From date<input v-model="filters.date_from" type="date" /></label>
                    <label>To date<input v-model="filters.date_to" type="date" /></label>
                    <div class="bq-filter-actions"><button type="button" class="primary" @click="load()">Apply</button><button type="button" @click="clearFilters">Clear Filters</button></div>
                </div>

                <div class="table-wrapper">
                    <table class="bq-table bq-labeled">
                        <thead><tr><th>Number</th><th>Date</th><th>Customer</th><th>Valid till</th><th class="num">Amount</th><th>Status</th><th></th></tr></thead>
                        <tbody>
                            <tr v-for="row in rows" :key="row.id">
                                <td class="bq-name" data-label="Number"><button type="button" class="bq-link" @click="isOpen(row) ? open(row) : print(row)">{{ row.number }}</button><small>{{ row.item_count }} item{{ row.item_count === 1 ? '' : 's' }}</small></td>
                                <td data-label="Date">{{ formatDate(row.quotation_date) }}</td>
                                <td data-label="Customer">{{ row.customer_name || '-' }}<small v-if="row.customer_mobile">{{ row.customer_mobile }}</small></td>
                                <td data-label="Valid till">{{ row.valid_until ? formatDate(row.valid_until) : '—' }}</td>
                                <td class="num" data-label="Amount"><b>{{ money(row.grand_total) }}</b></td>
                                <td data-label="Status">
                                    <span class="bq-badge" :class="label(row).tone">{{ label(row).text }}</span>
                                    <small v-if="row.invoice">{{ row.invoice.number }}</small>
                                    <small v-else-if="row.sales_order_id">Sales order made</small>
                                </td>
                                <td class="bq-actions">
                                    <div class="row-actions">
                                        <button v-if="isOpen(row)" type="button" class="bq-quick pay-now" :disabled="busy" @click="makeInvoice(row)">Make Bill</button>
                                        <a v-else-if="row.invoice" class="pf-link" :href="`${base()}/invoices?edit=${row.invoice.id}`">Open Bill</a>
                                        <button type="button" class="bq-quick" @click="print(row)">Preview / Print</button>
                                        <RowActionMenu :open="menu === row.id" :show-view="false" more-label="More" more-title="Proforma actions" @toggle="menu = menu === row.id ? null : row.id" @close="menu = null">
                                            <button v-if="isOpen(row)" type="button" @click="open(row)">Edit</button>
                                            <button type="button" @click="open(row, true)">Make a copy</button>
                                            <button type="button" @click="pdf(row)">Download PDF</button>
                                            <button v-if="!['draft', 'cancelled', 'rejected'].includes(row.status)" type="button" @click="whatsapp(row)">Send on WhatsApp</button>
                                            <button v-if="isOpen(row) && row.status !== 'accepted'" type="button" @click="setStatus(row, 'accepted')">Mark accepted</button>
                                            <button v-if="isOpen(row)" type="button" @click="makeOrder(row)">Make sales order</button>
                                            <button v-if="isOpen(row)" type="button" @click="setStatus(row, 'cancelled')">Cancel</button>
                                            <button v-if="row.status === 'cancelled'" type="button" @click="setStatus(row, 'sent')">Open again</button>
                                        </RowActionMenu>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="!rows.length && !loading"><td colspan="7" class="empty">{{ filters.search || filters.status || filters.date_from || filters.date_to ? 'Nothing matches.' : 'No proforma invoice yet. Press “+ New Proforma Invoice”.' }}</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="pagination"><button :disabled="meta.current_page <= 1 || loading" @click="load(meta.current_page - 1)">Previous</button><span>{{ loading ? 'Loading…' : `Page ${meta.current_page} of ${meta.last_page} · ${meta.total} total` }}</span><button :disabled="meta.current_page >= meta.last_page || loading" @click="load(meta.current_page + 1)">Next</button></div>
            </section>
        </div>
    </Layout>
</template>

<style scoped>
.panel{padding:16px;background:#fff;border:1px solid #dfe6ef;border-radius:12px}
.pf-top{display:flex;justify-content:flex-end;margin-bottom:12px}
.pf-new{min-height:42px;padding:9px 18px}
.pf-message,.pf-error{margin:0 0 12px;padding:10px 14px;border-radius:8px;font-size:13px}
.pf-message{color:#166534;background:#ecfdf3;border:1px solid #bbf7d0}
.pf-error{color:#96333a;background:#fff3f4;border:1px solid #ffd4d8}
.pf-link{display:inline-flex;align-items:center;justify-content:center;min-width:84px;min-height:38px;padding:0 12px;color:#2457d6;border:1px solid #cfe0ff;border-radius:8px;font-size:12px;font-weight:800;text-decoration:none}
.table-wrapper{overflow-x:auto}
table{width:100%;border-collapse:collapse}
th{padding:10px 8px;color:#69758a;background:#f8fafc;border-bottom:1px solid #e7ecf2;font-size:10px;text-align:left;text-transform:uppercase}
td{padding:9px 8px;border-bottom:1px solid #edf1f5;color:#27344c}
.empty{text-align:center;color:#758197;padding:28px 8px}
.pagination{display:flex;justify-content:flex-end;align-items:center;gap:12px;margin-top:12px;color:#667085;font-size:12px}
.pagination button{min-height:34px;padding:6px 14px;color:#344159;background:#fff;border:1px solid #d8e0eb;border-radius:8px;cursor:pointer}
.pagination button:disabled{opacity:.5;cursor:not-allowed}
</style>
