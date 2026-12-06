<script setup>
import { closeSuggestions } from '../../Support/closeSuggestions.js';
import AppLoadingState from '../../Components/Common/AppLoadingState.vue';
import { formatDate } from '../../Support/dateFormat.js';
import { computed, nextTick, onMounted, onUnmounted, reactive, ref } from 'vue';
import Layout from '../Layout.vue';
import SalesApi from './SalesApi';
import FilterCard from '../../Components/Billing/FilterCard.vue';
import SummaryCard from '../../Components/Billing/SummaryCard.vue';
import RowActionMenu from '../../Components/Common/RowActionMenu.vue';

const props = defineProps({ page: { type: String, default: 'sales-returns' }, title: { type: String, default: 'Sales Returns' } });

const today = new Date().toISOString().slice(0, 10);
const returns = ref([]);
const references = ref({ customers: [], branches: [], warehouses: [], payment_methods: [] });
const invoiceSearch = ref('');
const invoiceResults = ref([]);
closeSuggestions('.return-search-results', () => { invoiceResults.value = []; });
const selectedInvoice = ref(null);
const invoiceItems = ref([]);
const returnProductSearch = ref('');
const loading = ref(false);
const saving = ref(false);
const savingAction = ref('');
const errors = ref({});
const invoiceSearchRef = ref(null);
const refundPanelRef = ref(null);
const lastReturn = ref(null);
const openActionMenuId = ref(null);
const activeTab = ref('entry');
let invoiceSearchTimer = null;

const pagination = ref({ current_page: 1, last_page: 1, total: 0, from: 0, to: 0 });
const filters = reactive({ search: '', status: '', return_type: '', settlement_type: '', date_from: '', date_to: '', customer_id: '', branch_id: '', warehouse_id: '' });
const form = reactive({
  id: null,
  return_type: 'against_sale',
  sales_voucher_id: '',
  customer_id: '',
  branch_id: '',
  warehouse_id: '',
  return_date: today,
  tax_type: 'intrastate',
  place_of_supply_state_id: '',
  settlement_type: 'customer_credit',
  reason: '',
  remarks: '',
  items: [],
  refunds: [],
});

const shortcuts = [
  { key: 'F1', label: 'New Return' },
  { key: 'F2', label: 'Original Invoice' },
  { key: 'F3', label: 'Settlement' },
  { key: 'F4', label: 'Save Draft' },
  { key: 'F6', label: 'Credit Note' },
];
const conditionOptions = [
  { value: 'good', label: 'Saleable' },
  { value: 'damaged', label: 'Damaged' },
  { value: 'expired', label: 'Expired' },
  { value: 'opened', label: 'Open Box' },
  { value: 'defective', label: 'Defective' },
];
const restockOptions = [
  { value: 'restock', label: 'Return to Stock' },
  { value: 'damaged_stock', label: 'Damaged Stock' },
  { value: 'expired_stock', label: 'Expired Stock' },
  { value: 'quarantine_stock', label: 'Quarantine / Inspect' },
  { value: 'non_restockable', label: 'Do Not Restock' },
  { value: 'scrap', label: 'Scrap' },
  { value: 'vendor_return', label: 'Vendor Return' },
];
const reasonOptions = ['Wrong Item', 'Damaged', 'Expired', 'Customer Changed Mind', 'Quality Issue', 'Other'];
const refundOptions = [
  { key: 'adjustment', label: 'Adjust Invoice Balance', settlement: 'invoice_adjustment' },
  { key: 'cash', label: 'Cash', settlement: 'cash_refund' },
  { key: 'upi', label: 'UPI', settlement: 'upi_refund' },
  { key: 'card', label: 'Card', settlement: 'card_refund' },
  { key: 'bank', label: 'Bank Transfer', settlement: 'bank_refund' },
  { key: 'credit', label: 'Customer Credit', settlement: 'customer_credit' },
];

const toggleActionMenu = (row) => {
  openActionMenuId.value = openActionMenuId.value === row.id ? null : row.id;
};
const closeActionMenu = () => {
  openActionMenuId.value = null;
};

const filteredWarehouses = computed(() => !form.branch_id ? references.value.warehouses || [] : (references.value.warehouses || []).filter((w) => Number(w.branch_id || 0) === Number(form.branch_id)));
const selectedCustomer = computed(() => (references.value.customers || []).find((c) => Number(c.id) === Number(form.customer_id)));
const selectedWarehouse = computed(() => (references.value.warehouses || []).find((w) => Number(w.id) === Number(form.warehouse_id)));
const paymentMethods = computed(() => references.value.payment_methods || []);
const activeRefundLabel = computed(() => refundOptions.find((option) => option.settlement === form.settlement_type)?.label || 'Customer Credit');
const invoiceBalance = computed(() => toNumber(selectedInvoice.value?.balance_amount ?? selectedInvoice.value?.balance ?? 0));
const selectedCustomerLabel = computed(() => selectedInvoice.value?.customer || selectedCustomer.value?.customer_name || 'Walk-in Customer');
const returnItemKey = (item) => `${Number(item.sales_item_id)}-${Number(item.batch_id || 0)}`;
const selectedReturnItemKeys = computed(() => new Set(form.items.map((item) => returnItemKey(item))));
const returnableInvoiceItems = computed(() => invoiceItems.value.filter((item) => !selectedReturnItemKeys.value.has(returnItemKey(item))));
const returnableBatchCount = computed(() => returnableInvoiceItems.value.length);
const selectedBatchCount = computed(() => form.items.length);
const filteredInvoiceItems = computed(() => {
  const term = returnProductSearch.value.trim().toLowerCase();
  const source = returnableInvoiceItems.value;
  if (!term) return source.slice(0, 8);

  return source.filter((item) => [item.product, item.sku, item.barcode, item.hsn_code, item.variant, item.batch]
    .some((value) => String(value || '').toLowerCase().includes(term))).slice(0, 12);
});

