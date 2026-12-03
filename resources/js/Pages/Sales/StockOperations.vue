<script setup>
import PartyPicker from '../../Components/Common/PartyPicker.vue';
import AppLoadingState from '../../Components/Common/AppLoadingState.vue';
import FilterFold from '../../Components/Common/FilterFold.vue';
import { computed, reactive, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import Layout from '../Layout.vue';
import ActionToolbar from '../../Components/Dispatch/ActionToolbar.vue';
import DispatchDrawer from '../../Components/Dispatch/DispatchDrawer.vue';
import DispatchTable from '../../Components/Dispatch/DispatchTable.vue';
import FilterPanel from '../../Components/Dispatch/FilterPanel.vue';
import StatusBadge from '../../Components/Dispatch/StatusBadge.vue';
import SummaryCards from '../../Components/Dispatch/SummaryCards.vue';
import RowActionMenu from '../../Components/Common/RowActionMenu.vue';

const props = defineProps({
  page: String,
  title: String,
  initial_tab: { type: String, default: 'sale_dispatch' },
  module: String,
  filters: { type: Object, default: () => ({}) },
  references: { type: Object, default: () => ({}) },
  summary: { type: Object, default: () => ({}) },
  rows: { type: Object, default: () => ({}) },
  permissions: { type: Object, default: () => ({}) },
  endpoints: { type: Object, default: () => ({}) },
  stock_rule: String,
});

const reservedMode = computed(() => props.page === 'inventory-reserved' || props.module === 'reserved-stock');
const tabs = computed(() => props.references?.tabs || (reservedMode.value ? ['active', 'expiring', 'consumed', 'released', 'ledger'] : ['sale_dispatch', 'manual_outward', 'ledger']));
const activeTab = computed(() => tabs.value.includes(filterForm.tab) ? filterForm.tab : (reservedMode.value ? 'active' : 'sale_dispatch'));
const loading = ref(false);
const message = ref('');
const selectedRow = ref(null);
const drawerOpen = ref(false);
const drawerLoading = ref(false);
const drawerDispatch = ref(null);
const openActionMenuId = ref(null);
let timer = null;

const filterForm = reactive({
  tab: props.filters?.tab || props.initial_tab || 'sale_dispatch',
  search: props.filters?.search || '',
  per_page: props.filters?.per_page || 25,
  date_from: props.filters?.date_from || '',
  date_to: props.filters?.date_to || '',
  branch_id: props.filters?.branch_id || '',
  warehouse_id: props.filters?.warehouse_id || '',
  customer_id: props.filters?.customer_id || '',
  sales_invoice: props.filters?.sales_invoice || '',
  order_number: props.filters?.order_number || '',
  status: props.filters?.status || '',
  expiry_status: props.filters?.expiry_status || '',
  source_type: props.filters?.source_type || '',
  delivery_status: props.filters?.delivery_status || '',
  transporter: props.filters?.transporter || '',
  vehicle_number: props.filters?.vehicle_number || '',
  reference_type: props.filters?.reference_type || '',
  sort: props.filters?.sort || 'date',
  direction: props.filters?.direction || 'desc',
});

const currentRows = computed(() => props.rows?.[activeTab.value]?.data || []);
const pagination = computed(() => props.rows?.[activeTab.value] || { current_page: 1, last_page: 1, total: 0, from: 0, to: 0 });
const filteredWarehouses = computed(() => (props.references?.warehouses || []).filter((warehouse) => !filterForm.branch_id || Number(warehouse.branch_id) === Number(filterForm.branch_id)));
const qty = (value) => Number(value || 0).toLocaleString('en-IN', { maximumFractionDigits: 3 });
const money = (value) => Number(value || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 });
const urlWithId = (template, id) => template?.replace('__ID__', id);
const tabLabel = (tab) => ({ sale_dispatch: 'With bill', manual_outward: 'Without bill', active: 'Active', expiring: 'Expiring', consumed: 'Consumed', released: 'Released', ledger: 'History' }[tab] || tab.replaceAll('_', ' '));
const rowActionId = (row) => `${row.row_type || activeTab.value}-${row.id}`;
const toggleActionMenu = (row) => {
  const id = rowActionId(row);
  openActionMenuId.value = openActionMenuId.value === id ? null : id;
};
const closeActionMenu = () => {
  openActionMenuId.value = null;
};

