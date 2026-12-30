<script setup>
import ProductPicker from '../../Components/Common/ProductPicker.vue';
import PartyPicker from '../../Components/Common/PartyPicker.vue';
import NewEntry from '../../Components/Common/NewEntry.vue';
import { usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { challanItemForm, challanPackPayload, fixedPacksOf, packKey, packName } from '../../Support/challanPacks.js';
import { printDocument } from '../../Support/printDocument.js';
import { computed, onMounted, reactive, ref, watch } from 'vue';
import Layout from '../Layout.vue';
import OrderApi from './OrderApi';
import SearchSelect from '../../Components/Common/SearchSelect.vue';

const props = defineProps({ page: { type: String, default: 'sales' }, title: { type: String, default: 'Order Management' }, initial_tab: { type: String, default: 'sales-orders' } });

const scope = computed(() => ['inventory-orders', 'inventory-inward'].includes(props.page) ? 'purchase' : 'sales');
const today = new Date().toISOString().slice(0, 10);
const tab = ref(new URLSearchParams(window.location.search).get('tab') || props.initial_tab);
// Quotations are made on the Proforma Invoices screen; old links to that tab go there.
if (tab.value === 'quotations') window.location.replace(`${window.location.pathname.split('/sales')[0]}/sales/proforma`);
const loading = ref(false);
const saving = ref(false);
const errors = ref({});
const refs = ref({ customers: [], suppliers: [], branches: [], warehouses: [], products: [] });
const dashboard = ref({});
const reports = ref({});
const salesOrders = ref([]);
const challans = ref([]);
const requisitions = ref([]);
const purchaseOrders = ref([]);
const receipts = ref([]);

const salesOrder = reactive({ branch_id: '', warehouse_id: '', quotation_id: '', customer_id: '', order_date: today, expected_delivery_date: '', order_status: 'draft', shipping: 0, remarks: '', items: [{ product_id: '', ordered_quantity: 1, unit_price: 0, discount_amount: 0, gst_rate: 0 }] });
const challan = reactive({ branch_id: '', warehouse_id: '', challan_date: today, customer_id: '', sales_order_id: '', status: 'draft', vehicle_number: '', transporter_name: '', dispatch_reference: '', tracking_number: '', shipping_cost: 0, remarks: '', items: [{ product_id: '', dispatch_quantity: 1, ordered_quantity: 0, unit_cost: 0, warehouse_location: '' }] });
const requisition = reactive({ branch_id: '', requisition_date: today, department: '', priority: 'normal', required_date: '', status: 'draft', remarks: '', items: [{ product_id: '', quantity: 1, approved_quantity: '', remarks: '' }] });
const purchaseOrder = reactive({ branch_id: '', warehouse_id: '', supplier_id: '', purchase_requisition_id: '', po_date: today, expected_delivery_date: '', status: 'draft', terms_conditions: '', remarks: '', items: [{ product_id: '', ordered_quantity: 1, purchase_rate: 0, gst_rate: 0, remarks: '' }] });
const receipt = reactive({ branch_id: '', warehouse_id: '', purchase_order_id: '', supplier_id: '', receipt_date: today, supplier_challan_number: '', qc_status: 'pending', status: 'draft', remarks: '', items: [{ product_id: '', ordered_quantity: 0, received_quantity: 1, rejected_quantity: 0, damaged_quantity: 0, unit_cost: 0, qc_status: 'pending', warehouse_location: '' }] });

const tabs = ['dashboard', 'sales-orders', 'challans', 'requisitions', 'purchase-orders', 'grn', 'reports'];
// Dashboard: only what belongs to this page, each card opens the list it counts.
const icons = {
    sale: '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
    purchase: '<path d="M5 8h14l-1 12H6z"/><path d="M9 8a3 3 0 0 1 6 0"/>',
    truck: '<path d="M3 7h11v9H3z"/><path d="M14 10h4l3 3v3h-7"/><circle cx="7" cy="18" r="2"/><circle cx="17" cy="18" r="2"/>',
    box: '<path d="m12 3 8 4.5v9L12 21l-8-4.5v-9z"/><path d="m4 7.5 8 4.5 8-4.5M12 12v9"/>',
    clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    list: '<path d="M8 6h12M8 12h12M8 18h12"/><path d="M4 6h.01M4 12h.01M4 18h.01"/>',
    down: '<path d="M12 4v14"/><path d="m6 12 6 6 6-6"/>',
};
const ico = (name) => `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${icons[name] || icons.sale}</svg>`;
const toneOf = (status) => ({ draft: 'wait', pending: 'wait', approved: 'info', processing: 'info', sent: 'info', confirmed: 'info', dispatched: 'ok', delivered: 'ok', received: 'ok', completed: 'ok', reserved: 'ok', cancelled: 'bad', rejected: 'bad', open: 'wait' }[String(status || '').toLowerCase()] || '');
const words = (status) => { const text = String(status || '—').replace(/_/g, ' '); return text.charAt(0).toUpperCase() + text.slice(1); };
// A date sent with a time is in UTC; read plainly it would show the day before.
const localDay = (value) => { const text = String(value || ''); if (!text.includes('T')) return text.slice(0, 10); const at = new Date(text); return Number.isNaN(at.getTime()) ? '' : `${at.getFullYear()}-${String(at.getMonth() + 1).padStart(2, '0')}-${String(at.getDate()).padStart(2, '0')}`; };
const niceDate = (value) => { const [y, m, d] = localDay(value).split('-'); return y && m && d ? `${d}/${m}/${y}` : '—'; };
// The entry form opens itself when the page loads with action=create.
const startNew = (target) => { window.location.href = `${window.location.pathname}?tab=${target}&action=create`; };
const visibleTabs = computed(() => scope.value === 'purchase' ? tabs.filter((t) => !['sales-orders', 'challans'].includes(t)) : tabs.filter((t) => !['requisitions', 'purchase-orders', 'grn'].includes(t)));
const notBilled = computed(() => challans.value.filter((c) => ['dispatched', 'delivered'].includes(c.status) && !c.billed_voucher_id).length);
// Top numbers, what needs doing, and the latest papers: the same layout as the Business Dashboard.
const dashCards = computed(() => {
    const d = dashboard.value || {};
    return scope.value === 'purchase' ? [
        { key: 'po', icon: 'purchase', label: 'Open purchase orders', value: d.pending_purchase_orders || 0, hint: 'Not fully received yet', tab: 'purchase-orders', tone: 'buy' },
        { key: 'grn', icon: 'box', label: 'Goods receipts to finish', value: d.pending_goods_receipt || 0, hint: 'Saved as draft, stock not added', tab: 'grn', tone: 'sale' },
        { key: 'confirm', icon: 'clock', label: 'Waiting for supplier', value: d.pending_supplier_confirmation || 0, hint: 'Supplier has not confirmed', tab: 'purchase-orders', tone: 'out' },
        { key: 'back', icon: 'down', label: 'Back orders', value: d.pending_back_orders || 0, hint: 'Short supply, still to receive', tab: 'reports', tone: 'in' },
    ] : [
        { key: 'orders', icon: 'sale', label: 'Open sales orders', value: d.pending_sales_orders || 0, hint: 'Not fully delivered yet', tab: 'sales-orders', tone: 'sale' },
        { key: 'quote', icon: 'list', label: 'Quotation value', value: `₹${money(d.quotation_value)}`, hint: `${d.pending_quotations || 0} open quotations`, tab: 'sales-orders', tone: 'in' },
        { key: 'dispatch', icon: 'truck', label: 'Challans to send', value: d.pending_dispatch || 0, hint: 'Draft, stock not reduced', tab: 'challans', tone: 'buy' },
        { key: 'back', icon: 'down', label: 'Back orders', value: d.pending_back_orders || 0, hint: 'Short in stock, still to deliver', tab: 'reports', tone: 'out' },
    ];
});
const dashPending = computed(() => {
    const d = dashboard.value || {};
    return scope.value === 'purchase' ? [
        { key: 'a', count: d.pending_goods_receipt || 0, label: 'Goods receipts to finish', hint: 'Add the received goods to stock', tab: 'grn' },
        { key: 'b', count: d.pending_supplier_confirmation || 0, label: 'Orders waiting for the supplier', hint: 'Follow up and mark confirmed', tab: 'purchase-orders' },
        { key: 'c', count: d.pending_purchase_orders || 0, label: 'Purchase orders still open', hint: 'Goods not fully received', tab: 'purchase-orders' },
        { key: 'd', count: d.pending_back_orders || 0, label: 'Back orders', hint: 'Short supply, still to receive', tab: 'reports' },
    ] : [
        { key: 'a', count: d.pending_dispatch || 0, label: 'Challans waiting to be sent', hint: 'Reduce stock when the goods leave', tab: 'challans' },
        { key: 'b', count: notBilled.value, label: 'Challans sent but not billed', hint: 'Use “Create Bill” on each', tab: 'challans' },
        { key: 'c', count: d.pending_sales_orders || 0, label: 'Sales orders still open', hint: 'Reserve stock and deliver', tab: 'sales-orders' },
        { key: 'd', count: d.pending_back_orders || 0, label: 'Back orders', hint: 'Short in stock, still to deliver', tab: 'reports' },
    ];
});
const pendingOpen = computed(() => dashPending.value.filter((row) => row.count).length);
const dashRecent = computed(() => scope.value === 'purchase'
    ? { title: 'Recent Purchase Orders', tab: 'purchase-orders', rows: purchaseOrders.value.slice(0, 5).map((p) => ({ id: p.id, name: p.supplier?.name || '—', sub: `${p.po_number} · ${niceDate(p.po_date || p.created_at)}`, amount: p.grand_total, status: p.status, print: () => printDoc('Purchase Order', p.po_number, p) })) }
    : { title: 'Recent Challans', tab: 'challans', rows: challans.value.slice(0, 5).map((c) => ({ id: c.id, name: c.customer?.customer_name || '—', sub: `${c.challan_number} · ${niceDate(c.challan_date)}`, amount: null, status: c.status, print: () => printDoc('Delivery Challan', c.challan_number, c) })) });
const dashActions = computed(() => scope.value === 'purchase'
    ? [{ label: 'New Purchase Order', icon: 'purchase', tab: 'purchase-orders', main: true }, { label: 'Receive Goods', icon: 'box', tab: 'grn' }, { label: 'New Requisition', icon: 'list', tab: 'requisitions' }]
    : [{ label: 'New Delivery Challan', icon: 'truck', tab: 'challans', main: true }, { label: 'New Sales Order', icon: 'sale', tab: 'sales-orders' }]);
const money = (v) => Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const qty = (v) => Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: 3, maximumFractionDigits: 3 });
const nameOf = (rows, id, key = 'name') => rows.find((r) => Number(r.id) === Number(id))?.[key] || '';
const filteredWarehouses = (branchId) => !branchId ? refs.value.warehouses : refs.value.warehouses.filter((w) => Number(w.branch_id || 0) === Number(branchId));
const capture = (e) => { errors.value = e?.response?.data?.errors || { form: [e?.response?.data?.message || (e?.isAxiosError ? '' : e?.message) || 'Unable to save.'] }; };
const clearErrors = () => { errors.value = {}; };
const addRow = (rows, row) => rows.push({ ...row });
const productChanged = (item, priceKey) => {
    const product = refs.value.products.find((p) => Number(p.id) === Number(item.product_id));
    if (!product) return;
    item.gst_rate = Number(product.gst_rate || 0);
    item.unit_id = product.unit_id || '';
    item[priceKey] = Number(product[priceKey === 'purchase_rate' ? 'purchase_price' : 'selling_price'] || 0);
};

