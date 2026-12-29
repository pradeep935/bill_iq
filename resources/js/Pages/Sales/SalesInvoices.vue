<script setup>
import { router } from '@inertiajs/vue3';
import { formatDate } from '../../Support/dateFormat.js';
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue';
import Layout from '../Layout.vue';
import SalesApi from './SalesApi';
import RowActionMenu from '../../Components/Common/RowActionMenu.vue';
import SendOnBillIQ from './SendOnBillIQ.vue';
import EditInvoice from './EditInvoice.vue';
import ReceivePayment from './ReceivePayment.vue';
import DispatchEwayBill from './DispatchEwayBill.vue';

const props = defineProps({ page: { type: String, default: 'sales' }, title: { type: String, default: 'Sales Invoices' }, endpoints: { type: Object, default: () => ({}) }, role_id: { type: [Number, String], default: 3 } });
SalesApi.configure(props.endpoints);

const query = () => new URLSearchParams(window.location.search);
const sales = ref([]);
// Columns that carry no information (same value on every row) are hidden so the money columns stay visible.
const showLocation = computed(() => new Set((sales.value || []).map((row) => `${row.branch}|${row.warehouse}`)).size > 1);
const showMobile = computed(() => (sales.value || []).some((row) => row.customer_mobile));
const profitShown = (row) => ['approved', 'confirmed', 'posted', 'completed'].includes(row.status) && row.profit !== undefined && row.profit !== null;
const profitTone = (row) => (profitShown(row) && Number(row.profit) < 0 ? 'loss' : 'gain');
const showType = computed(() => new Set((sales.value || []).map((row) => row.invoice_type)).size > 1);
const typeLabel = (value) => String(value || '').replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
const references = ref({ customers: [], branches: [], warehouses: [], payment_methods: [] });
const loading = ref(false);
const openActionMenuId = ref(null);
const viewingSale = ref(null);
const sendingSale = ref(null);
const editingSale = ref(null);
const payingSale = ref(null);
const dispatchSale = ref(null);
// Dispatch details and e-Way Bill: any invoice that is not cancelled and not an old "-R" version.
const canDispatch = (row) => row.status !== 'cancelled' && !/-R\d+$/.test(row.voucher_number || '');
const dispatchSaved = (message) => { dispatchSale.value = null; alert(message); };
// Reversed and cancelled invoices can be edited by an admin; "-R1" rows are old versions kept for the record.
const isAdmin = computed(() => [1, 2].includes(Number(props.role_id)));
const canEdit = (row) => !/-R\d+$/.test(row.voucher_number || '') && (['draft', 'hold', 'approved', 'confirmed'].includes(row.status) || (isAdmin.value && ['reversed', 'cancelled'].includes(row.status)));
const reports = ref({});
const pagination = ref({ current_page: 1, last_page: 1, total: 0, from: 0, to: 0 });
const filters = reactive({
    search: query().get('search') || '',
    status: query().get('status') || '',
    payment_status: query().get('payment_status') || '',
    sale_type: query().get('sale_type') || '',
    invoice_type: query().get('invoice_type') || '',
    tax_type: query().get('tax_type') || '',
    branch_id: query().get('branch_id') || '',
    warehouse_id: query().get('warehouse_id') || '',
    customer_id: query().get('customer_id') || '',
    date: query().get('date') || '',
    date_from: query().get('date_from') || '',
    date_to: query().get('date_to') || '',
});
const currentParams = () => Object.fromEntries(Object.entries(filters).filter(([, value]) => value !== '' && value !== null && value !== undefined));
const syncUrl = (replace = false) => {
    const params = new URLSearchParams(currentParams());
    const next = params.toString() ? `${window.location.pathname}?${params.toString()}` : window.location.pathname;
    window.history[replace ? 'replaceState' : 'pushState']({}, '', next);
};
const applyFilters = async () => { syncUrl(); await loadSales(1); await loadReports(); };
// One tap for the lists people open most.
const chips = [
    { key: 'all', label: 'All bills', set: {} },
    { key: 'today', label: 'Today', set: { date: 'today' } },
    { key: 'due', label: 'To collect', set: { payment_status: 'due' } },
    { key: 'draft', label: 'Draft', set: { status: 'draft' } },
    { key: 'hold', label: 'On hold', set: { status: 'hold' } },
    { key: 'reversed', label: 'Reversed', set: { status: 'reversed' } },
];
const showFilters = ref(false);
const filterKeys = ['status', 'payment_status', 'date', 'date_from', 'date_to', 'invoice_type', 'tax_type', 'sale_type', 'branch_id', 'warehouse_id', 'customer_id'];
const activeChip = computed(() => {
    const used = Object.fromEntries(filterKeys.filter((key) => filters[key] !== '').map((key) => [key, String(filters[key])]));
    return chips.find((chip) => JSON.stringify(chip.set) === JSON.stringify(used))?.key || null;
});
// Filters chosen in the panel (not one of the quick lists), counted on the button.
const extraFilters = computed(() => (activeChip.value ? 0 : filterKeys.filter((key) => filters[key] !== '').length));
// A link that sets other filters (such as from the dashboard) shows them.
showFilters.value = extraFilters.value > 0;
const quickFilter = async (key) => {
    filterKeys.forEach((name) => { filters[name] = ''; });
    Object.assign(filters, chips.find((chip) => chip.key === key)?.set || {});
    await applyFilters();
};
const isPosted = (row) => ['approved', 'confirmed'].includes(row.status);
const dueOf = (row) => (isPosted(row) ? Number(row.balance_amount || 0) : 0);
// Admins and the Sales login take payments.
const canReceive = (row) => [1, 2, 4].includes(Number(props.role_id)) && dueOf(row) > 0 && Boolean(row.customer_id);
const paymentSaved = async (message) => {
    payingSale.value = null;
    alert(message);
    await loadSales(pagination.value.current_page || 1); await loadReports();
};
// One badge says where the bill stands: its payment when posted, otherwise its state.
const stateOf = (row) => {
    if (isPosted(row)) {
        return { paid: { label: 'Paid', tone: 'ok' }, partial: { label: 'Part paid', tone: 'part' }, unpaid: { label: 'Unpaid', tone: 'wait' } }[row.payment_status] || { label: row.payment_status, tone: 'part' };
    }
    if (row.status === 'reversed') return { label: /-R\d+$/.test(row.voucher_number || '') ? 'Old version' : 'Reversed', tone: 'off' };
    return { draft: { label: 'Draft', tone: 'draft' }, hold: { label: 'On hold', tone: 'draft' }, cancelled: { label: 'Cancelled', tone: 'off' } }[row.status] || { label: row.status, tone: 'part' };
};
const clearFilters = async () => {
    Object.assign(filters, { search: '', status: '', payment_status: '', sale_type: '', invoice_type: '', tax_type: '', branch_id: '', warehouse_id: '', customer_id: '', date: '', date_from: '', date_to: '' });
    syncUrl();
    await loadSales(1);
    await loadReports();
};
const fromUrl = () => {
    const params = query();
    Object.keys(filters).forEach((key) => { filters[key] = params.get(key) || ''; });
    loadSales(1);
    loadReports();
};