const summaryCards = computed(() => reservedMode.value ? [
  { label: 'Active Reservations', value: props.summary?.active_reservations || 0, tab: 'active' },
  { label: 'Reserved Qty', value: qty(props.summary?.reserved_quantity || 0), tab: 'active' },
  { label: 'Reserved Value', value: `Rs. ${money(props.summary?.reserved_value || 0)}`, tab: 'active' },
  { label: 'Expiring Soon', value: props.summary?.expiring_soon || 0, tab: 'expiring' },
  { label: 'Consumed', value: props.summary?.consumed_reservations || 0, tab: 'consumed' },
  { label: 'Released', value: props.summary?.released_reservations || 0, tab: 'released' },
] : [
  { label: 'Sent with a bill', value: props.summary?.sale_linked_dispatch || 0, tab: 'sale_dispatch', status: '' },
  { label: 'Sent without a bill', value: props.summary?.manual_outward || 0, tab: 'manual_outward', status: '' },
  { label: 'Delivered', value: props.summary?.completed_dispatch || 0, tab: 'manual_outward', status: 'delivered' },
]);

// Only what is needed to find an entry; everything else is in Details, Print and Export.
const date = (value) => String(value || '').replace(/^(\d{4})-(\d{2})-(\d{2}).*$/, '$3/$2/$1') || '-';
const words = (value) => String(value || '-').replaceAll('_', ' ').replace(/^./, (letter) => letter.toUpperCase());
// Branch and warehouse are the same on every line when there is only one of each.
const places = computed(() => [
  ...((props.references?.branches?.length || 0) > 1 ? [{ key: 'branch_name', label: 'Branch' }] : []),
  ...((props.references?.warehouses?.length || 0) > 1 ? [{ key: 'warehouse_name', label: 'Warehouse' }] : []),
]);
const dispatchColumns = computed(() => [
  { key: 'number', label: activeTab.value === 'manual_outward' ? 'Challan no.' : 'Bill no.' },
  { key: 'date', label: 'Date' },
  { key: 'customer_name', label: 'Customer', wide: true },
  ...places.value,
  { key: 'total_lines', label: 'Items', num: true },
  { key: 'total_quantity', label: 'Qty', num: true },
  { key: 'dispatch_status', label: 'Status' },
]);
const reservedColumns = computed(() => [
  { key: 'reservation_number', label: 'Reservation no.' },
  { key: 'source_number', label: 'Order no.' },
  { key: 'customer_name', label: 'Customer', wide: true },
  ...places.value,
  { key: 'reserved_quantity', label: 'Reserved', num: true },
  { key: 'remaining_quantity', label: 'Still held', num: true },
  { key: 'reserved_value', label: 'Value', num: true },
  { key: 'expiry', label: 'Expiry' },
  { key: 'status', label: 'Status' },
]);
const ledgerColumns = computed(() => [
  { key: 'date', label: 'Date' },
  { key: 'product_name', label: 'Product', wide: true },
  { key: 'batch_number', label: 'Batch' },
  ...places.value,
  { key: 'quantity_out', label: 'Qty out', num: true },
  { key: 'transaction_type', label: 'Why' },
  { key: 'reference_number', label: 'Reference' },
]);
const reservationLedgerColumns = [
  { key: 'date', label: 'Date' },
  { key: 'reservation_number', label: 'Reservation no.' },
  { key: 'product_name', label: 'Product', wide: true },
  { key: 'action', label: 'Action' },
  { key: 'quantity', label: 'Quantity', num: true },
  { key: 'new_remaining', label: 'Still held', num: true },
  { key: 'reference', label: 'Reference' },
  { key: 'performed_by', label: 'User' },
];
const tableColumns = computed(() => activeTab.value === 'ledger' ? (reservedMode.value ? reservationLedgerColumns : ledgerColumns.value) : (reservedMode.value || activeTab.value === 'reserved' ? reservedColumns.value : dispatchColumns.value));