const loadLists = async () => {
    const [so, dc, pr, po, grn] = await Promise.all([
        OrderApi.salesOrders().catch(() => ({ sales_orders: [] })),
        OrderApi.deliveryChallans().catch(() => ({ delivery_challans: [] })),
        OrderApi.requisitions().catch(() => ({ purchase_requisitions: [] })),
        OrderApi.purchaseOrders().catch(() => ({ purchase_orders: [] })),
        OrderApi.goodsReceipts().catch(() => ({ goods_receipts: [] })),
    ]);
    salesOrders.value = so.sales_orders || [];
    challans.value = dc.delivery_challans || [];
    requisitions.value = pr.purchase_requisitions || [];
    purchaseOrders.value = po.purchase_orders || [];
    receipts.value = grn.goods_receipts || [];
    if (scope.value !== 'purchase') await loadChallans(challanPage.value.current_page);
};

const load = async () => {
    loading.value = true;
    try {
        refs.value = await OrderApi.references(scope.value);
        if (!challan.warehouse_id && refs.value.warehouses?.length) { challan.warehouse_id = refs.value.warehouses[0].id; syncChallanBranch(); }
        dashboard.value = await OrderApi.dashboard(scope.value);
        reports.value = await OrderApi.reports(scope.value);
        await loadLists();
    } finally {
        loading.value = false;
    }
};

const run = async (callback) => {
    saving.value = true;
    clearErrors();
    try {
        await callback();
        await load();
    } catch (e) {
        capture(e);
    } finally {
        saving.value = false;
    }
};