const loadReferences = async () => { references.value = await SalesApi.references(); };
const loadSales = async (page = 1) => {
    loading.value = true;
    try {
        const response = await SalesApi.sales({ ...filters, page });
        sales.value = response.sales || [];
        pagination.value = response.pagination || pagination.value;
    } finally { loading.value = false; }
};
const loadReports = async () => { reports.value = await SalesApi.reports(filters); };

const editSale = async (row) => {
    closeActionMenu();
    try { editingSale.value = await SalesApi.getSale(row.id); } catch (error) { alert(error.response?.data?.message || 'Could not open this invoice.'); }
};
// An unfinished bill is completed on the same screen it was started on, with scanning and all.
const completeInPos = (row) => router.visit(`${window.location.pathname.replace(/\/invoices.*$/, '/pos')}?bill=${row.id}`);
const saleSaved = async (response) => {
    editingSale.value = null;
    alert(response.message || 'Invoice saved.');
    await loadSales(pagination.value.current_page || 1); await loadReports();
};
const simpleAction = async (fn, row, promptText) => {
    if (promptText && !window.confirm(promptText)) return;
    try {
        const response = await fn(row.id);
        alert(response.message || 'Done.');
    } catch (error) {
        alert(Object.values(error.response?.data?.errors || {})[0]?.[0] || error.response?.data?.message || 'Could not complete this action.');
    }
    await loadSales(pagination.value.current_page || 1); await loadReports();
};
const reverseSale = async (row) => { const remarks = window.prompt('Reversal remarks'); if (!remarks) return; await simpleAction((id) => SalesApi.reverseSale(id, remarks), row); };
const removeDuplicate = async (row) => {
    if (!window.confirm(`Remove ${row.invoice_number} as a duplicate bill?\n\nIts stock and accounts effect is taken back and it moves to the “Reversed” list. Do this only if the same sale was entered twice and the other bill stays.`)) return;
    await simpleAction((id) => SalesApi.reverseSale(id, 'Duplicate bill removed'), row);
};
const toggleActionMenu = (row) => { openActionMenuId.value = openActionMenuId.value === row.id ? null : row.id; };
const closeActionMenu = () => { openActionMenuId.value = null; };
const viewSale = (sale) => {
    viewingSale.value = sale;
    document.body.classList.add('invoice-preview-open');
};
const closeView = () => {
    viewingSale.value = null;
    document.body.classList.remove('invoice-preview-open');
};
const handlePreviewKeydown = (event) => {
    if (event.key === 'Escape' && viewingSale.value) closeView();
};
const printSale = (sale, format = 'a4') => {
    window.open(SalesApi.printUrl(sale.id, format), '_blank', 'noopener');
};
const exportRows = () => { window.location.href = SalesApi.exportUrl(currentParams()); };
const formatMoney = (value) => `₹${Number(value || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
// Opened from the dashboard with ?sale=<id>: show that invoice. Read before syncUrl() rewrites the address.
const openSaleFromLink = async (id) => {
    if (!id) return;
    try { viewSale(await SalesApi.getSale(id)); } catch (error) { /* invoice not found or not allowed: stay on the list */ }
};
onMounted(async () => { const linkedSale = query().get('sale'); const editLink = Number(query().get('edit')); syncUrl(true); window.addEventListener('popstate', fromUrl); window.addEventListener('keydown', handlePreviewKeydown); await loadReferences(); await loadSales(); await openSaleFromLink(linkedSale); if (editLink) await editSale({ id: editLink }); await loadReports(); });
onUnmounted(() => { window.removeEventListener('popstate', fromUrl); window.removeEventListener('keydown', handlePreviewKeydown); document.body.classList.remove('invoice-preview-open'); });
</script>

<template>
    <Layout :page="props.page" :title="props.title">
        <template #topbar-title>
            <div class="bill-page-title"><span>SALES MANAGEMENT</span><h1>Sales Invoices</h1><p>All your sales bills: find, print, complete or correct them.</p></div>
        </template>
        <div class="sales-page">
            <EditInvoice v-if="editingSale" :sale="editingSale" :references="references" @close="editingSale = null" @saved="saleSaved" />
            <section class="si-cards" aria-label="Summary">
                <button type="button" class="si-card sale" @click="quickFilter('today')">
                    <span>Today’s Sales</span><strong>{{ formatMoney(reports.today_total) }}</strong>
                    <small>{{ formatMoney(reports.today_paid) }} received · tap to see</small>
                </button>
                <div v-if="reports.can_see_profit" :class="['si-card', 'profit', { loss: Number(reports.today_profit) < 0 }]">
                    <span>Today’s Profit</span><strong>{{ formatMoney(reports.today_profit) }}</strong>
                    <small>Estimate: sales without GST minus the cost of goods</small>
                </div>
                <button type="button" class="si-card due" @click="quickFilter('due')">
                    <span>To Collect</span><strong>{{ formatMoney(reports.outstanding) }}</strong>
                    <small>See unpaid bills</small>
                </button>
                <button type="button" class="si-card draft" @click="quickFilter('draft')">
                    <span>Unfinished Bills</span><strong>{{ Number(reports.draft_count || 0) + Number(reports.held_count || 0) }}</strong>
                    <small>{{ reports.draft_count || 0 }} draft · {{ reports.held_count || 0 }} on hold</small>
                </button>
            </section>
            <section class="panel">
                <form class="si-search" role="search" @submit.prevent="applyFilters">
                    <input v-model="filters.search" type="search" aria-label="Search bills" placeholder="Search bill number, customer name, mobile or GSTIN" />
                    <button type="submit" class="primary">Search</button>
                    <button type="button" :aria-expanded="showFilters" @click="showFilters = !showFilters">Filters<b v-if="extraFilters">{{ extraFilters }}</b></button>
                    <button type="button" title="Download this list" @click="exportRows">Export</button>
                </form>
                <div class="si-chips">
                    <button v-for="chip in chips" :key="chip.key" type="button" :class="{ active: activeChip === chip.key }" :aria-pressed="activeChip === chip.key" @click="quickFilter(chip.key)">{{ chip.label }}</button>
                </div>
                <div v-if="showFilters" class="si-filters">
                    <label>From date<input v-model="filters.date_from" type="date" /></label>
                    <label>To date<input v-model="filters.date_to" type="date" /></label>
                    <label>Bill status<select v-model="filters.status"><option value="">All</option><option value="draft">Draft</option><option value="hold">On hold</option><option value="approved">Posted</option><option value="posted">All posted</option><option value="cancelled">Cancelled</option><option value="reversed">Reversed</option></select></label>
                    <label>Payment<select v-model="filters.payment_status"><option value="">All</option><option value="unpaid">Unpaid</option><option value="partial">Part paid</option><option value="paid">Paid</option><option value="due">To collect (pending)</option><option value="unpaid,partial">Outstanding</option><option value="overpaid">Overpaid</option></select></label>
                    <label>Bill type<select v-model="filters.invoice_type"><option value="">All</option><option value="tax_invoice">Tax Invoice</option><option value="bill_of_supply">Bill of Supply</option><option value="retail_invoice">Retail Invoice</option></select></label>
                    <label v-if="references.branches?.length > 1">Branch<select v-model="filters.branch_id"><option value="">All</option><option v-for="b in references.branches" :key="b.id" :value="b.id">{{ b.name }}</option></select></label>
                    <label v-if="references.warehouses?.length > 1">Warehouse<select v-model="filters.warehouse_id"><option value="">All</option><option v-for="w in references.warehouses" :key="w.id" :value="w.id">{{ w.name }}</option></select></label>
                    <div class="si-filter-actions"><button type="button" class="primary" @click="applyFilters">Apply</button><button type="button" @click="clearFilters">Clear Filters</button></div>
                </div>
                <div class="table-wrapper" :class="{ 'is-refreshing': loading }"><table class="si-table"><thead><tr><th>Bill no.</th><th>Date</th><th>Customer</th><th v-if="showMobile" class="col-mobile">Mobile</th><th v-if="showLocation">Branch</th><th v-if="showLocation">Warehouse</th><th v-if="showType">Type</th><th class="num">Amount</th><th v-if="reports.can_see_profit" class="num" title="Sales without GST minus cost of goods (estimate)">Profit</th><th class="num">Due</th><th>Status</th><th></th></tr></thead><tbody><tr v-for="row in sales" :key="row.id">
                    <td data-label="Bill no."><button type="button" class="si-number" @click="viewSale(row)">{{ row.invoice_number }}</button></td>
                    <td data-label="Date">{{ formatDate(row.invoice_date) }}</td>
                    <td data-label="Customer" class="si-customer">{{ row.customer }}<small v-if="showMobile && row.customer_mobile" class="si-mob">{{ row.customer_mobile }}</small></td>
                    <td v-if="showMobile" data-label="Mobile" class="col-mobile">{{ row.customer_mobile || '-' }}</td>
                    <td v-if="showLocation" data-label="Branch">{{ row.branch || '-' }}</td>
                    <td v-if="showLocation" data-label="Warehouse">{{ row.warehouse || '-' }}</td>
                    <td v-if="showType" data-label="Type">{{ typeLabel(row.invoice_type) }}</td>
                    <td data-label="Amount" class="num"><b>{{ formatMoney(row.grand_total) }}</b></td>
                    <td v-if="reports.can_see_profit" data-label="Profit" class="num" :class="profitTone(row)"><small class="pf-lab">Profit </small>{{ profitShown(row) ? formatMoney(row.profit) : '—' }}</td>
                    <td data-label="Due" class="num" :class="{ due: dueOf(row) > 0 }">{{ dueOf(row) > 0 ? formatMoney(dueOf(row)) : '—' }}</td>
                    <td data-label="Status"><span class="badge" :class="stateOf(row).tone">{{ stateOf(row).label }}</span></td>
                    <td class="si-actions"><div class="row-actions">
                        <button v-if="['draft','hold'].includes(row.status)" type="button" class="primary si-quick" title="Open this bill in POS to finish it" @click="completeInPos(row)">Complete</button>
                        <button v-else-if="['approved','confirmed'].includes(row.status)" type="button" class="si-quick" @click="printSale(row)">Print</button>
                        <button v-if="canReceive(row)" type="button" class="si-receive" @click="closeActionMenu(); payingSale = row"><span class="rp-full">Receive Payment</span><span class="rp-short">Receive</span></button>
                        <RowActionMenu :open="openActionMenuId === row.id" :show-view="false" more-label="More" more-title="Invoice actions" @toggle="toggleActionMenu(row)" @close="closeActionMenu"><button type="button" @click="viewSale(row); closeActionMenu()">View</button><button type="button" @click="printSale(row); closeActionMenu()">Preview / Print A4</button><button type="button" @click="printSale(row, 'thermal'); closeActionMenu()">Print 80mm</button><button v-if="['approved','confirmed'].includes(row.status)" type="button" @click="sendingSale = row; closeActionMenu()">Send on BillIQ</button><button v-if="canEdit(row)" type="button" @click="editSale(row)">Edit</button><button v-if="canDispatch(row)" type="button" @click="dispatchSale = row; closeActionMenu()">Dispatch / e-Way Bill</button><button v-if="['draft','hold'].includes(row.status)" type="button" @click="simpleAction(SalesApi.approveSale,row,'Post invoice?'); closeActionMenu()">Post</button><button type="button" @click="simpleAction(SalesApi.duplicateSale,row); closeActionMenu()">Copy</button><button v-if="['draft','hold'].includes(row.status)" type="button" class="danger" @click="simpleAction(SalesApi.cancelSale,row,'Cancel invoice?'); closeActionMenu()">Cancel</button><button v-if="isAdmin && ['approved','confirmed'].includes(row.status)" type="button" class="danger" @click="closeActionMenu(); removeDuplicate(row)">Remove duplicate</button><button v-if="isAdmin && ['approved','confirmed'].includes(row.status)" type="button" class="danger" @click="reverseSale(row); closeActionMenu()">Reverse</button></RowActionMenu>
                    </div></td>
                </tr><tr v-if="!sales.length && !loading"><td colspan="12" class="empty">No bills found. <button v-if="activeChip !== 'all'" type="button" class="si-number" @click="clearFilters">Show all bills</button></td></tr></tbody></table></div>
                <div class="pagination"><button :disabled="pagination.current_page <= 1 || loading" @click="loadSales(pagination.current_page - 1)">Previous</button><span>{{ loading ? 'Loading…' : `${pagination.from || 0}-${pagination.to || 0} of ${pagination.total || 0}` }}</span><button :disabled="pagination.current_page >= pagination.last_page || loading" @click="loadSales(pagination.current_page + 1)">Next</button></div>
            </section>
            <ReceivePayment v-if="payingSale" :sale="payingSale" @close="payingSale = null" @saved="paymentSaved" />
            <DispatchEwayBill v-if="dispatchSale" :sale="dispatchSale" @close="dispatchSale = null" @saved="dispatchSaved" />
            <SendOnBillIQ v-if="sendingSale" :sale="sendingSale" @close="sendingSale = null" />
            <div v-if="viewingSale" class="invoice-modal-backdrop" @click.self="closeView">
                <button type="button" class="invoice-floating-close" title="Close invoice preview" @click="closeView">Close</button>
                <section class="invoice-modal invoice-modal-full" role="dialog" aria-modal="true" :aria-label="`Invoice ${viewingSale.invoice_number}`">
                    <!-- Not a <header>: app.css hides plain header elements inside the app shell. -->
                    <div class="invoice-modal-head">
                        <div class="invoice-modal-title">
                            <span>INVOICE PREVIEW</span>
                            <h2>{{ viewingSale.invoice_number }}</h2>
                            <p>{{ formatDate(viewingSale.invoice_date) }} | {{ viewingSale.branch || 'Default Branch' }}</p>
                        </div>
                        <div class="invoice-modal-actions">
                            <button type="button" class="primary" @click="printSale(viewingSale)">Print A4</button>
                            <button type="button" @click="printSale(viewingSale, 'thermal')">Print 80mm</button>
                            <button type="button" class="invoice-close" title="Close invoice preview" @click="closeView">Close</button>
                        </div>
                    </div>
                    <div class="invoice-modal-summary invoice-modal-summary-compact">
                        <div class="summary-main">
                            <span>Customer</span>
                            <strong>{{ viewingSale.customer || 'Walk-in Customer' }}</strong>
                            <small>{{ viewingSale.customer_mobile || 'No mobile number' }}</small>
                        </div>
                        <div>
                            <span>Total</span>
                            <strong>{{ formatMoney(viewingSale.grand_total) }}</strong>
                            <small>Paid {{ formatMoney(viewingSale.paid_amount) }}</small>
                        </div>
                        <div>
                            <span>Balance</span>
                            <strong>{{ formatMoney(viewingSale.balance_amount) }}</strong>
                            <small>{{ viewingSale.payment_status || 'payment status' }}</small>
                        </div>
                        <div>
                            <span>Status</span>
                            <strong><span class="badge" :class="viewingSale.status">{{ viewingSale.status }}</span></strong>
                            <small>{{ viewingSale.invoice_type || 'Invoice' }}</small>
                        </div>
                    </div>
                    <div class="invoice-preview-frame invoice-preview-full">
                        <iframe :src="SalesApi.printUrl(viewingSale.id, 'a4')" :title="`Invoice ${viewingSale.invoice_number}`"></iframe>
                    </div>
                </section>
            </div>
        </div>
    </Layout>
</template>

<style scoped>
.sales-page{padding:4px 0 28px}.page-heading,.toolbar,.actions,.pagination,.row-actions,.payments div,.metrics,.edit-banner{display:flex;align-items:center;justify-content:space-between;gap:10px}.edit-banner{margin-bottom:14px;padding:12px 14px;background:#fffaf0;border:1px solid #f1d898;border-radius:8px;color:#465269}.edit-banner strong{color:#142139;font-size:13px}.edit-banner span{flex:1;color:#69758a;font-size:12px}.page-heading{margin-bottom:18px}.page-heading span{color:#2457d6;font-size:10px;font-weight:800;letter-spacing:1.2px}.page-heading h1{margin:0;color:#142139;font-weight:800}.page-heading p{margin:6px 0 0;color:#758197;font-size:13px}.metrics{margin-bottom:14px}.metrics div{flex:1;padding:12px;background:#fff;border:1px solid #dfe6ef;border-radius:8px}.metrics span{color:#69758a;font-size:11px}.metrics strong{display:block;color:#142139}.panel{margin-bottom:18px;padding:18px;background:#fff;border:1px solid #dfe6ef;border-radius:8px}.form-grid{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:10px}input,select,button{min-height:38px;padding:8px 10px;color:#344159;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font-size:12px}button{font-weight:750;cursor:pointer}.primary{color:#fff;background:#2457d6;border-color:#2457d6;box-shadow:0 6px 14px rgba(36,87,214,.16)}.danger{color:#d23f49;background:#fff3f4;border-color:#ffd6da}.product-search{position:relative;margin:14px 0}.product-search input{width:100%}.search-results{position:absolute;z-index:20;top:44px;left:0;right:0;display:grid;max-height:220px;overflow:auto;background:#fff;border:1px solid #dce4ef;border-radius:9px;box-shadow:0 12px 30px rgba(15,34,66,.12)}.search-results button{display:grid;justify-items:start;border:0;border-bottom:1px solid #eef2f6;border-radius:0}.table-wrapper{overflow-x:auto}table{width:100%;border-collapse:collapse}th{padding:12px 10px;color:#69758a;background:#f8fafc;border-bottom:1px solid #e7ecf2;text-align:left;white-space:nowrap;font-size:10px;font-weight:800;text-transform:uppercase}td{padding:12px 10px;color:#27344c;border-bottom:1px solid #edf1f5;white-space:nowrap;font-size:12px}td input,td select{min-width:84px}td span,.search-results span{display:block;color:#7a869a;font-size:10px}.payments{display:grid;gap:8px;margin-top:12px}.payments div{justify-content:flex-start}.total-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px;margin-top:12px}.total-grid span{padding:10px;background:#f8fafc;border:1px solid #e7ecf2;border-radius:8px;color:#69758a;font-size:11px}.total-grid b{display:block;color:#142139;font-size:13px}.actions,.pagination{justify-content:flex-end;margin-top:12px}.toolbar{justify-content:flex-start;margin-bottom:12px;flex-wrap:wrap}.badge{padding:5px 8px;border-radius:7px;background:#edf2ff;color:#2457d6;font-size:10px;font-weight:800;text-transform:capitalize}.due{color:#b42318;font-weight:800}.badge.pay{background:#fff4e5;color:#b54708}.badge.pay.paid{background:#eaf8f1;color:#168757}.badge.pay.partial{background:#edf2ff;color:#2457d6}.badge.approved,.badge.confirmed{color:#168757;background:#eaf8f1}.badge.cancelled,.badge.reversed{color:#d23f49;background:#fff3f4}.empty{padding:28px!important;color:#8490a2;text-align:center}.error-box{display:grid;gap:4px;margin-top:12px;padding:10px;color:#96333a;background:#fff3f4;border:1px solid #ffd4d8;border-radius:8px;font-size:11px}.invoice-modal-backdrop{position:fixed;inset:0;z-index:1200;display:grid;place-items:center;padding:18px;background:rgba(15,23,42,.54)}.invoice-modal{display:grid;grid-template-rows:auto minmax(0,1fr);width:min(1120px,96vw);height:min(860px,92vh);overflow:hidden;background:#fff;border:1px solid #d8e0eb;border-radius:8px;box-shadow:0 24px 60px rgba(15,23,42,.28)}.invoice-modal header{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 14px;background:#f8fafc;border-bottom:1px solid #e4eaf2}.invoice-modal header span{color:#2457d6;font-size:10px;font-weight:850;letter-spacing:1px}.invoice-modal header h2{margin:2px 0 0;color:#142139;font-size:16px}.invoice-modal-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}.invoice-modal iframe{width:100%;height:100%;border:0;background:#fff}@media(max-width:1100px){.form-grid,.total-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:700px){.page-heading,.toolbar,.metrics,.edit-banner,.invoice-modal header{align-items:stretch;flex-direction:column}.form-grid,.total-grid{grid-template-columns:1fr}.invoice-modal-backdrop{padding:8px}.invoice-modal{width:100vw;height:100vh;border-radius:0}.invoice-modal-actions button{width:100%}}
.invoice-modal-full{grid-template-rows:auto auto minmax(0,1fr);width:100vw;height:100vh;background:#f3f6fa;border:0;border-radius:0}.invoice-modal-head{background:#fff!important;padding:10px 18px!important}.invoice-modal-title{min-width:0}.invoice-modal-title span{display:block}.invoice-modal-title h2{font-size:18px!important;line-height:1.1}.invoice-modal-title p{margin:3px 0 0;color:#69758a;font-size:12px;font-weight:750}.invoice-modal-actions button{min-height:34px;padding:7px 12px;border-radius:8px}.invoice-modal-actions .invoice-close{color:#d23f49;background:#fff3f4;border-color:#ffd6da}.invoice-modal-summary-compact{display:grid;grid-template-columns:minmax(260px,1.8fr) repeat(3,minmax(140px,1fr));gap:8px;padding:8px 18px;background:#eef3f9;border-bottom:1px solid #dfe6ef}.invoice-modal-summary-compact>div{min-width:0;padding:8px 10px;background:#fff;border:1px solid #dfe6ef;border-radius:8px}.invoice-modal-summary-compact span{display:block;color:#69758a;font-size:9px;font-weight:850;text-transform:uppercase}.invoice-modal-summary-compact strong{display:block;margin-top:3px;color:#142139;font-size:13px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.invoice-modal-summary-compact small{display:block;margin-top:2px;color:#7a869a;font-size:10px;font-weight:750;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.invoice-modal-summary-compact .badge{display:inline-flex;margin-top:1px}.invoice-preview-full{min-height:0;margin:0;overflow:hidden;background:#e8edf4;border:0;border-radius:0;box-shadow:none}.invoice-preview-full iframe{display:block;width:100%;height:100%;border:0;background:#fff}@media(max-width:900px){.invoice-modal-summary-compact{grid-template-columns:repeat(2,minmax(0,1fr));padding:8px 10px}}@media(max-width:700px){.invoice-modal-title h2{font-size:16px!important}.invoice-modal-summary-compact{grid-template-columns:1fr;padding:8px}.invoice-modal-actions{display:grid;grid-template-columns:1fr 1fr 1fr}.invoice-modal-actions button{width:100%;padding:8px 6px}.invoice-preview-full{min-height:0}}
:global(body.invoice-preview-open){overflow:hidden}.invoice-modal-backdrop{display:flex!important;align-items:stretch!important;justify-content:center!important;padding:0!important;background:#eef3f9!important}.invoice-modal.invoice-modal-full{position:relative!important;display:flex!important;flex-direction:column!important;width:100vw!important;height:100dvh!important;max-height:100dvh!important;overflow:hidden!important;background:#f3f6fa!important}.invoice-modal-head{flex:0 0 auto}.invoice-modal-summary-compact{flex:0 0 auto}.invoice-preview-full{flex:1 1 auto!important;min-height:0!important;overflow:auto!important;-webkit-overflow-scrolling:touch!important;padding:18px!important}.invoice-preview-full iframe{display:block!important;width:min(100%,1120px)!important;min-height:calc(100dvh - 170px)!important;height:1280px!important;margin:0 auto!important;background:#fff!important;border:1px solid #d8e0eb!important;border-radius:8px!important;box-shadow:0 14px 34px rgba(15,23,42,.12)!important}@media(max-width:700px){.invoice-modal-actions{grid-template-columns:1fr 1fr auto}.invoice-preview-full{padding:8px!important}.invoice-preview-full iframe{width:100%!important;height:1180px!important;border-radius:0!important}}
.invoice-floating-close{position:fixed;top:14px;right:18px;z-index:1305;min-height:36px;padding:8px 13px;color:#fff;background:#d23f49;border-color:#d23f49;box-shadow:0 12px 28px rgba(15,23,42,.22)}
.si-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;margin-bottom:14px}
.si-card.profit{border-left-color:#168757;cursor:default}.si-card.profit:hover{border-color:#dfe6ef;box-shadow:none}.si-card.profit strong{color:#0f7a4a}.si-card.profit.loss{border-left-color:#d23f49}.si-card.profit.loss strong{color:#b02a34}
.si-table td.gain{color:#0f7a4a;font-weight:700}.si-table td.loss{color:#b02a34;font-weight:700}
.si-mob,.rp-short,.pf-lab{display:none}.si-receive span{color:inherit;font:inherit}
@media(min-width:761px) and (max-width:1360px){.si-table td.si-customer{width:130px;min-width:130px;max-width:130px;overflow-wrap:anywhere}.si-table td[data-label=Date]{white-space:nowrap}}
@media(min-width:761px) and (max-width:1600px){.col-mobile{display:none}.si-mob{display:block;color:#758197;font-size:11px;font-weight:500}.rp-full{display:none}.rp-short{display:inline}}
@media(min-width:761px) and (max-width:1600px){.si-table th,.si-table td{padding-left:7px;padding-right:7px}.si-actions .row-actions{gap:6px}.si-actions .row-actions button{padding:7px 10px}.si-quick{min-width:0}.si-table td.si-customer{max-width:170px}}
.si-card{display:grid;gap:3px;justify-items:start;padding:14px 16px;text-align:left;background:#fff;border:1px solid #dfe6ef;border-left:4px solid #2457d6;border-radius:12px;box-shadow:none}
.si-card:hover{border-color:#2457d6;box-shadow:0 6px 18px rgba(36,87,214,.12)}
.si-card span{color:#5f6d82;font-size:12px;font-weight:800}.si-card strong{color:#142139;font-size:26px;font-weight:900;line-height:1.2}.si-card small{color:#758197;font-size:12px;font-weight:500}
.si-card.due{border-left-color:#d23f49}.si-card.due strong{color:#b02a34}.si-card.draft{border-left-color:#f59e0b}
.si-search{display:flex;gap:10px;flex-wrap:wrap}.si-search input{flex:1;min-width:220px;min-height:44px;font-size:14px}.si-search button{min-height:44px;padding:9px 18px}
.si-search b{display:inline-block;min-width:18px;margin-left:6px;padding:0 5px;color:#fff;background:#2457d6;border-radius:999px;font-size:11px}
.si-chips{display:flex;gap:8px;margin:12px 0;overflow-x:auto;padding-bottom:2px}
.si-chips button{flex:0 0 auto;padding:7px 16px;border-radius:999px;font-size:12px}
.si-chips button.active{color:#fff;background:#142139;border-color:#142139}
.si-filters{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-bottom:14px;padding:14px;background:#f8fafc;border:1px solid #e3e9f2;border-radius:10px}
.si-filters label{display:grid;gap:5px;color:#667085;font-size:11px;font-weight:800}.si-filters input,.si-filters select{width:100%;min-width:0}
.si-filter-actions{display:flex;align-items:flex-end;gap:8px}
.si-table td{font-size:13px;vertical-align:middle}.si-table .num{text-align:right}
.si-table tbody tr:hover{background:#f8fbff}
.si-number{min-height:0;padding:0;color:#2457d6;background:none;border:0;font-size:13px;font-weight:800;text-align:left}
.si-customer{white-space:normal;min-width:180px}
.si-table .si-receive{color:#fff;background:#168757;border-color:#168757;white-space:nowrap}.si-actions{width:1%}.si-actions .row-actions{justify-content:flex-end;gap:8px}.si-quick{min-width:84px}
.si-table .badge{display:inline-block;min-width:76px;text-align:center;text-transform:none;font-size:11px}
.si-table .badge.ok{color:#168757;background:#eaf8f1}.si-table .badge.wait{color:#b02a34;background:#fdecee}.si-table .badge.part{color:#2457d6;background:#edf2ff}.si-table .badge.draft{color:#b45309;background:#fff4e5}.si-table .badge.off{color:#667085;background:#eef2f7}
@media(max-width:760px){
.si-cards{grid-template-columns:minmax(0,1fr)}
.si-table thead{display:none}
.si-table,.si-table tbody,.si-table tr,.si-table td{display:block;width:auto}
.si-table tr{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:2px 12px;margin-bottom:10px;padding:12px;border:1px solid #e3e9f2;border-radius:10px}
.si-table td{padding:2px 0;border:0;white-space:normal;min-width:0}
.si-table td.si-customer{grid-column:1/-1;min-width:0;font-weight:800}
.si-table td[data-label="Due"]::before{content:'Due ';color:#8490a2;font-size:11px}
.pf-lab{display:inline;color:#8490a2;font-size:11px;font-weight:500}
.si-table td.si-actions{grid-column:1/-1;width:auto;padding-top:8px}
.si-table td.empty{grid-column:1/-1}
}
</style>