const params = (extra = {}) => Object.fromEntries(Object.entries({ ...filterForm, ...extra }).filter(([, value]) => value !== '' && value !== null && value !== undefined));
const navigate = (extra = {}, preserveScroll = true) => {
  loading.value = true;
  router.get(props.endpoints.index || (reservedMode.value ? '/app/sales/reserved-stock' : '/app/sales/stock-outward'), params(extra), {
    preserveState: true,
    preserveScroll,
    replace: false,
    onFinish: () => { loading.value = false; },
  });
};
const debounceNavigate = () => {
  clearTimeout(timer);
  timer = setTimeout(() => navigate({ page: 1 }), 320);
};
const switchTab = (tab, extra = {}) => {
  filterForm.tab = tabs.value.includes(tab) ? tab : tabs.value[0];
  filterForm.status = extra.status || '';
  navigate({ ...extra, page: 1 });
};
const clearFilters = () => {
  const tab = activeTab.value;
  Object.assign(filterForm, { tab, search: '', per_page: props.filters?.per_page || 25, date_from: '', date_to: '', branch_id: '', warehouse_id: '', customer_id: '', sales_invoice: '', order_number: '', status: '', expiry_status: '', source_type: '', delivery_status: '', transporter: '', vehicle_number: '', reference_type: '', sort: 'date', direction: 'desc' });
  navigate({ page: 1 });
};
const refresh = () => navigate({ page: pagination.value.current_page || 1 });
const pageTo = (page) => navigate({ page });
const exportCsv = () => { if (props.permissions?.export) window.location.href = `${props.endpoints.export}?${new URLSearchParams(params()).toString()}`; };
const printReport = () => window.open(`${props.endpoints.print}?${new URLSearchParams(params()).toString()}`, '_blank', 'noopener');
const printDocument = (type) => {
  const search = selectedRow.value?.number || selectedRow.value?.reservation_number || filterForm.search;
  window.open(`${props.endpoints.print}?${new URLSearchParams(params({ search, document: type })).toString()}`, '_blank', 'noopener');
};
const postWorkflow = async (row, action, success) => {
  if (!row || row.row_type === 'invoice') { message.value = 'Sale-linked dispatch is physical tracking only. The invoice already posted stock, so no Stock Outward deduction is available.'; return; }
  const url = urlWithId(props.endpoints.workflow || props.endpoints.dispatch, row.id);
  if (!url) return;
  loading.value = true;
  try {
    await axios.post(url, { action });
    message.value = success;
    refresh();
  } catch (error) {
    message.value = error?.response?.data?.message || Object.values(error?.response?.data?.errors || {})[0]?.[0] || 'Action failed.';
  } finally {
    loading.value = false;
  }
};
const releaseReservation = async (row) => {
  const url = urlWithId(props.endpoints.releaseReservation, row.id);
  if (!url) return;
  const reason = window.prompt('Reason for releasing reserved stock?', 'Released from dispatch queue') || '';
  if (!reason.trim()) return;
  loading.value = true;
  try {
    await axios.post(url, { reason });
    message.value = 'Reservation released successfully.';
    refresh();
  } catch (error) {
    message.value = error?.response?.data?.message || 'Unable to release reservation.';
  } finally {
    loading.value = false;
  }
};
const extendReservation = async (row) => {
  const url = urlWithId(props.endpoints.extendReservation, row.id);
  if (!url) return;
  const expiryDate = window.prompt('Extend reservation until date (YYYY-MM-DD)', row.expiry || '');
  if (!expiryDate?.trim()) return;
  const reason = window.prompt('Reason for extending reservation?', 'Customer hold extended') || '';
  loading.value = true;
  try {
    await axios.post(url, { expiry_date: expiryDate.trim(), reason });
    message.value = 'Reservation expiry extended.';
    refresh();
  } catch (error) {
    message.value = error?.response?.data?.message || Object.values(error?.response?.data?.errors || {})[0]?.[0] || 'Unable to extend reservation.';
  } finally {
    loading.value = false;
  }
};
const openDrawer = async (row) => {
  selectedRow.value = row;
  if (reservedMode.value || activeTab.value === 'ledger') return;
  drawerOpen.value = true;
  drawerLoading.value = true;
  drawerDispatch.value = null;
  try {
    const response = await axios.get(urlWithId(props.endpoints.detail, row.id), { params: { row_type: row.row_type } });
    drawerDispatch.value = response.data.dispatch;
  } catch (error) {
    message.value = error?.response?.data?.message || 'Unable to load dispatch details.';
    drawerOpen.value = false;
  } finally {
    drawerLoading.value = false;
  }
};
// Manual outward (sample, gift, goods sent without a bill) is entered as a Delivery Challan.
const createOutward = () => { window.location.href = '/app/sales/orders?tab=challans&action=create'; };
// Stock is reserved by approving a sales order.
const createReservation = () => { window.location.href = '/app/sales/orders?tab=sales-orders&action=create'; };