const saveSalesOrder = (status) => run(() => OrderApi.saveSalesOrder({ ...salesOrder, order_status: status, items: salesOrder.items.map((i) => ({ ...i })) }));
const approveSalesOrder = (row) => run(() => OrderApi.approveSalesOrder(row.id));
const challanNote = ref('');
const emptyChallanItem = () => ({ product_id: '', dispatch_quantity: 1, ordered_quantity: 0, unit_cost: 0, warehouse_location: '', pack: '', remarks: '' });
const challanProduct = (item) => refs.value.products.find((p) => Number(p.id) === Number(item.product_id));
const challanPacks = (item) => fixedPacksOf(challanProduct(item));
const challanPack = (item) => challanPacks(item).find((pack) => packKey(pack) === item.pack);
const challanUnit = (item) => challanProduct(item)?.unit || '';
const syncChallanBranch = () => { challan.branch_id = refs.value.warehouses.find((w) => Number(w.id) === Number(challan.warehouse_id))?.branch_id || ''; };
const saveChallan = (status) => run(async () => {
    challanNote.value = '';
    const edited = editing.value;
    await OrderApi.saveDeliveryChallan({ ...challan, status, items: challan.items.map((i) => challanPackPayload(i, challanProduct(i))) }, edited?.id);
    // Clear the form so the same goods are not sent twice by mistake.
    clearChallan();
    challanNote.value = edited?.sent ? `${edited.number} changed. Stock has been corrected.` : (status === 'draft' ? 'Draft saved.' : 'Saved. Stock has been reduced.');
});
// The challan open for changes; null while a new one is typed.
const editing = ref(null);
const clearChallan = () => {
    editing.value = null;
    Object.assign(challan, { challan_date: today, customer_id: '', sales_order_id: '', dispatch_reference: '', shipping_cost: 0, remarks: '', vehicle_number: '', transporter_name: '', tracking_number: '', items: [emptyChallanItem()] });
};
const isSent = (row) => ['dispatched', 'delivered'].includes(row.status);
const canEditChallan = (row) => row.status !== 'cancelled' && !row.billed_voucher_id && !(isSent(row) && (row.sales_order_id || (row.items || []).some((i) => i.serial_id)));
const editChallan = (row) => {
    challanNote.value = '';
    clearErrors();
    Object.assign(challan, Object.fromEntries(['branch_id', 'warehouse_id', 'customer_id', 'sales_order_id', 'vehicle_number', 'transporter_name', 'dispatch_reference', 'tracking_number', 'remarks'].map((key) => [key, row[key] ?? ''])),
        { shipping_cost: Number(row.shipping_cost || 0), challan_date: localDay(row.challan_date), items: (row.items || []).map((i) => challanItemForm(i, challanProduct(i))) });
    editing.value = { id: row.id, number: row.challan_number, sent: isSent(row) };
};
const challanItems = (row) => (row.items || []).map((i) => `${i.product?.name || 'Item'} ${i.package_snapshot?.count ? `(${i.package_snapshot.label} × ${i.package_snapshot.count})` : `× ${Number(i.dispatch_quantity)} ${i.product?.unit || ''}`}`.trim());

// The Challans list has its own search and pages; the dashboard keeps counting the latest ones.
const challanSearch = ref(new URLSearchParams(window.location.search).get('search') || '');
const challanRows = ref([]);
const challanPage = ref({ current_page: 1, last_page: 1, total: 0 });
let challanCall = 0;
const loadChallans = async (page = 1) => {
    const call = ++challanCall;
    const data = await OrderApi.deliveryChallans({ page, ...(challanSearch.value.trim() ? { q: challanSearch.value.trim() } : {}) }).catch(() => null);
    if (call !== challanCall || !data) return;
    challanRows.value = data.delivery_challans || [];
    challanPage.value = data.pagination || challanPage.value;
};
let challanTimer = null;
watch(challanSearch, () => { clearTimeout(challanTimer); challanTimer = setTimeout(() => loadChallans(), 350); });
const dispatchChallan = (row) => run(() => OrderApi.dispatchChallan(row.id));
const saveRequisition = (status) => run(() => OrderApi.saveRequisition({ ...requisition, status, items: requisition.items.map((i) => ({ ...i, approved_quantity: i.approved_quantity || i.quantity })) }));
const savePurchaseOrder = (status) => run(() => OrderApi.savePurchaseOrder({ ...purchaseOrder, status, items: purchaseOrder.items.map((i) => ({ ...i })) }));
const confirmPurchaseOrder = (row) => run(() => OrderApi.confirmPurchaseOrder(row.id, { confirmation_status: 'accepted' }));
const saveReceipt = (status) => run(() => OrderApi.saveGoodsReceipt({ ...receipt, status, items: receipt.items.map((i) => ({ ...i })) }));
const receiveGoods = (row) => run(() => OrderApi.receiveGoods(row.id));

const exportCsv = (rows, filename) => {
    const safeRows = rows || [];
    const headers = Object.keys(safeRows[0] || { empty: '' }).filter((h) => typeof safeRows[0]?.[h] !== 'object');
    const csv = [headers.join(','), ...safeRows.map((row) => headers.map((h) => `"${String(row[h] ?? '').replaceAll('"', '""')}"`).join(','))].join('\n');
    const link = document.createElement('a');
    link.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv' }));
    link.download = filename;
    link.click();
};

const inertia = usePage();
// A draft invoice for goods already sent; the invoice screen opens it for rates and posting.
const billChallan = async (row) => {
    try {
        const { data } = await axios.post(`/app/sales/delivery-challans/${row.id}/invoice`);
        window.location.href = `/app/sales/invoices?edit=${data.sale.id}`;
    } catch (error) {
        window.alert(Object.values(error.response?.data?.errors || {})[0]?.[0] || error.response?.data?.message || 'Could not make the bill.');
    }
};
const printDoc = (title, number, record) => printDocument(title, number, record, inertia.props.context?.business?.name);

onMounted(load);
</script>