const formatMoney = (value) => `₹${Number(value || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
const toNumber = (value) => Number(value || 0);
const ratio = (item) => toNumber(item.sold_quantity) > 0 ? toNumber(item.quantity) / toNumber(item.sold_quantity) : 0;
const itemAmount = (item) => {
  return toNumber(item.line_total) * ratio(item);
};
const itemTax = (item) => {
  return (toNumber(item.cgst_amount) + toNumber(item.sgst_amount) + toNumber(item.igst_amount) + toNumber(item.cess_amount)) * ratio(item);
};
const totals = computed(() => {
  const returnAmount = form.items.reduce((sum, item) => sum + itemAmount(item), 0);
  const discountAdjustment = form.items.reduce((sum, item) => sum + toNumber(item.discount_amount) * ratio(item), 0);
  const gstAdjustment = form.items.reduce((sum, item) => sum + itemTax(item), 0);
  const rounded = Math.round(returnAmount);
  const refundAmount = form.refunds.reduce((sum, refund) => sum + toNumber(refund.amount), 0);
  const balanceAdjustment = form.settlement_type === 'invoice_adjustment' ? Math.min(invoiceBalance.value, Math.max(0, rounded - refundAmount)) : 0;
  const customerCredit = form.settlement_type === 'customer_credit' ? Math.max(0, rounded - refundAmount) : Math.max(0, rounded - refundAmount - balanceAdjustment);
  return {
    returnAmount: rounded,
    discountAdjustment,
    gstAdjustment,
    refundAmount,
    customerCredit,
    balanceAdjustment,
  };
});
const summaryRows = computed(() => [
  { label: 'Return Amount', value: formatMoney(totals.value.returnAmount) },
  { label: 'Discount Adjustment', value: formatMoney(totals.value.discountAdjustment) },
  { label: 'GST Adjustment', value: formatMoney(totals.value.gstAdjustment) },
  { label: 'Refund Amount', value: formatMoney(totals.value.refundAmount) },
  { label: 'Customer Credit', value: formatMoney(totals.value.customerCredit) },
  { label: 'Balance Adjustment', value: formatMoney(totals.value.balanceAdjustment), grand: true },
]);

const loadReferences = async () => { references.value = await SalesApi.returnReferences(); };
const loadReturns = async (page = 1) => {
  loading.value = true;
  try {
    const response = await SalesApi.salesReturns({ ...filters, page });
    returns.value = response.returns || [];
    pagination.value = response.pagination || pagination.value;
  } finally {
    loading.value = false;
  }
};
const reset = () => {
  Object.assign(form, { id: null, return_type: 'against_sale', sales_voucher_id: '', customer_id: '', branch_id: '', warehouse_id: '', return_date: today, tax_type: 'intrastate', place_of_supply_state_id: '', settlement_type: 'customer_credit', reason: '', remarks: '', items: [], refunds: [] });
  selectedInvoice.value = null;
  invoiceItems.value = [];
  returnProductSearch.value = '';
  invoiceSearch.value = '';
  invoiceResults.value = [];
  errors.value = {};
  lastReturn.value = null;
};
const searchInvoices = () => {
  window.clearTimeout(invoiceSearchTimer);
  invoiceSearchTimer = window.setTimeout(async () => {
    if (invoiceSearch.value.trim().length < 2) { invoiceResults.value = []; return; }
    invoiceResults.value = await SalesApi.searchReturnInvoices(invoiceSearch.value.trim(), { customer_id: form.customer_id, branch_id: form.branch_id, warehouse_id: form.warehouse_id });
  }, 220);
};
const selectInvoice = async (invoice) => {
  selectedInvoice.value = invoice;
  form.sales_voucher_id = invoice.id;
  form.customer_id = invoice.customer_id || '';
  form.branch_id = invoice.branch_id || '';
  form.warehouse_id = invoice.warehouse_id || '';
  form.tax_type = invoice.tax_type || 'intrastate';
  form.place_of_supply_state_id = invoice.place_of_supply_state_id || '';
  form.settlement_type = invoice.payment_status === 'paid' ? 'customer_credit' : 'invoice_adjustment';
  invoiceItems.value = (await SalesApi.salesReturnItems(invoice.id)).map((item) => ({ ...item, return_reason: item.return_reason || form.reason || 'Wrong Item' }));
  form.items = [];
  form.refunds = [];
  returnProductSearch.value = '';
  invoiceSearch.value = invoice.invoice_number;
  invoiceResults.value = [];
};
const addReturnItem = (item) => {
  if (selectedReturnItemKeys.value.has(returnItemKey(item))) return;
  const available = toNumber(item.available_quantity);
  form.items.push({
    ...item,
    quantity: available >= 1 ? 1 : available,
    return_reason: form.reason || item.return_reason || 'Wrong Item',
    condition_status: item.condition_status || 'good',
    restock_status: item.restock_status || 'restock',
  });
  returnProductSearch.value = '';
};
const removeItem = (index) => form.items.splice(index, 1);
const setRefundMethod = (option) => {
  if (option.key === 'adjustment' && invoiceBalance.value <= 0) {
    alert('Invoice balance adjustment is available only when the original invoice has outstanding balance.');
    return;
  }
  form.settlement_type = option.settlement;
  if (['credit', 'adjustment'].includes(option.key)) {
    form.refunds = [];
    return;
  }
  const method = paymentMethods.value.find((m) => String(m.type || '').toLowerCase().includes(option.key) || String(m.name || '').toLowerCase().includes(option.key)) || paymentMethods.value[0];
  if (!method) return;
  form.refunds = [{ payment_method_id: method.id, amount: totals.value.returnAmount, refund_date: today, reference_number: '', notes: option.label }];
};
const removeRefund = (index) => form.refunds.splice(index, 1);
const payload = (status) => ({
  ...form,
  return_type: 'against_sale',
  status,
  customer_id: form.customer_id || null,
  sales_voucher_id: form.sales_voucher_id || null,
  branch_id: form.branch_id || null,
  warehouse_id: form.warehouse_id || null,
  place_of_supply_state_id: form.place_of_supply_state_id || null,
});
const saveReturn = async (status = 'draft') => {
  if (saving.value) return;
  saving.value = true;
  savingAction.value = status;
  errors.value = {};
  try {
    const response = await SalesApi.saveSalesReturn(payload(status), form.id);
    const savedReturn = response.return;
    lastReturn.value = savedReturn;
    alert(response.message || 'Sales return saved.');
    if (status === 'approved') printCreditNote(savedReturn);
    reset();
    lastReturn.value = savedReturn;
    await loadReturns();
  } catch (error) {
    if (error.response?.status === 422) {
      errors.value = error.response.data.errors || {};
      alert(Object.values(errors.value)?.[0]?.[0] || 'Please check return fields.');
      return;
    }
    alert(error.response?.data?.message || 'Sales return could not be saved.');
  } finally {
    saving.value = false;
    savingAction.value = '';
  }
};
const editReturn = (row) => {
  Object.assign(form, { ...row, items: (row.items || []).map((item) => ({ ...item, return_reason: item.return_reason || 'Other' })), refunds: row.refunds || [] });
  selectedInvoice.value = row.invoice_number ? { invoice_number: row.invoice_number, invoice_date: row.invoice_date, customer: row.customer, payment_status: row.payment_status || '-', grand_total: row.invoice_grand_total || row.grand_total, balance_amount: row.invoice_balance_amount } : null;
  invoiceItems.value = row.items || [];
  returnProductSearch.value = '';
  invoiceSearch.value = row.invoice_number || '';
  lastReturn.value = row;
  activeTab.value = 'entry';
};
const printCreditNote = (row = null) => {
  const target = row || lastReturn.value;
  if (!target?.id) { alert('Save the return before printing the credit note.'); return; }
  window.open(SalesApi.salesReturnPrintUrl(target.id), '_blank');
};
const refundSavedReturn = async () => {
  const target = lastReturn.value || (form.id ? { id: form.id } : null);
  if (!target?.id || !form.refunds.length) { alert('Select a refund method after saving or approving the return.'); return; }
  const response = await SalesApi.addSalesReturnRefund(target.id, form.refunds[0]);
  lastReturn.value = response.return;
  alert(response.message || 'Refund posted successfully.');
  await loadReturns();
};
const simpleAction = async (fn, row, promptText) => { if (promptText && !window.confirm(promptText)) return; const response = await fn(row.id); alert(response.message || 'Done.'); await loadReturns(pagination.value.current_page || 1); };
const reverseReturn = async (row) => { const remarks = window.prompt('Reversal remarks'); if (!remarks) return; await simpleAction((id) => SalesApi.reverseSalesReturn(id, remarks), row); };
const cancelWork = async () => {
  if (!form.id) { reset(); return; }
  await simpleAction(SalesApi.cancelSalesReturn, { id: form.id }, 'Cancel this draft return?');
  reset();
};
const exportRows = () => { window.location.href = SalesApi.salesReturnExportUrl(filters); };
const clearFilters = () => { Object.assign(filters, { search: '', status: '', return_type: '', settlement_type: '', date_from: '', date_to: '', customer_id: '', branch_id: '', warehouse_id: '' }); loadReturns(1); };
const statusLabel = (status) => ({ draft: 'Draft', confirmed: 'Approved', approved: 'Approved', refunded: 'Refunded', cancelled: 'Cancelled', reversed: 'Reversed' }[status] || status || 'Draft');
const statusTone = (status) => ({ draft: 'draft', cancelled: 'off', reversed: 'off' }[status] || 'ok');
const statusChips = [{ value: '', label: 'All returns' }, { value: 'draft', label: 'Draft' }, { value: 'approved', label: 'Approved' }, { value: 'cancelled', label: 'Cancelled' }, { value: 'reversed', label: 'Reversed' }];
const showHistoryFilters = ref(false);
const moreFilters = computed(() => ['date_from', 'date_to', 'settlement_type'].filter((key) => filters[key]).length);
const setStatus = (status) => { filters.status = status; loadReturns(1); };
const refundStatus = (row) => toNumber(row.refund_amount) <= 0 ? 'Pending' : (toNumber(row.refund_amount) >= toNumber(row.grand_total) ? 'Refunded' : 'Partial');
const paymentStatus = (row) => row.settlement_type === 'customer_credit' ? 'Credit' : refundStatus(row);
const handleShortcut = async (event) => {
  if (!shortcuts.some((shortcut) => shortcut.key === event.key)) return;
  event.preventDefault();
  if (['F1', 'F2', 'F3'].includes(event.key) && activeTab.value !== 'entry') {
    activeTab.value = 'entry';
    await nextTick();
  }
  if (event.key === 'F1') reset();
  if (event.key === 'F2') invoiceSearchRef.value?.focus();
  if (event.key === 'F3') refundPanelRef.value?.scrollIntoView({ behavior: 'smooth', block: 'center' });
  if (event.key === 'F4') saveReturn('draft');
  if (event.key === 'F6') printCreditNote();
};

onMounted(async () => {
  window.addEventListener('keydown', handleShortcut);
  await loadReferences();
  await loadReturns();
});
onUnmounted(() => window.removeEventListener('keydown', handleShortcut));
</script>

<template>
  <Layout :page="props.page" :title="props.title">
    <template #topbar-title>
      <div class="bill-page-title">
        <span>SALES MANAGEMENT</span>
        <h1>Sales Returns</h1>
      </div>
    </template>

    <div class="return-saas-page">
      <div class="return-toolbar">
        <div class="return-tabs" role="tablist" aria-label="Sales return views">
          <button type="button" role="tab" :aria-selected="activeTab === 'entry'" :class="{ active: activeTab === 'entry' }" title="Create or edit a sales return" @click="activeTab = 'entry'">{{ form.id ? 'Edit Return' : 'New Return' }}</button>
          <button type="button" role="tab" :aria-selected="activeTab === 'history'" :class="{ active: activeTab === 'history' }" title="View return history" @click="activeTab = 'history'">Return History <span class="return-tab-count">{{ pagination.total || returns.length }}</span></button>
        </div>
        <div class="bill-shortcuts" aria-label="Keyboard shortcuts">
          <span v-for="shortcut in shortcuts" :key="shortcut.key"><kbd>{{ shortcut.key }}</kbd>{{ shortcut.label }}</span>
        </div>
      </div>

      <div v-show="activeTab === 'entry'" class="return-workspace">
        <main class="return-main">
          <div v-if="Object.keys(errors).length" class="return-error-box"><span v-for="(messages, field) in errors" :key="field">{{ messages[0] }}</span></div>

          <section class="bill-ui-card return-info-card">
            <div class="return-card-head">
              <h2>Return Information</h2>
              <span class="bill-status-badge primary" title="Workflow">Return Against Invoice</span>
              <span class="bill-status-badge" title="Status">{{ form.id ? 'Draft' : 'New' }}</span>
            </div>
            <div class="return-info-grid">
              <div class="return-search return-span-2">
                <label class="bill-field"><span>Original Invoice</span><input ref="invoiceSearchRef" v-model="invoiceSearch" placeholder="Search invoice number, customer, mobile or GSTIN" title="Search original invoice" @input="searchInvoices" /></label>
                <div v-if="invoiceResults.length" class="return-search-results">
                  <button v-for="invoice in invoiceResults" :key="invoice.id" type="button" title="Load invoice for return" @click="selectInvoice(invoice)">
                    <strong>{{ invoice.invoice_number }}</strong>
                    <span>{{ invoice.customer || 'Walk-in Customer' }} | {{ formatDate(invoice.invoice_date) }} | {{ formatMoney(invoice.grand_total) }} | {{ invoice.payment_status }}</span>
                  </button>
                </div>
              </div>
              <label class="bill-field"><span>Return Date</span><input v-model="form.return_date" type="date" title="Return date" /></label>
              <label class="bill-field"><span>Reason</span><select v-model="form.reason" title="Primary return reason"><option value="">Select reason</option><option v-for="reason in reasonOptions" :key="reason" :value="reason">{{ reason }}</option></select></label>
              <label class="bill-field"><span>Branch</span><select v-model="form.branch_id" title="Return branch"><option value="">Select branch</option><option v-for="branch in references.branches" :key="branch.id" :value="branch.id">{{ branch.name }}</option></select></label>
              <label class="bill-field"><span>Warehouse</span><select v-model="form.warehouse_id" title="Return warehouse"><option value="">Select warehouse</option><option v-for="warehouse in filteredWarehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option></select></label>
              <label class="bill-field"><span>Tax Type</span><select v-model="form.tax_type" title="Tax treatment"><option value="intrastate">Intrastate</option><option value="interstate">Interstate</option><option value="exempt">Exempt</option><option value="nil_rated">Nil Rated</option></select></label>
              <label class="bill-field return-span-5"><span>Remarks</span><input v-model="form.remarks" placeholder="Internal return remarks" title="Internal return remarks" /></label>
            </div>
            <div v-if="selectedInvoice" class="return-invoice-meta">
              <div><span>Invoice</span><strong>{{ selectedInvoice.invoice_number }}</strong></div>
              <div><span>Date</span><strong>{{ formatDate(selectedInvoice.invoice_date) }}</strong></div>
              <div><span>Customer</span><strong>{{ selectedCustomerLabel }}</strong></div>
              <div><span>Payment</span><strong>{{ selectedInvoice.payment_status || '-' }}</strong></div>
              <div><span>Warehouse</span><strong>{{ selectedWarehouse?.name || selectedInvoice.warehouse || '-' }}</strong></div>
              <div><span>Invoice Total</span><strong>{{ formatMoney(selectedInvoice.grand_total) }}</strong></div>
              <div><span>Invoice Balance</span><strong>{{ formatMoney(invoiceBalance) }}</strong></div>
            </div>
          </section>

          <section class="bill-ui-card return-products-card">
            <div class="return-card-head">
              <h2>Returned Products</h2>
              <span class="bill-status-badge">{{ form.items.length }} item{{ form.items.length === 1 ? '' : 's' }}</span>
              <span v-if="selectedInvoice" class="return-selection-strip"><span><b>{{ selectedBatchCount }}</b> batch allocation{{ selectedBatchCount === 1 ? '' : 's' }} selected</span><span><b>{{ returnableBatchCount }}</b> still returnable</span></span>
            </div>
            <div class="return-product-search">
              <input aria-label="Search product" v-model="returnProductSearch" :disabled="!selectedInvoice" :placeholder="selectedInvoice ? 'Search / scan invoice product: name, SKU, barcode, HSN or batch' : 'Select an original invoice first'" title="Search only products from selected invoice. Each original FEFO batch is shown separately so you can return the exact sold batch." />
              <div v-if="selectedInvoice && filteredInvoiceItems.length" class="return-product-results">
                <button v-for="item in filteredInvoiceItems" :key="returnItemKey(item)" type="button" title="Add this batch allocation to the return" @click="addReturnItem(item)">
                  <div class="return-result-title">
                    <strong>{{ item.product }}</strong>
                    <span v-if="item.batch" class="return-batch-chip">{{ item.batch }}</span>
                  </div>
                  <span>{{ item.sku || '-' }} | HSN {{ item.hsn_code || '-' }} | Exp {{ formatDate(item.expiry_date) }}</span>
                  <span class="return-result-meta"><b>Sold {{ item.sold_quantity || 0 }}</b><b>Returned {{ item.previously_returned || 0 }}</b><b>Returnable {{ item.available_quantity }} {{ item.unit || '' }}</b></span>
                </button>
              </div>
              <p v-else-if="selectedInvoice && returnProductSearch.trim()" class="return-search-empty">No returnable invoice product found.</p>
            </div>
            <div v-if="form.items.length" class="return-recent-products">
              <button v-for="item in form.items.slice(0, 5)" :key="returnItemKey(item)" type="button" title="Increase quantity for this selected batch" @click="item.quantity = Math.min(toNumber(item.available_quantity || item.quantity || 999), toNumber(item.quantity) + 1)">
                {{ item.product }} <span v-if="item.batch">· {{ item.batch }}</span>
              </button>
            </div>
            <div class="return-table-wrap">
              <table class="return-products-table" data-no-cards>
                <thead><tr><th>Image</th><th>Product Name</th><th>SKU</th><th>Barcode</th><th>HSN</th><th>Batch</th><th>Sold Qty</th><th>Returned Qty</th><th>Available Qty</th><th>Return Qty</th><th>Unit</th><th>Rate</th><th>Discount</th><th>GST</th><th>Return Amount</th><th>Product Condition</th><th>Restock Option</th><th>Return Reason</th><th>Delete</th></tr></thead>
                <tbody>
                  <tr v-for="(item,index) in form.items" :key="returnItemKey(item)">
                    <td data-col="image"><img v-if="item.image_url" :src="item.image_url" :alt="item.product" /><span v-else class="return-product-placeholder">{{ (item.product || 'P').slice(0, 1) }}</span></td>
                    <td data-col="product"><strong>{{ item.product }}</strong><small>{{ item.variant || 'Default' }}</small></td>
                    <td data-col="sku">{{ item.sku || '-' }}</td>
                    <td data-col="barcode">{{ item.barcode || '-' }}</td>
                    <td data-col="hsn">{{ item.hsn_code || '-' }}</td>
                    <td data-col="batch" data-label="Batch">
                      <div class="return-batch-cell">
                        <span class="return-batch-chip">{{ item.batch || 'No Batch' }}</span>
                        <small v-if="item.expiry_date">Exp {{ formatDate(item.expiry_date) }}</small>
                      </div>
                    </td>
                    <td data-col="sold" data-label="Sold">{{ item.sold_quantity || '-' }}</td>
                    <td data-col="returned" data-label="Returned">{{ item.previously_returned || '-' }}</td>
                    <td data-col="available" data-label="Available">{{ item.available_quantity || '-' }}</td>
                    <td data-col="qty" data-label="Return qty"><div class="qty-stepper"><button type="button" title="Decrease return quantity" @click="item.quantity = Math.max(0, toNumber(item.quantity) - 1)">-</button><input v-model="item.quantity" type="number" step="0.001" placeholder="Qty" title="Return quantity" :max="item.available_quantity || undefined" /><button type="button" title="Increase return quantity" @click="item.quantity = item.available_quantity ? Math.min(toNumber(item.available_quantity), toNumber(item.quantity) + 1) : toNumber(item.quantity) + 1">+</button></div></td>
                    <td data-col="unit" data-label="Unit">{{ item.unit || '-' }}</td>
                    <td data-col="rate" data-label="Rate"><input v-model="item.selling_rate" type="number" step="0.01" placeholder="Rate" title="Original invoice rate" disabled /></td>
                    <td data-col="discount" data-label="Discount"><input v-model="item.discount_amount" type="number" step="0.01" placeholder="Discount" title="Original invoice discount adjustment" disabled /></td>
                    <td data-col="gst" data-label="GST %"><input v-model="item.gst_rate" type="number" step="0.01" placeholder="GST %" title="Original invoice GST adjustment" disabled /></td>
                    <td data-col="amount" data-label="Amount"><strong>{{ formatMoney(itemAmount(item)) }}</strong></td>
                    <td data-col="condition" data-label="Condition"><select v-model="item.condition_status" title="Product condition"><option v-for="option in conditionOptions" :key="option.value" :value="option.value">{{ option.label }}</option></select></td>
                    <td data-col="restock" data-label="Restock"><select v-model="item.restock_status" title="Inventory restock option"><option v-for="option in restockOptions" :key="option.value" :value="option.value">{{ option.label }}</option></select></td>
                    <td data-col="reason" data-label="Reason"><select v-model="item.return_reason" title="Line return reason"><option value="">Select reason</option><option v-for="reason in reasonOptions" :key="reason" :value="reason">{{ reason }}</option></select></td>
                    <td data-col="delete"><button type="button" class="bill-icon-button danger" title="Delete returned product" @click="removeItem(index)">Delete</button></td>
                  </tr>
                  <tr v-if="!form.items.length"><td colspan="19" class="return-empty">Select an invoice, then search or scan an invoice product to add it here.</td></tr>
                </tbody>
              </table>
            </div>
          </section>
        </main>

        <aside class="return-side">
          <SummaryCard class="return-summary-card" title="Return Summary" eyebrow="SUMMARY" :rows="summaryRows">
            <template #badge><span class="bill-status-badge primary">Grand Total</span></template>
          </SummaryCard>

          <section ref="refundPanelRef" class="bill-ui-card return-settlement-card">
            <div class="return-card-head"><h2>Settlement</h2><span class="bill-status-badge">{{ activeRefundLabel }}</span></div>
            <div class="return-payment-methods">
              <button v-for="option in refundOptions" :key="option.key" type="button" :class="{ active: form.settlement_type === option.settlement }" :disabled="option.key === 'adjustment' && invoiceBalance <= 0" :title="`Set refund method to ${option.label}`" @click="setRefundMethod(option)">{{ option.label }}</button>
            </div>
            <div v-if="form.refunds.length" class="return-refund-lines">
              <div v-for="(refund,index) in form.refunds" :key="index" class="return-refund-line">
                <label class="bill-field"><span>Method</span><select v-model="refund.payment_method_id" title="Refund payment method"><option v-for="method in paymentMethods" :key="method.id" :value="method.id">{{ method.name }}</option></select></label>
                <label class="bill-field"><span>Refund Amount</span><input v-model="refund.amount" type="number" step="0.01" placeholder="Refund amount" title="Refund amount" /></label>
                <label class="bill-field return-refund-ref"><span>Reference</span><input v-model="refund.reference_number" placeholder="UTR, card ref or receipt no" title="Refund reference number" /></label>
                <button type="button" class="danger" title="Remove refund line" @click="removeRefund(index)">Remove</button>
              </div>
            </div>
            <div class="return-balance-grid">
              <div><span>Balance</span><strong>{{ formatMoney(totals.balanceAdjustment) }}</strong></div>
              <div><span>Change</span><strong>{{ formatMoney(Math.max(0, totals.refundAmount - totals.returnAmount)) }}</strong></div>
            </div>
          </section>

          <section class="bill-ui-card return-actions-card">
            <div class="return-side-actions">
              <button type="button" title="Approve return and post inventory/accounting entries" class="primary return-approve" @click="saveReturn('approved')">Approve Return</button>
              <button type="button" title="Save return as draft" @click="saveReturn('draft')">Save Draft</button>
              <button type="button" title="Print credit note" @click="printCreditNote()">Print Credit Note</button>
              <button type="button" title="Post refund against saved return" @click="refundSavedReturn">Process Refund</button>
              <button type="button" class="danger" title="Cancel current return" @click="cancelWork">Cancel</button>
            </div>
          </section>
        </aside>
      </div>

      <section v-show="activeTab === 'history'" class="bill-ui-card return-history">
        <form class="bq-search" role="search" @submit.prevent="loadReturns(1)">
          <input v-model="filters.search" type="search" aria-label="Search return history" placeholder="Search credit note, invoice or customer" />
          <button type="submit">Search</button>
          <button type="button" :aria-expanded="showHistoryFilters" @click="showHistoryFilters = !showHistoryFilters">Filters<b v-if="moreFilters">{{ moreFilters }}</b></button>
          <button type="button" class="primary" @click="activeTab = 'entry'">{{ form.id ? 'Edit Return' : 'New Return' }}</button>
        </form>
        <div v-if="showHistoryFilters" class="bq-filters">
          <label><span>From date</span><input v-model="filters.date_from" type="date" @change="loadReturns(1)" /></label>
          <label><span>To date</span><input v-model="filters.date_to" type="date" @change="loadReturns(1)" /></label>
          <label><span>Settlement</span><select v-model="filters.settlement_type" @change="loadReturns(1)"><option value="">All</option><option v-for="option in refundOptions" :key="option.settlement" :value="option.settlement">{{ option.label }}</option></select></label>
          <div class="bq-filter-actions"><button type="button" @click="clearFilters">Clear</button></div>
        </div>
        <div class="bq-chips">
          <button v-for="chip in statusChips" :key="chip.value" type="button" :class="{ active: filters.status === chip.value }" :aria-pressed="filters.status === chip.value" @click="setStatus(chip.value)">{{ chip.label }}</button>
        </div>
        <div class="history-table">
          <table class="bq-table bq-labeled">
            <thead><tr><th>Credit note</th><th>Invoice</th><th>Customer</th><th class="num">Amount</th><th>Refund</th><th>Status</th><th></th></tr></thead>
            <tbody>
              <tr v-for="row in returns" :key="row.id">
                <td data-label="Credit note" class="bq-name"><button type="button" class="bq-link" title="Print credit note" @click="printCreditNote(row)">{{ row.credit_note_number }}</button><small>{{ formatDate(row.return_date) }}</small></td>
                <td data-label="Invoice">{{ row.invoice_number || '—' }}</td>
                <td data-label="Customer">{{ row.customer || 'Walk-in Customer' }}</td>
                <td data-label="Amount" class="num">{{ formatMoney(row.grand_total) }}</td>
                <td data-label="Refund">{{ paymentStatus(row) }}</td>
                <td data-label="Status"><span class="bq-badge" :class="statusTone(row.status)">{{ statusLabel(row.status) }}</span></td>
                <td class="bq-actions">
                  <div class="row-actions">
                    <button v-if="row.status === 'draft'" type="button" class="bq-quick" @click="simpleAction(SalesApi.approveSalesReturn,row,'Approve this return?')">Approve</button>
                    <button v-else type="button" class="bq-quick" @click="printCreditNote(row)">Print</button>
                    <RowActionMenu v-if="['draft','approved','confirmed'].includes(row.status)" :open="openActionMenuId === row.id" :show-view="false" more-label="More" more-title="Sales return actions" @toggle="toggleActionMenu(row)" @close="closeActionMenu">
                      <button v-if="row.status === 'draft'" type="button" @click="editReturn(row); closeActionMenu()">Edit</button>
                      <button v-if="row.status === 'draft'" type="button" @click="printCreditNote(row); closeActionMenu()">Print</button>
                      <button v-if="row.status === 'draft'" type="button" class="danger" @click="simpleAction(SalesApi.cancelSalesReturn,row,'Cancel this draft?'); closeActionMenu()">Cancel draft</button>
                      <button v-if="['approved','confirmed'].includes(row.status)" type="button" class="danger" @click="reverseReturn(row); closeActionMenu()">Reverse</button>
                    </RowActionMenu>
                  </div>
                </td>
              </tr>
              <tr v-if="!returns.length"><td colspan="7" class="empty return-empty"><AppLoadingState v-if="loading" /><template v-else>No returns found.</template></td></tr>
            </tbody>
          </table>
        </div>
        <div class="history-foot"><button type="button" @click="exportRows">Export this list</button></div>
        <div v-if="pagination.total > 0 && pagination.last_page > 1" class="return-pagination"><button :disabled="pagination.current_page <= 1" title="Previous page" @click="loadReturns(pagination.current_page - 1)">Previous</button><span>{{ pagination.from || 0 }}-{{ pagination.to || 0 }} of {{ pagination.total || 0 }}</span><button :disabled="pagination.current_page >= pagination.last_page" title="Next page" @click="loadReturns(pagination.current_page + 1)">Next</button></div>
      </section>

    </div>
  </Layout>
</template>

<style scoped>
.return-saas-page{padding:2px 0 16px}.return-toolbar{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:10px}.return-tabs{display:inline-flex;gap:3px;padding:3px;border:1px solid #e4eaf2;border-radius:9px;background:#f8fafc}.return-tabs button{display:inline-flex;align-items:center;gap:5px;min-height:30px;padding:5px 12px;border:0;border-radius:7px;background:transparent;color:#5c6b80;font-size:12px;font-weight:800;cursor:pointer}.return-tabs button.active{color:#2457d6;background:#fff;box-shadow:0 1px 2px rgba(15,23,42,.12)}.return-tab-count{padding:1px 6px;border-radius:999px;background:#edf4ff;color:#2457d6;font-size:10px}.return-toolbar .bill-shortcuts{max-width:none}.return-toolbar .bill-shortcuts span{min-height:24px;padding:2px 7px}.return-workspace{display:grid;grid-template-columns:minmax(0,1fr) 320px;gap:10px;align-items:start}.return-main{display:grid;gap:10px;min-width:0}.return-side{position:sticky;top:76px;display:grid;gap:10px;max-height:calc(100vh - 88px);overflow:auto}.return-workspace .bill-ui-card,.return-history{padding:10px 12px}.return-card-head{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px}.return-card-head h2{margin:0 auto 0 0;color:#142139;font-size:14px}.return-info-grid{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:8px}.return-span-2{grid-column:span 2}.return-span-5{grid-column:span 5}.return-workspace .bill-field{gap:3px}.return-workspace .bill-field>span{font-size:10px}.return-workspace .bill-ui-card input,.return-workspace .bill-ui-card select{min-height:32px;padding:5px 8px}.return-search{position:relative}.return-search-results{position:absolute;z-index:30;top:calc(100% + 4px);left:0;right:0;display:grid;max-height:260px;overflow:auto;background:#fff;border:1px solid #dfe6ef;border-radius:8px;box-shadow:0 18px 42px rgba(16,24,40,.16)}.return-search-results button{display:grid;gap:2px;justify-items:start;padding:8px 10px;border:0;border-bottom:1px solid #eef2f6;border-radius:0;background:#fff;text-align:left;cursor:pointer}.return-search-results button:hover{background:#edf4ff}.return-search-results span,.return-products-table small{display:block;color:#7a869a;font-size:11px}.return-invoice-meta{display:flex;flex-wrap:wrap;gap:4px 16px;margin-top:8px;padding:6px 10px;background:#f8fafc;border:1px solid #e7ecf2;border-radius:8px}.return-invoice-meta div{display:flex;align-items:baseline;gap:5px}.return-invoice-meta span,.return-balance-grid span{color:#69758a;font-size:10px;font-weight:800;text-transform:uppercase}.return-invoice-meta strong,.return-balance-grid strong{color:#142139;font-size:12px}.return-product-search{position:relative}.return-product-search input{width:100%}.return-search-empty{margin:4px 0 0;color:#8490a2;font-size:12px}.return-product-results{position:absolute;z-index:25;top:calc(100% + 4px);left:0;right:0;display:grid;max-height:240px;overflow:auto;background:#fff;border:1px solid #dfe6ef;border-radius:8px;box-shadow:0 18px 42px rgba(16,24,40,.14)}.return-product-results button{display:grid;gap:4px;justify-items:stretch;padding:8px 10px;border:0;border-bottom:1px solid #eef2f6;border-radius:0;background:#fff;text-align:left;color:#344159;cursor:pointer}.return-product-results button:hover{background:#edf4ff}.return-product-results strong{color:#142139;font-size:12px}.return-product-results span{font-size:11px;text-transform:none;letter-spacing:0}.return-result-title{display:flex;align-items:center;justify-content:space-between;gap:10px;width:100%}.return-result-meta{display:flex;gap:12px;flex-wrap:wrap;color:#4f5f78}.return-result-meta b{font-size:11px}.return-batch-chip{display:inline-flex;align-items:center;min-height:20px;padding:2px 7px;border:1px solid #bfd0f4;border-radius:999px;background:#eef4ff;color:#2457d6;font-size:10px;font-weight:850;letter-spacing:.02em}.return-batch-cell{display:grid;gap:2px;justify-items:start}.return-selection-strip{display:inline-flex;gap:6px;flex-wrap:wrap}.return-selection-strip>span{display:inline-flex;align-items:center;gap:4px;padding:3px 8px;border:1px solid #e0e7f0;border-radius:999px;background:#f8fafc;color:#5c6b80;font-size:11px}.return-selection-strip b{color:#2457d6}.return-recent-products,.return-history-filters,.return-row-actions,.return-pagination{display:flex;gap:6px;align-items:center;flex-wrap:wrap}.return-recent-products{margin-top:6px}.return-recent-products button{min-height:26px;padding:3px 8px;background:#f8fafc;border:1px solid #e4eaf2;border-radius:8px;color:#344159;font-size:11px;font-weight:750;cursor:pointer}.return-table-wrap{max-height:max(240px,calc(100vh - 380px));margin-top:8px;overflow:auto;border:1px solid #e4eaf2;border-radius:8px}.return-table-wrap.compact{max-height:max(320px,calc(100vh - 250px))}.return-products-table{width:100%;min-width:1600px;border-collapse:separate;border-spacing:0}.return-products-table th{position:sticky;top:0;z-index:4;padding:7px 8px;color:#65758b;background:#f8fafc;border-bottom:1px solid #e4eaf2;text-align:left;white-space:nowrap;font-size:10px;font-weight:850;text-transform:uppercase}.return-products-table td{padding:5px 8px;border-bottom:1px solid #edf1f5;color:#27344c;vertical-align:middle;white-space:nowrap;font-size:12px}.return-products-table img,.return-product-placeholder{width:28px;height:28px;border-radius:6px;object-fit:cover}.return-product-placeholder{display:grid;place-items:center;color:#2457d6;background:#edf4ff;font-weight:850}.return-workspace .return-products-table input,.return-workspace .return-products-table select,.return-history-filters input,.return-history-filters select{width:auto;min-height:28px;padding:4px 7px;border:1px solid #d8e0eb;border-radius:7px;background:#fff;color:#344159;font-size:12px}.return-history-filters input,.return-history-filters select{min-height:32px}.return-workspace .return-products-table input{width:76px}.qty-stepper{display:grid;grid-template-columns:26px 64px 26px;gap:3px;align-items:center}.return-workspace .qty-stepper input{width:64px}.qty-stepper button,.bill-icon-button,.return-row-actions button,.return-pagination button,.return-side-actions button,.return-refund-line button,.return-history button{min-height:30px;padding:5px 9px;border:1px solid #d8e0eb;border-radius:7px;background:#fff;color:#344159;font-size:12px;font-weight:800;cursor:pointer}.qty-stepper button,.return-products-table .bill-icon-button{min-height:28px;padding:3px 7px}.return-summary-card{position:static}.return-summary-card :deep(.bill-ui-card-head){margin-bottom:4px}.return-summary-card :deep(.bill-ui-card-head h2){font-size:14px}.return-summary-card :deep(.bill-summary-row){padding:4px 0;font-size:12px}.return-summary-card :deep(.bill-summary-row strong){color:#142139}.return-summary-card :deep(.bill-summary-row.grand){padding-top:6px}.return-summary-card :deep(.bill-summary-row.grand strong){color:#2457d6;font-size:20px}.return-payment-methods{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:5px}.return-payment-methods button{min-height:30px;padding:4px 6px;background:#f8fafc;border:1px solid #e4eaf2;border-radius:7px;color:#344159;font-size:11px;font-weight:750;line-height:1.15;cursor:pointer}.return-payment-methods button.active{color:#2457d6;background:#edf4ff;border-color:#b8cdf8}.return-payment-methods button:disabled{cursor:not-allowed;opacity:.48}.return-refund-lines{display:grid;gap:6px;margin-top:8px}.return-refund-line{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr) auto;gap:6px;align-items:end}.return-refund-line>label:nth-child(2),.return-refund-ref{grid-column:span 2}.return-balance-grid{display:grid;grid-template-columns:1fr 1fr;gap:6px;margin-top:8px}.return-balance-grid div{display:flex;align-items:baseline;justify-content:space-between;gap:6px;padding:5px 8px;background:#f8fafc;border:1px solid #e7ecf2;border-radius:7px}.return-actions-card{position:sticky;bottom:0;z-index:5;padding:8px!important}.return-side-actions{display:grid;grid-template-columns:1fr 1fr;gap:6px}.return-side-actions .return-approve{grid-column:1/-1;min-height:38px;font-size:13px}.primary,.return-side-actions .primary{color:#fff!important;background:#2457d6!important;border-color:#2457d6!important}.danger{color:#d23f49!important;background:#fff3f4!important;border-color:#ffd6da!important}.return-history .bill-ui-card-head{margin-bottom:8px}.return-pagination{justify-content:flex-end;margin-top:8px}.return-empty{padding:24px!important;color:#8490a2;text-align:center}.return-error-box{display:grid;gap:4px;padding:8px 10px;color:#96333a;background:#fff3f4;border:1px solid #ffd4d8;border-radius:8px;font-size:11px}.bill-status-badge.primary{color:#2457d6;background:#edf4ff}.bill-status-badge.approved,.bill-status-badge.confirmed{color:#168757;background:#eaf8f1}.bill-status-badge.cancelled,.bill-status-badge.reversed{color:#d23f49;background:#fff3f4}@media(max-width:1180px){.return-workspace{grid-template-columns:1fr}.return-side{position:static;max-height:none;overflow:visible}.return-actions-card{position:static}.return-info-grid{grid-template-columns:repeat(3,minmax(0,1fr))}.return-span-5{grid-column:1/-1}.return-table-wrap{max-height:520px}}@media(max-width:760px){.return-table-wrap{max-height:none;overflow:visible;border:0;margin-top:6px}.return-products-table{min-width:0!important;display:block}.return-products-table thead{display:none}.return-products-table tbody{display:block}.return-products-table tbody tr{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:6px 8px;margin-bottom:10px;padding:10px 12px;border:1px solid #e3e9f2;border-radius:12px;background:#fff}.return-products-table tbody td{display:block;min-width:0;padding:0;border:0;white-space:normal;font-size:12.5px}.return-products-table td[data-label]::before{content:attr(data-label);display:block;margin-bottom:1px;color:#8490a2;font-size:9px;font-weight:800;text-transform:uppercase}.return-products-table td[data-col=image],.return-products-table td[data-col=sku],.return-products-table td[data-col=barcode],.return-products-table td[data-col=hsn],.return-products-table td[data-col=unit]{display:none}.return-products-table td[data-col=product]{grid-column:1/5;font-size:14px}.return-products-table td[data-col=delete]{grid-column:5/7;justify-self:end;grid-row:1}.return-products-table td[data-col=batch]{grid-column:1/7}.return-products-table td[data-col=sold],.return-products-table td[data-col=returned],.return-products-table td[data-col=available]{grid-column:span 2;color:#5c6b80}.return-products-table td[data-col=qty]{grid-column:1/5}.return-products-table td[data-col=amount]{grid-column:5/7;justify-self:end;text-align:right}.return-products-table td[data-col=amount] strong{font-size:15px}.return-products-table td[data-col=rate],.return-products-table td[data-col=discount],.return-products-table td[data-col=gst]{grid-column:span 2}.return-workspace .return-products-table td[data-col=rate] input,.return-workspace .return-products-table td[data-col=discount] input,.return-workspace .return-products-table td[data-col=gst] input{width:100%;min-height:30px;background:#f8fafc;border-color:#e7ecf2}.return-products-table td[data-col=condition],.return-products-table td[data-col=restock]{grid-column:span 3}.return-products-table td[data-col=reason]{grid-column:1/7}.return-workspace .return-products-table td select{width:100%;min-height:34px}.return-products-table td[colspan]{grid-column:1/-1}.return-products-table td small{display:block}}@media(max-width:720px){.return-info-grid{grid-template-columns:1fr}.return-span-2,.return-span-5{grid-column:1/-1}.return-toolbar .bill-shortcuts{justify-content:flex-start}.return-payment-methods{grid-template-columns:repeat(2,minmax(0,1fr))}.return-products-table{min-width:1400px}.return-history-filters>*{width:100%}}
.bill-main .history-table .bq-table{width:100%;border-collapse:collapse}.history-table th{padding:11px 10px;color:#69758a;background:#f8fafc;border-bottom:1px solid #e7ecf2;text-align:left;font-size:11px;font-weight:800;text-transform:uppercase}.history-table td{padding:10px;border-bottom:1px solid #edf1f5}.history-table .empty{padding:28px;color:#8490a2;text-align:center}.history-foot{display:flex;justify-content:flex-end;margin-top:12px}.history-foot button{border:1px solid #d8e0eb;border-radius:8px;background:#fff;color:#344159;padding:8px 12px;font-weight:700;cursor:pointer}
</style>