watch(() => filterForm.search, debounceNavigate);
watch(() => [filterForm.per_page, filterForm.date_from, filterForm.date_to, filterForm.branch_id, filterForm.warehouse_id, filterForm.customer_id, filterForm.sales_invoice, filterForm.order_number, filterForm.status, filterForm.expiry_status, filterForm.source_type, filterForm.delivery_status, filterForm.transporter, filterForm.vehicle_number, filterForm.reference_type, filterForm.sort, filterForm.direction], () => navigate({ page: 1 }));
</script>

<template>
  <Layout :page="page" :title="title">
    <template #topbar-title>
      <div class="bill-page-title">
        <span>{{ reservedMode ? 'STOCK ALLOCATION' : 'GOODS OUT' }}</span>
        <h1>{{ title }}</h1>
        <p>{{ reservedMode ? 'Allocate stock to orders and customers while keeping physical inventory unchanged until a ledger transaction is posted.' : 'Goods sent to customers, with a bill or without one.' }}</p>
      </div>
    </template>

    <div class="dispatch-page">
      <ActionToolbar>
        <button v-if="reservedMode" type="button" title="Stock is reserved when a sales order is approved" @click="createReservation">New Sales Order</button>
        <button v-else type="button" title="Send goods without a bill (sample, gift, self use) using a Delivery Challan" @click="createOutward">+ Send without bill</button>
        <button type="button" :title="reservedMode ? 'Print reserved stock report' : 'Print selected dispatch report'" @click="printDocument(reservedMode ? 'reservation' : 'dispatch')">Print</button>
        <button type="button" :title="reservedMode ? 'Export reservation data' : 'Export dispatch data'" :disabled="!permissions.export" @click="exportCsv">Export</button>
        <button type="button" :title="reservedMode ? 'Refresh reservations' : 'Refresh dispatch queue'" :disabled="loading" @click="refresh">Refresh</button>
      </ActionToolbar>

      <SummaryCards :cards="summaryCards" @select="(card) => switchTab(card.tab, card)" />

      <FilterFold :values="filterForm"><FilterPanel>
        <template #actions><button type="button" title="Clear all filters" @click="clearFilters">Clear Filters</button></template>
        <label><span>Date From</span><input v-model="filterForm.date_from" type="date" /></label>
        <label><span>Date To</span><input v-model="filterForm.date_to" type="date" /></label>
        <label><span>Branch</span><select v-model="filterForm.branch_id"><option value="">All branches</option><option v-for="branch in references.branches" :key="branch.id" :value="branch.id">{{ branch.name }}</option></select></label>
        <label><span>Warehouse</span><select v-model="filterForm.warehouse_id"><option value="">All warehouses</option><option v-for="warehouse in filteredWarehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option></select></label>
        <div class="picker-field"><PartyPicker v-model="filterForm.customer_id" :parties="references.customers || []" label="Customer" empty-label="All customers" /></div>
        <label v-if="!reservedMode"><span>Sales Invoice</span><input v-model="filterForm.sales_invoice" placeholder="Invoice number" /></label>
        <label v-if="!reservedMode"><span>Order Number</span><input v-model="filterForm.order_number" placeholder="Order number" /></label>
        <label><span>{{ reservedMode ? 'Reservation Status' : 'Dispatch Status' }}</span><select v-model="filterForm.status"><option value="">All statuses</option><option v-for="status in references.statuses || []" :key="status" :value="status">{{ status }}</option></select></label>
        <label v-if="reservedMode"><span>Expiry</span><select v-model="filterForm.expiry_status"><option value="">All expiry</option><option v-for="status in references.expiry_statuses || []" :key="status" :value="status">{{ status }}</option></select></label>
        <label v-if="reservedMode"><span>Source</span><select v-model="filterForm.source_type"><option value="">All sources</option><option v-for="source in references.source_types || []" :key="source" :value="source">{{ source }}</option></select></label>
        <label v-if="!reservedMode"><span>Transporter</span><input v-model="filterForm.transporter" list="transporters" placeholder="Transporter" /><datalist id="transporters"><option v-for="name in references.transporters || []" :key="name" :value="name" /></datalist></label>
        <label v-if="!reservedMode"><span>Vehicle Number</span><input v-model="filterForm.vehicle_number" placeholder="Vehicle no" /></label>
        <label><span>Global Search</span><input v-model="filterForm.search" :placeholder="reservedMode ? 'Order, customer, product, batch' : 'Document no, customer, mobile'" /></label>
      </FilterPanel></FilterFold>

      <section class="bill-ui-card">
        <div class="bill-ui-card-head">
          <div><span>{{ reservedMode ? 'ALLOCATIONS' : 'LIST' }}</span><h2>{{ reservedMode ? 'Reservation Register' : 'Goods Sent' }}</h2></div>
          <div class="dispatch-tabs">
            <button v-for="tab in tabs" :key="tab" type="button" :class="{ active: activeTab === tab }" :title="`Show ${tabLabel(tab)}`" @click="switchTab(tab)">{{ tabLabel(tab) }}</button>
          </div>
        </div>
        <p v-if="message" class="dispatch-message">{{ message }}</p>
        <p class="dispatch-rule">{{ stock_rule }}</p>
        <AppLoadingState v-if="loading" />
        <DispatchTable v-else :columns="tableColumns" :rows="currentRows" :empty-text="reservedMode ? 'No reserved stock records found for the selected filters.' : 'No dispatch records found for the selected filters.'" @open="openDrawer">
          <template #cell-total_quantity="{ value }">{{ qty(value) }}</template>
          <template #cell-reserved_quantity="{ value }">{{ qty(value) }}</template>
          <template #cell-consumed_quantity="{ value }">{{ qty(value) }}</template>
          <template #cell-released_quantity="{ value }">{{ qty(value) }}</template>
          <template #cell-remaining_quantity="{ value }">{{ qty(value) }}</template>
          <template #cell-quantity="{ value }">{{ qty(value) }}</template>
          <template #cell-new_remaining="{ value }">{{ qty(value) }}</template>
          <template #cell-reserved_value="{ value }">Rs. {{ money(value) }}</template>
          <template #cell-quantity_out="{ value }">{{ qty(value) }}</template>
          <template #cell-date="{ value }">{{ date(value) }}</template>
          <template #cell-expiry="{ value }">{{ value ? date(value) : '-' }}</template>
          <template #cell-transaction_type="{ value }">{{ words(value) }}</template>
          <template #cell-number="{ row, value }"><button type="button" class="dispatch-number" @click.stop="openDrawer(row)">{{ value }}</button></template>
          <template #cell-dispatch_status="{ value }"><StatusBadge :status="value" /></template>
          <template #cell-stock_status="{ value }"><StatusBadge :status="value" /></template>
          <template #cell-status="{ value }"><StatusBadge :status="value" /></template>
          <template #actions="{ row }">
            <div class="row-actions">
              <button v-if="!reservedMode && activeTab !== 'ledger'" type="button" title="Open dispatch details" @click="openDrawer(row)">Details</button>
              <RowActionMenu v-if="reservedMode ? ['active','expiring'].includes(activeTab) : activeTab !== 'ledger' && row.row_type === 'challan' && !['delivered','cancelled'].includes(row.dispatch_status)" :open="openActionMenuId === rowActionId(row)" :show-view="false" more-label="More" more-title="Stock operation actions" @toggle="toggleActionMenu(row)" @close="closeActionMenu">
                <button v-if="reservedMode && ['active','expiring'].includes(activeTab)" type="button" title="Extend reservation expiry" @click="extendReservation(row); closeActionMenu()">Extend</button>
                <button v-if="reservedMode && ['active','expiring'].includes(activeTab)" type="button" title="Release reservation" @click="releaseReservation(row); closeActionMenu()">Release</button>
                <button v-if="!reservedMode && row.row_type === 'challan' && ['draft','ready','ready_to_pick','pending'].includes(row.dispatch_status)" type="button" title="Start picking" @click="postWorkflow(row, 'pick', 'Picking started.'); closeActionMenu()">Pick</button>
                <button v-if="!reservedMode && row.row_type === 'challan' && ['picking'].includes(row.dispatch_status)" type="button" title="Mark packed" @click="postWorkflow(row, 'pack', 'Packing completed.'); closeActionMenu()">Pack</button>
                <button v-if="!reservedMode && row.row_type === 'challan' && row.dispatch_status === 'packed'" type="button" title="Post manual stock outward" @click="postWorkflow(row, 'dispatch', 'Manual stock outward posted.'); closeActionMenu()">Post Outward</button>
                <button v-if="!reservedMode && row.row_type === 'challan' && row.dispatch_status === 'dispatched'" type="button" title="Mark delivered" @click="postWorkflow(row, 'deliver', 'Delivery completed.'); closeActionMenu()">Deliver</button>
                <button v-if="!reservedMode && row.row_type === 'challan' && !['dispatched','delivered','cancelled'].includes(row.dispatch_status)" type="button" class="danger" title="Cancel dispatch" @click="postWorkflow(row, 'cancel', 'Dispatch cancelled.'); closeActionMenu()">Cancel</button>
              </RowActionMenu>
            </div>
          </template>
        </DispatchTable>
        <div v-if="(pagination.total || 0) > 0 && (pagination.last_page || 1) > 1" class="dispatch-pagination"><button :disabled="pagination.current_page <= 1" @click="pageTo(pagination.current_page - 1)">Previous</button><span>{{ pagination.from || 0 }}-{{ pagination.to || 0 }} of {{ pagination.total || 0 }}</span><button :disabled="pagination.current_page >= pagination.last_page" @click="pageTo(pagination.current_page + 1)">Next</button></div>
      </section>
      <DispatchDrawer :open="drawerOpen" :loading="drawerLoading" :dispatch="drawerDispatch" @close="drawerOpen = false" />
    </div>
  </Layout>