<template>
    <Layout :page="page" :title="title">
        <template #topbar-title>
            <div class="bill-page-title"><span>ORDER MANAGEMENT</span><h1>{{ title }}</h1><p>Order to dispatch, and requisition to PO to goods receipt.</p></div>
        </template>
        <div class="orders-page">
            <div class="page-toolbar"><button :disabled="loading" @click="load">Refresh</button></div>
            <div class="tabs"><button v-for="t in visibleTabs" :key="t" :class="{ active: tab === t }" @click="tab = t">{{ String(t).replace(/-/g, ' ') }}</button></div>
            <div v-if="errors.form" class="alert">{{ errors.form[0] }}</div>
            <div v-if="Object.keys(errors).length && !errors.form" class="alert">{{ Object.values(errors)[0]?.[0] }}</div>

            <section v-if="tab === 'dashboard'" class="od">
                <div class="od-kpis">
                    <button v-for="card in dashCards" :key="card.key" type="button" class="od-kpi" :class="card.tone" @click="tab = card.tab">
                        <span class="od-ico" v-html="ico(card.icon)"></span>
                        <span class="od-lab">{{ card.label }}</span>
                        <strong>{{ card.value }}</strong>
                        <small>{{ card.hint }}</small>
                    </button>
                </div>
                <div class="od-panel">
                    <h2>What do you want to do?</h2>
                    <div class="od-actions">
                        <button v-for="a in dashActions" :key="a.label" type="button" class="od-act" :class="{ main: a.main }" @click="startNew(a.tab)"><span v-html="ico(a.icon)"></span>{{ a.label }}</button>
                    </div>
                </div>
                <div class="od-cols">
                    <div class="od-panel">
                        <div class="od-head"><h2>Pending Actions</h2><em :class="{ clear: !pendingOpen }">{{ pendingOpen ? `${pendingOpen} need attention` : 'All clear' }}</em></div>
                        <div class="od-pending">
                            <button v-for="row in dashPending" :key="row.key" type="button" class="od-row" :class="{ done: !row.count }" @click="tab = row.tab">
                                <b>{{ row.count }}</b><span><strong>{{ row.label }}</strong><small>{{ row.count ? row.hint : 'Nothing pending' }}</small></span><i aria-hidden="true">›</i>
                            </button>
                        </div>
                    </div>
                    <div class="od-panel">
                        <div class="od-head"><h2>{{ dashRecent.title }}</h2><button type="button" class="od-link" @click="tab = dashRecent.tab">View all</button></div>
                        <ul v-if="dashRecent.rows.length" class="od-recent">
                            <li v-for="row in dashRecent.rows" :key="row.id">
                                <span class="od-main"><strong>{{ row.name }}</strong><small>{{ row.sub }}</small></span>
                                <span class="od-money"><strong v-if="row.amount !== null">₹{{ money(row.amount) }}</strong><span class="ord-badge" :class="toneOf(row.status)">{{ words(row.status) }}</span></span>
                                <button type="button" class="od-print" @click="row.print()">Print</button>
                            </li>
                        </ul>
                        <p v-else-if="!loading" class="od-none">Nothing here yet. Use “What do you want to do?” to make the first one.</p>
                    </div>
                </div>
            </section>


            <section v-if="tab === 'sales-orders'" class="panel">
                <NewEntry label="New Sales Order"><div class="form-grid"><label class="bq-field"><span>Branch</span><select v-model="salesOrder.branch_id"><option value="">Branch</option><option v-for="b in refs.branches" :key="b.id" :value="b.id">{{ b.name }}</option></select></label><label class="bq-field"><span>Warehouse</span><select v-model="salesOrder.warehouse_id"><option value="">Warehouse</option><option v-for="w in filteredWarehouses(salesOrder.branch_id)" :key="w.id" :value="w.id">{{ w.name }}</option></select></label><div class="bq-field picker-field"><PartyPicker v-model="salesOrder.customer_id" :parties="refs.customers" label="Customer" /></div><label class="bq-field"><span>Order date</span><input v-model="salesOrder.order_date" type="date" /></label><label class="bq-field"><span>Expected delivery date</span><input v-model="salesOrder.expected_delivery_date" type="date" /></label><label class="bq-field"><span>Shipping</span><input v-model.number="salesOrder.shipping" type="number" step="0.01" placeholder="Shipping" /></label><label class="bq-field"><span>Remarks</span><textarea v-model="salesOrder.remarks" placeholder="Remarks"></textarea></label></div>
                <div v-for="(item, i) in salesOrder.items" :key="i" class="line-grid"><div class="bq-field picker-field"><ProductPicker v-model="item.product_id" :products="refs.products" label="Product" @selected="productChanged(item, 'unit_price')" /></div><label class="bq-field"><span>Quantity</span><input placeholder="Qty" title="Qty" v-model.number="item.ordered_quantity" type="number" step="0.001" /></label><label class="bq-field"><span>Rate</span><input placeholder="Rate" title="Rate" v-model.number="item.unit_price" type="number" step="0.01" /></label><label class="bq-field"><span>Discount</span><input placeholder="Discount" title="Discount" v-model.number="item.discount_amount" type="number" step="0.01" /></label><label class="bq-field"><span>GST %</span><input placeholder="GST %" title="GST %" v-model.number="item.gst_rate" type="number" step="0.01" /></label><button @click="salesOrder.items.splice(i,1)" :disabled="salesOrder.items.length === 1">Remove</button></div>
                <div class="actions"><button @click="addRow(salesOrder.items, { product_id: '', ordered_quantity: 1, unit_price: 0, discount_amount: 0, gst_rate: 0 })">Add Item</button><button :disabled="saving" @click="saveSalesOrder('draft')">Save Draft</button><button :disabled="saving" @click="saveSalesOrder('approved')">Approve & Reserve</button></div></NewEntry>
                <div class="table-wrapper"><table class="ord-table"><thead><tr><th>No.</th><th>Customer</th><th>Warehouse</th><th class="num">Total</th><th>Status</th><th>Stock reserved</th><th></th></tr></thead><tbody><tr v-if="!loading && !salesOrders.length"><td colspan="7" class="ord-empty">No sales orders yet. Click “+ New Sales Order” to make the first one.</td></tr><tr v-for="o in salesOrders" :key="o.id"><td><b>{{ o.order_number }}</b></td><td>{{ o.customer?.customer_name }}</td><td>{{ o.warehouse?.name }}</td><td class="num"><b>₹{{ money(o.grand_total) }}</b></td><td><span class="ord-badge" :class="toneOf(o.order_status)">{{ words(o.order_status) }}</span></td><td><span class="ord-badge" :class="toneOf(o.reservation_status)">{{ words(o.reservation_status) }}</span></td><td class="ord-act"><button class="ord-main" @click="approveSalesOrder(o)">Reserve</button><button @click="printDoc('Sales Order', o.order_number, o)">Preview / Print</button></td></tr></tbody></table></div>
            </section>

            <section v-if="tab === 'challans'" class="panel">
                <NewEntry :label="editing ? `Edit ${editing.number}` : 'New Delivery Challan'" :editing="editing?.id" @close="editing && clearChallan()"><p v-if="editing?.sent" class="dc-help">These goods have already gone out. When you save, the <strong>old quantity comes back to stock</strong> and the new quantity goes out.</p><p v-else class="dc-help">Send goods out <strong>without a bill</strong> (sample, gift, self use). Choose the party and items, then click <strong>Save &amp; Reduce Stock</strong>.</p>
                <div class="dc-top">
                    <div class="dc-field"><span>1. Party / Customer <b class="req">*</b></span><SearchSelect v-model="challan.customer_id" class="dc-search" label="Customer" :options="refs.customers" option-value-key="id" option-label-key="customer_name" select-placeholder="Type party name" /></div>
                    <label class="dc-field"><span>Date <b class="req">*</b></span><input v-model="challan.challan_date" type="date" /></label>
                    <label class="dc-field"><span>Warehouse <b class="req">*</b></span><select v-model="challan.warehouse_id" @change="syncChallanBranch"><option value="">Select warehouse</option><option v-for="w in refs.warehouses" :key="w.id" :value="w.id">{{ w.name }}</option></select></label>
                    <label class="dc-field"><span>Reason / Remarks</span><input v-model="challan.remarks" list="dc-reasons" placeholder="e.g. Free sample, Gift, Self use" /><datalist id="dc-reasons"><option value="Free sample" /><option value="Gift" /><option value="Self use" /></datalist></label>
                </div>
                <div class="dc-line dc-head"><span>2. Item <b class="req">*</b></span><span>Pack size</span><span>Quantity <b class="req">*</b></span><span></span></div>
                <div v-for="(item, i) in challan.items" :key="i" class="dc-line">
                    <SearchSelect v-model="item.product_id" class="dc-search" label="Item" :options="refs.products" option-value-key="id" option-label-key="name" select-placeholder="Type item name" @update:model-value="item.pack = ''" />
                    <select v-if="challanPacks(item).length" v-model="item.pack" aria-label="Pack size"><option value="" disabled>Choose size</option><option v-for="pack in challanPacks(item)" :key="packKey(pack)" :value="packKey(pack)">{{ packName(pack, challanUnit(item)) }}</option><option value="loose">Loose ({{ challanUnit(item) || 'stock unit' }})</option></select><span v-else class="dc-unit">{{ challanUnit(item) }}</span>
                    <div><input v-model.number="item.dispatch_quantity" type="number" :min="challanPack(item) ? 1 : 0.001" :step="challanPack(item) ? 1 : 'any'" :aria-label="challanPack(item) ? 'Number of packs' : 'Quantity'" /><small v-if="challanPack(item)" class="dc-unit">= {{ Math.round(challanPack(item).quantity * Number(item.dispatch_quantity || 0) * 1000) / 1000 }} {{ challanUnit(item) }}</small></div>
                    <button type="button" :disabled="challan.items.length === 1" @click="challan.items.splice(i,1)">Remove</button>
                    <input v-model="item.remarks" class="dc-detail" maxlength="1000" aria-label="Item detail" placeholder="Item detail: size, packing (printed on the bill)" />
                </div>
                <button type="button" class="dc-add" @click="addRow(challan.items, emptyChallanItem())">+ Add another item</button>
                <details class="dc-more"><summary>Transport details (not required)</summary><div class="form-grid"><label class="bq-field"><span>Vehicle number</span><input v-model="challan.vehicle_number" placeholder="Vehicle number" /></label><label class="bq-field"><span>Transporter</span><input v-model="challan.transporter_name" placeholder="Transporter" /></label><label class="bq-field"><span>Tracking number</span><input v-model="challan.tracking_number" placeholder="Tracking number" /></label></div></details>
                <div v-if="challanNote" class="dc-note">{{ challanNote }}</div>
                <div class="actions"><button v-if="!editing?.sent" :disabled="saving" @click="saveChallan('draft')">Save Draft</button><button class="dc-primary" :disabled="saving" @click="saveChallan('dispatched')">{{ saving ? 'Saving...' : (editing?.sent ? 'Save Changes' : 'Save & Reduce Stock') }}</button></div></NewEntry>
                <input v-model="challanSearch" class="dc-find" type="search" aria-label="Search challans" placeholder="Search challan no., customer, mobile or item" />
                <div class="table-wrapper"><table class="ord-table"><thead><tr><th>No.</th><th>Customer</th><th>Items</th><th v-if="refs.warehouses.length > 1">Warehouse</th><th>Date</th><th>Status</th><th></th></tr></thead><tbody><tr v-if="!loading && !challanRows.length"><td colspan="7" class="ord-empty">{{ challanSearch ? 'No challan matches this search.' : 'No delivery challans yet. Click “+ New Delivery Challan” to send goods without a bill.' }}</td></tr><tr v-for="d in challanRows" :key="d.id"><td><b>{{ d.challan_number }}</b></td><td>{{ d.customer?.customer_name }}</td><td><div v-for="(text, n) in challanItems(d)" :key="n">{{ text }}</div></td><td v-if="refs.warehouses.length > 1">{{ d.warehouse?.name }}</td><td>{{ niceDate(d.challan_date) }}</td><td><span class="ord-badge" :class="toneOf(d.status)">{{ d.status === 'draft' ? 'Draft · stock not reduced' : words(d.status) }}</span></td><td class="ord-act"><button v-if="d.status === 'draft'" class="ord-main" @click="dispatchChallan(d)">Reduce Stock</button><button v-if="canEditChallan(d)" @click="editChallan(d)">Edit</button><button @click="printDoc('Delivery Challan', d.challan_number, d)">Preview / Print</button><button v-if="['dispatched','delivered'].includes(d.status) && !d.billed_voucher_id" class="ord-main" @click="billChallan(d)">Create Bill</button><span v-else-if="d.billed_voucher_id" class="bill-done">Billed</span></td></tr></tbody></table></div>
                <div v-if="challanPage.last_page > 1" class="dc-pages"><button type="button" :disabled="challanPage.current_page <= 1" @click="loadChallans(challanPage.current_page - 1)">Previous</button><span>Page {{ challanPage.current_page }} of {{ challanPage.last_page }}</span><button type="button" :disabled="challanPage.current_page >= challanPage.last_page" @click="loadChallans(challanPage.current_page + 1)">Next</button></div>
            </section>

            <section v-if="tab === 'requisitions'" class="panel">
                <NewEntry label="New Requisition"><div class="form-grid"><label class="bq-field"><span>Branch</span><select v-model="requisition.branch_id"><option value="">Branch</option><option v-for="b in refs.branches" :key="b.id" :value="b.id">{{ b.name }}</option></select></label><label class="bq-field"><span>Requisition date</span><input v-model="requisition.requisition_date" type="date" /></label><label class="bq-field"><span>Department</span><input v-model="requisition.department" placeholder="Department" /></label><label class="bq-field"><span>Priority</span><select v-model="requisition.priority"><option value="low">Low</option><option value="normal">Normal</option><option value="high">High</option><option value="urgent">Urgent</option></select></label><label class="bq-field"><span>Required date</span><input v-model="requisition.required_date" type="date" /></label><label class="bq-field"><span>Remarks</span><textarea v-model="requisition.remarks" placeholder="Remarks"></textarea></label></div>
                <div v-for="(item, i) in requisition.items" :key="i" class="line-grid"><div class="bq-field picker-field"><ProductPicker v-model="item.product_id" :products="refs.products" label="Product" /></div><label class="bq-field"><span>Quantity</span><input placeholder="Qty" title="Qty" v-model.number="item.quantity" type="number" step="0.001" /></label><label class="bq-field"><span>Approved</span><input v-model.number="item.approved_quantity" type="number" step="0.001" placeholder="Approved" /></label><label class="bq-field"><span>Line remarks</span><input v-model="item.remarks" placeholder="Line remarks" /></label><button @click="requisition.items.splice(i,1)" :disabled="requisition.items.length === 1">Remove</button></div>
                <div class="actions"><button @click="addRow(requisition.items, { product_id: '', quantity: 1, approved_quantity: '', remarks: '' })">Add Item</button><button :disabled="saving" @click="saveRequisition('draft')">Save Draft</button><button :disabled="saving" @click="saveRequisition('approved')">Approve</button></div></NewEntry>
                <div class="table-wrapper"><table class="ord-table"><thead><tr><th>No.</th><th>Department</th><th>Priority</th><th>Status</th></tr></thead><tbody><tr v-if="!loading && !requisitions.length"><td colspan="4" class="ord-empty">No requisitions yet. Click “+ New Requisition” to ask for goods to be bought.</td></tr><tr v-for="r in requisitions" :key="r.id"><td><b>{{ r.requisition_number }}</b></td><td>{{ r.department || '—' }}</td><td><span class="ord-badge" :class="r.priority === 'urgent' || r.priority === 'high' ? 'bad' : ''">{{ words(r.priority) }}</span></td><td><span class="ord-badge" :class="toneOf(r.status)">{{ words(r.status) }}</span></td></tr></tbody></table></div>
            </section>

            <section v-if="tab === 'purchase-orders'" class="panel">
                <NewEntry label="New Purchase Order"><div class="form-grid"><label class="bq-field"><span>Branch</span><select v-model="purchaseOrder.branch_id"><option value="">Branch</option><option v-for="b in refs.branches" :key="b.id" :value="b.id">{{ b.name }}</option></select></label><label class="bq-field"><span>Warehouse</span><select v-model="purchaseOrder.warehouse_id"><option value="">Warehouse</option><option v-for="w in filteredWarehouses(purchaseOrder.branch_id)" :key="w.id" :value="w.id">{{ w.name }}</option></select></label><div class="bq-field picker-field"><PartyPicker v-model="purchaseOrder.supplier_id" :parties="refs.suppliers" label="Supplier" /></div><label class="bq-field"><span>PO date</span><input v-model="purchaseOrder.po_date" type="date" /></label><label class="bq-field"><span>Expected delivery date</span><input v-model="purchaseOrder.expected_delivery_date" type="date" /></label><label class="bq-field"><span>Terms</span><textarea v-model="purchaseOrder.terms_conditions" placeholder="Terms"></textarea></label><label class="bq-field"><span>Remarks</span><textarea v-model="purchaseOrder.remarks" placeholder="Remarks"></textarea></label></div>
                <div v-for="(item, i) in purchaseOrder.items" :key="i" class="line-grid"><div class="bq-field picker-field"><ProductPicker v-model="item.product_id" :products="refs.products" label="Product" @selected="productChanged(item, 'purchase_rate')" /></div><label class="bq-field"><span>Quantity</span><input placeholder="Qty" title="Qty" v-model.number="item.ordered_quantity" type="number" step="0.001" /></label><label class="bq-field"><span>Rate</span><input placeholder="Rate" title="Rate" v-model.number="item.purchase_rate" type="number" step="0.01" /></label><label class="bq-field"><span>GST %</span><input placeholder="GST %" title="GST %" v-model.number="item.gst_rate" type="number" step="0.01" /></label><label class="bq-field"><span>Remarks</span><input v-model="item.remarks" placeholder="Remarks" /></label><button @click="purchaseOrder.items.splice(i,1)" :disabled="purchaseOrder.items.length === 1">Remove</button></div>
                <div class="actions"><button @click="addRow(purchaseOrder.items, { product_id: '', ordered_quantity: 1, purchase_rate: 0, gst_rate: 0, remarks: '' })">Add Item</button><button :disabled="saving" @click="savePurchaseOrder('draft')">Save Draft</button><button :disabled="saving" @click="savePurchaseOrder('sent')">Send</button></div></NewEntry>
                <div class="table-wrapper"><table class="ord-table"><thead><tr><th>No.</th><th>Supplier</th><th class="num">Total</th><th>Status</th><th>Goods received</th><th></th></tr></thead><tbody><tr v-if="!loading && !purchaseOrders.length"><td colspan="6" class="ord-empty">No purchase orders yet. Click “+ New Purchase Order” to order from a supplier.</td></tr><tr v-for="p in purchaseOrders" :key="p.id"><td><b>{{ p.po_number }}</b></td><td>{{ p.supplier?.name }}</td><td class="num"><b>₹{{ money(p.grand_total) }}</b></td><td><span class="ord-badge" :class="toneOf(p.status)">{{ words(p.status) }}</span></td><td><span class="ord-badge" :class="p.receipt_status === 'received' ? 'ok' : 'wait'">{{ words(p.receipt_status) }}</span></td><td class="ord-act"><button class="ord-main" @click="confirmPurchaseOrder(p)">Confirm</button><button @click="printDoc('Purchase Order', p.po_number, p)">Preview / Print</button></td></tr></tbody></table></div>
            </section>

            <section v-if="tab === 'grn'" class="panel">
                <NewEntry label="Receive Goods"><div class="form-grid"><label class="bq-field"><span>Branch</span><select v-model="receipt.branch_id"><option value="">Branch</option><option v-for="b in refs.branches" :key="b.id" :value="b.id">{{ b.name }}</option></select></label><label class="bq-field"><span>Warehouse</span><select v-model="receipt.warehouse_id"><option value="">Warehouse</option><option v-for="w in filteredWarehouses(receipt.branch_id)" :key="w.id" :value="w.id">{{ w.name }}</option></select></label><div class="bq-field picker-field"><PartyPicker v-model="receipt.supplier_id" :parties="refs.suppliers" label="Supplier" /></div><label class="bq-field"><span>Receipt date</span><input v-model="receipt.receipt_date" type="date" /></label><label class="bq-field"><span>Supplier challan</span><input v-model="receipt.supplier_challan_number" placeholder="Supplier challan" /></label><label class="bq-field"><span>Quality check</span><select v-model="receipt.qc_status"><option value="pending">Pending</option><option value="passed">Passed</option><option value="failed">Failed</option><option value="partial">Partial</option></select></label><label class="bq-field"><span>Remarks</span><textarea v-model="receipt.remarks" placeholder="Remarks"></textarea></label></div>
                <div v-for="(item, i) in receipt.items" :key="i" class="line-grid"><div class="bq-field picker-field"><ProductPicker v-model="item.product_id" :products="refs.products" label="Product" /></div><label class="bq-field"><span>Received Qty</span><input placeholder="Received Qty" title="Received Qty" v-model.number="item.received_quantity" type="number" step="0.001" /></label><label class="bq-field"><span>Rejected quantity</span><input v-model.number="item.rejected_quantity" type="number" step="0.001" /></label><label class="bq-field"><span>Damaged quantity</span><input v-model.number="item.damaged_quantity" type="number" step="0.001" /></label><label class="bq-field"><span>Unit cost</span><input v-model.number="item.unit_cost" type="number" step="0.01" /></label><label class="bq-field"><span>Location</span><input v-model="item.warehouse_location" placeholder="Location" /></label><button @click="receipt.items.splice(i,1)" :disabled="receipt.items.length === 1">Remove</button></div>
                <div class="actions"><button @click="addRow(receipt.items, { product_id: '', ordered_quantity: 0, received_quantity: 1, rejected_quantity: 0, damaged_quantity: 0, unit_cost: 0, qc_status: 'pending', warehouse_location: '' })">Add Item</button><button :disabled="saving" @click="saveReceipt('draft')">Save Draft</button><button :disabled="saving" @click="saveReceipt('received')">Receive</button></div></NewEntry>
                <div class="table-wrapper"><table class="ord-table"><thead><tr><th>No.</th><th>Supplier</th><th>Warehouse</th><th>Date</th><th>Status</th><th></th></tr></thead><tbody><tr v-if="!loading && !receipts.length"><td colspan="6" class="ord-empty">No goods receipts yet. Click “+ Receive Goods” when a supplier's goods arrive.</td></tr><tr v-for="g in receipts" :key="g.id"><td><b>{{ g.grn_number }}</b></td><td>{{ g.supplier?.name }}</td><td>{{ g.warehouse?.name }}</td><td>{{ niceDate(g.receipt_date) }}</td><td><span class="ord-badge" :class="toneOf(g.status)">{{ g.status === 'draft' ? 'Draft · stock not added' : words(g.status) }}</span></td><td class="ord-act"><button v-if="g.status === 'draft'" class="ord-main" @click="receiveGoods(g)">Receive</button><button @click="printDoc('Goods Receipt Note', g.grn_number, g)">Preview / Print</button></td></tr></tbody></table></div>
            </section>

            <section v-if="tab === 'reports'" class="panel">
                <div class="actions"><button @click="exportCsv(reports.quotation_report, 'quotation-report.csv')">Export Quotations</button><button @click="exportCsv(reports.sales_order_report, 'sales-order-report.csv')">Export Sales Orders</button><button @click="exportCsv(reports.purchase_order_report, 'purchase-order-report.csv')">Export Purchase Orders</button><button @click="exportCsv(reports.back_order_report, 'back-order-report.csv')">Export Back Orders</button></div>
                <div class="dash-grid rep-cards"><div class="dash-card ok"><strong>{{ reports.quotation_conversion_percent || 0 }}%</strong><b>Quotation conversion</b><small>Quotations that became orders</small></div><div class="dash-card"><strong>{{ reports.order_fulfillment_percent || 0 }}%</strong><b>Order fulfilment</b><small>Ordered goods already delivered</small></div></div>
                <h3 class="ord-sub">Back orders — goods still to deliver</h3>
                <div class="table-wrapper"><table class="ord-table"><thead><tr><th>Came from</th><th>Product</th><th class="num">Pending</th><th>Status</th></tr></thead><tbody><tr v-if="!loading && !(reports.back_order_report || []).length"><td colspan="4" class="ord-empty">No back orders. Everything ordered has stock.</td></tr><tr v-for="b in reports.back_order_report" :key="b.id"><td>{{ words(b.source_type) }}</td><td>{{ nameOf(refs.products, b.product_id) }}</td><td class="num"><b>{{ qty(b.pending_quantity) }}</b></td><td><span class="ord-badge" :class="toneOf(b.status)">{{ words(b.status) }}</span></td></tr></tbody></table></div>
            </section>
        </div>
    </Layout>