</template>

<style scoped>
@media(max-width:720px){.bill-ui-card-head{flex-direction:column;align-items:stretch;gap:10px}.dispatch-tabs{flex-wrap:nowrap;overflow-x:auto}.dispatch-tabs button{flex:1 0 auto}}.dispatch-page{padding:4px 0 28px}.dispatch-tabs,.row-actions{display:flex;flex-wrap:wrap;gap:8px}.dispatch-tabs{margin-bottom:12px}.dispatch-tabs button,.row-actions button{padding:7px 14px;color:#344159;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font-size:12px;font-weight:750;cursor:pointer}.dispatch-tabs button.active{color:#fff;background:#142139;border-color:#142139}.row-actions .danger{color:#d23f49;background:#fff3f4;border-color:#ffd6da}.dispatch-message{margin:0 0 10px;padding:10px;border:1px solid #cfe3ff;border-radius:8px;background:#eef6ff;color:#1d4f8f;font-size:12px;font-weight:850}.dispatch-rule{margin:0 0 12px;padding:10px;border:1px solid #e5eaf2;border-radius:8px;background:#f8fafc;color:#536174;font-size:12px;font-weight:750}.dispatch-pagination{justify-content:flex-end;margin-top:12px}.outward-history{margin-top:14px}.dispatch-number{min-height:0;padding:0;color:#2457d6;background:none;border:0;font-size:13px;font-weight:800;cursor:pointer}.row-actions{justify-content:flex-end;flex-wrap:nowrap}
</style>