</template>

<style scoped>
.bill-done{padding:4px 10px;color:#15803d;background:#e7f8ef;border-radius:999px;font-size:11px;font-weight:800}
.req{color:#dc2626;font-weight:900}.dc-help{margin:0 0 14px;padding:10px 12px;color:#1d4ed8;background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;font-size:12px}.dc-top{display:grid;grid-template-columns:2fr 1fr 1fr 1.4fr;gap:12px;margin-bottom:14px}.dc-field{display:grid;gap:6px;align-content:start}.dc-field>span,.dc-head span{color:#344159;font-size:12px;font-weight:800}.dc-search :deep(.search-select-label){display:none}.dc-line{display:grid;grid-template-columns:minmax(0,1fr) 170px 120px 90px;gap:10px;align-items:start;margin-bottom:8px}.dc-line input,.dc-line select{width:100%}.dc-unit{display:block;padding:4px 2px;color:#5f6d82;font-size:12px}.dc-add{margin-bottom:10px}.dc-more{margin:8px 0}.dc-more summary{cursor:pointer;color:#2457d6;font-size:12px;font-weight:800;margin-bottom:8px}.dc-note{margin:8px 0;padding:10px;color:#166534;background:#f0fdf4;border-radius:8px;font-size:12px}.dc-primary{color:#fff!important;background:#2457d6!important;border-color:#2457d6!important}@media(max-width:900px){.dc-top{grid-template-columns:1fr}.dc-line{grid-template-columns:minmax(0,1fr) 90px 80px}.dc-line .dc-search{grid-column:1/-1}.dc-head{display:none}}
.orders-page{padding:4px 0 28px}.page-heading,.tabs,.actions{display:flex;align-items:center;gap:12px}.page-heading{justify-content:space-between;margin-bottom:18px}.page-heading span{color:#2457d6;font-size:10px;font-weight:800;letter-spacing:1.2px}.page-heading h1{margin:0;color:#142139}.page-heading p{margin:6px 0 0;color:#758197;font-size:13px}.tabs button{text-transform:capitalize}.tabs{flex-wrap:wrap;margin-bottom:14px}.tabs button.active{background:#173b77;color:#fff;border-color:#173b77}.panel{margin-bottom:18px;padding:18px;background:#fff;border:1px solid #dfe6ef;border-radius:8px}.cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}.cards div{padding:14px;border:1px solid #edf1f5;border-radius:8px}.cards span{display:block;color:#69758a;font-size:11px}.cards strong{display:block;margin-top:6px;color:#142139;font-size:18px}.form-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-bottom:14px}.line-grid{display:grid;grid-template-columns:minmax(0,2fr) repeat(4,minmax(0,.8fr)) auto;gap:8px;align-items:center;margin-bottom:8px}.actions{justify-content:flex-end;flex-wrap:wrap;margin:12px 0}input,select,textarea,button{min-height:38px;padding:8px 10px;color:#344159;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font-size:12px}textarea{min-height:38px}button{font-weight:750;cursor:pointer}.alert{padding:10px 12px;margin-bottom:12px;border-radius:8px;background:#fff4f4;color:#b42318;border:1px solid #ffd5d5;font-size:12px}.table-wrapper{overflow-x:auto}table{width:100%;border-collapse:collapse;margin-top:12px}th,td{padding:11px 10px;border-bottom:1px solid #edf1f5;text-align:left;white-space:nowrap;font-size:12px}th{color:#69758a;background:#f8fafc;font-size:10px;text-transform:uppercase}@media(max-width:1000px){.cards,.form-grid,.line-grid{grid-template-columns:1fr}.page-heading{align-items:stretch;flex-direction:column}}
/* Long dropdown texts must not stretch the page on a phone. */
.form-grid>*{min-width:0}.form-grid select,.form-grid input,.form-grid textarea{max-width:100%;min-width:0}
@media(max-width:700px){.form-grid{grid-template-columns:minmax(0,1fr)!important}}
.line-grid>*{min-width:0;max-width:100%}
@media(max-width:700px){.line-grid{grid-template-columns:repeat(2,minmax(0,1fr))!important}.line-grid select{grid-column:1/-1}}
.dc-line .dc-detail{grid-column:1/-1;min-height:38px;font-size:13px}

.dash{margin-bottom:18px}.dash-actions{display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin-bottom:14px}.dash-actions>span{color:#475569;font-size:13px;font-weight:800}
.dash-new{min-height:42px;padding:9px 18px;color:#fff;background:#2457d6;border:0;border-radius:10px;font-size:14px;font-weight:800;cursor:pointer}
.dash-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:14px}
.dash-card{display:grid;gap:4px;align-content:start;padding:18px;text-align:left;background:#fff;border:1px solid #dfe6ef;border-left:5px solid #2457d6;border-radius:12px;cursor:pointer;transition:box-shadow .15s,transform .15s}
.dash-card:hover{box-shadow:0 8px 22px rgba(20,33,57,.1);transform:translateY(-1px)}
.dash-card strong{color:#142139;font-size:34px;line-height:1.1;font-weight:900}.dash-card b{color:#1f2d46;font-size:15px}.dash-card small{color:#64748b;font-size:13px;line-height:1.4}.dash-card em{margin-top:6px;color:#2457d6;font-size:13px;font-style:normal;font-weight:800}
.dash-card.warn{border-left-color:#f59e0b}.dash-card.bad{border-left-color:#dc2626}.dash-card.ok{border-left-color:#16a34a}
.dash-card.zero strong{color:#94a3b8}.dash-card.zero em{color:#94a3b8;font-weight:600}

.orders-page .tabs{gap:8px;margin-bottom:16px}.orders-page .tabs button{min-height:40px;padding:8px 18px;font-size:14px;font-weight:800}
.orders-page .panel{padding:20px;border-radius:12px}
.dc-find{width:100%;max-width:440px;min-height:40px;margin:4px 0 12px;padding:8px 12px;border:1px solid #d8e0eb;border-radius:8px}.dc-pages{display:flex;align-items:center;justify-content:center;gap:14px;margin-top:12px}
.ord-table{width:100%;border-collapse:collapse;font-size:14px}.ord-table th{padding:10px 12px;color:#64748b;background:#f6f8fb;font-size:11px;text-align:left;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap}.ord-table td{padding:12px;border-top:1px solid #edf1f7;vertical-align:middle}.ord-table .num{text-align:right}.ord-table tbody tr:hover td{background:#fafcff}
.ord-empty{padding:34px 12px!important;color:#64748b;text-align:center;font-size:14px}
.ord-badge{display:inline-block;padding:4px 11px;border-radius:999px;color:#475569;background:#eef2f7;font-size:12px;font-weight:800;white-space:nowrap}.ord-badge.ok{color:#0f6a41;background:#e5f7ed}.ord-badge.wait{color:#9a5b00;background:#fff3dc}.ord-badge.info{color:#1d4ed8;background:#e8f0ff}.ord-badge.bad{color:#b02a34;background:#fdecee}
.ord-act{text-align:right;white-space:nowrap}.ord-act>*{margin-left:8px}.ord-act button{min-height:36px;padding:6px 14px;font-size:13px;font-weight:700;white-space:nowrap}.ord-act .ord-main{color:#fff;background:#2457d6;border-color:#2457d6}
.ord-sub{margin:20px 0 10px;color:#1f2d46;font-size:15px}.rep-cards{margin:16px 0}.rep-cards .dash-card{cursor:default}.rep-cards .dash-card:hover{transform:none;box-shadow:none}
@media(max-width:700px){.ord-table thead{display:none}.ord-table,.ord-table tbody,.ord-table tr,.ord-table td{display:block}.ord-table tr{margin-bottom:10px;padding:8px 4px;border:1px solid #e3e9f2;border-radius:10px}.ord-table td{padding:5px 12px;border:0}.ord-table .num{text-align:left}.ord-act{text-align:left;padding-top:8px!important}.ord-act>*{margin:0 8px 6px 0}.ord-empty{border:0}}

.od{display:grid;gap:16px;margin-bottom:18px;color:#17233b}
.od-panel{min-width:0;padding:18px;background:#fff;border:1px solid #e3e9f2;border-radius:14px}.od-panel h2{margin:0 0 14px;font-size:16px;font-weight:800}.od-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px}.od-head h2{margin:0}
.od-head em{padding:3px 10px;color:#b54708;background:#fff4e5;border-radius:999px;font-size:12px;font-style:normal;font-weight:700}.od-head em.clear{color:#168757;background:#eaf8f1}.od-link{padding:0;color:#2457d6;background:none;border:0;font-size:13px;font-weight:700;cursor:pointer}
.od-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px}
.od-kpi{display:grid;grid-template-columns:40px minmax(0,1fr);column-gap:12px;align-items:center;padding:18px;text-align:left;background:#fff;border:1px solid #e3e9f2;border-radius:14px;cursor:pointer;transition:box-shadow .15s,transform .15s}.od-kpi:hover{box-shadow:0 10px 26px rgba(15,34,66,.1);transform:translateY(-1px)}
.od-ico{grid-row:span 2;display:grid;place-items:center;width:40px;height:40px;border-radius:12px}.od-ico :deep(svg){width:20px;height:20px}
.od-lab{color:#667085;font-size:13px;font-weight:700}.od-kpi strong{font-size:23px;font-weight:800;line-height:1.25;overflow-wrap:anywhere}.od-kpi small{grid-column:1/-1;margin-top:10px;color:#758197;font-size:12px}
.od-kpi.in .od-ico{color:#168757;background:#e7f7ef}.od-kpi.in strong{color:#12704a}.od-kpi.out .od-ico{color:#c4323d;background:#fdecee}.od-kpi.out strong{color:#b02a34}.od-kpi.sale .od-ico{color:#2457d6;background:#eaf1ff}.od-kpi.buy .od-ico{color:#b45309;background:#fff3e0}
.od-actions{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px}
.od-act{display:grid;justify-items:center;gap:8px;padding:14px 8px;color:#17233b;background:#fff;border:1px solid #e3e9f2;border-radius:12px;font-size:13px;font-weight:700;cursor:pointer;transition:border-color .15s,background .15s}.od-act:hover{border-color:#2457d6;background:#f5f8ff}
.od-act span{display:grid;place-items:center;width:42px;height:42px;color:#2457d6;background:#eaf1ff;border-radius:50%}.od-act span :deep(svg){width:21px;height:21px}
.od-act.main{color:#fff;background:#2457d6;border-color:#2457d6}.od-act.main:hover{background:#1d49b8}.od-act.main span{color:#2457d6;background:#fff}
.od-cols{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;align-items:stretch}
.od-pending{display:grid;gap:8px}.od-row{display:grid;grid-template-columns:52px minmax(0,1fr) 12px;align-items:center;gap:10px;padding:10px 12px;text-align:left;background:#fff;border:1px solid #e8edf5;border-radius:10px;cursor:pointer}.od-row:hover{border-color:#2457d6;background:#f5f8ff}
.od-row b{color:#b54708;font-size:17px;font-weight:800;text-align:center}.od-row span{display:grid}.od-row strong{font-size:13px}.od-row small{color:#758197;font-size:11px}.od-row i{color:#98a2b3;font-size:18px;font-style:normal}.od-row.done b{color:#168757}
.od-recent{margin:0;padding:0;list-style:none}.od-recent li{display:grid;grid-template-columns:minmax(0,1fr) auto auto;align-items:center;gap:12px;padding:11px 0;border-bottom:1px solid #eef2f7}.od-recent li:last-child{border-bottom:0}
.od-main{display:grid;min-width:0}.od-main strong{overflow:hidden;font-size:13px;text-overflow:ellipsis;white-space:nowrap}.od-main small{color:#758197;font-size:11px}.od-money{display:grid;justify-items:end;gap:3px;font-size:13px}
.od-print{padding:5px 12px;color:#2457d6;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer}.od-none{margin:0;padding:18px 0;color:#758197;font-size:13px;text-align:center}
@media(max-width:1100px){.od-cols{grid-template-columns:minmax(0,1fr)}}
@media(max-width:600px){.od-kpis{grid-template-columns:1fr}.od-actions{grid-template-columns:repeat(2,minmax(0,1fr))}.od-row{grid-template-columns:44px minmax(0,1fr) 12px}}
</style>
