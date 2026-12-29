<script setup>
import AppLoadingState from '../../Components/Common/AppLoadingState.vue';
import { formatDate } from '../../Support/dateFormat.js';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import axios from 'axios';
import Layout from '../Layout.vue';
import PurchaseApi from './PurchaseApi';
import RowActionMenu from '../../Components/Common/RowActionMenu.vue';
import SearchSelect from '../../Components/Common/SearchSelect.vue';
import PurchaseItemsGrid from './PurchaseItemsGrid.vue';
import NetworkImport from './NetworkImport.vue';
import PurchaseImports from './PurchaseImports.vue';
import { gstTypes, gstTypeForGstin } from '../../Components/Form/gstTypes';

const props = defineProps({ page: { type: String, default: 'purchases' }, title: { type: String, default: 'Purchases' }, role_id: { type: [Number, String], default: 3 }, importsEnabled: Boolean });
const showImports = ref(false);
// Reversed and cancelled bills can be edited by an admin; "-R1" rows are old versions kept for the record.
const isAdmin = computed(() => [1, 2].includes(Number(props.role_id)));
const canEditClosed = (purchase) => isAdmin.value && ['reversed', 'cancelled'].includes(purchase.status) && !/-R\d+$/.test(purchase.voucher_number || '');

const today = new Date().toISOString().slice(0, 10);
const purchases = ref([]);
// Branch / Warehouse / Created By are identical on every row for a single-branch business: hide them to give money columns room.
const showLocation = computed(() => new Set((purchases.value || []).map((row) => `${row.branch}|${row.warehouse}`)).size > 1);
const showCreatedBy = computed(() => new Set((purchases.value || []).map((row) => row.created_by)).size > 1);
const columnCount = computed(() => 7 + (isAdmin.value ? 1 : 0) + (showLocation.value ? 2 : 0) + (showCreatedBy.value ? 1 : 0));
const references = ref({ suppliers: [], branches: [], warehouses: [] });
const products = ref([]);
const productSearch = ref('');
const searchingProducts = ref(false);
const productSearchError = ref('');
const productSearchComplete = ref(false);
let searchTimer;
let searchVersion = 0;
const clearProductSearch = () => {
    clearTimeout(searchTimer);
    searchVersion++;
    products.value = [];
    searchingProducts.value = false;
    productSearchError.value = '';
    productSearchComplete.value = false;
};
onBeforeUnmount(clearProductSearch);
const loading = ref(false);
const saving = ref(false);
const errors = ref({});
const supplierErrors = ref({});
const openActionMenuId = ref(null);
const showPurchaseDrawer = ref(false);
const viewOnly = ref(false);
const showSupplierModal = ref(false);
const savingSupplier = ref(false);
const pagination = ref({ current_page: 1, last_page: 1, total: 0, from: 0, to: 0 });
const editingPosted = ref(false);
const settledAmount = ref(0); // paid through payment vouchers
const editingReversed = ref(false);
const originalTotal = ref(0);
const paymentMode = ref('unpaid');
// One switch for the whole bill: are the typed rates inclusive of GST?
const ratesIncludeTax = ref(false);
const filters = reactive({ status: '', payment_status: '', purchase_type: '', tax_type: '', supplier_id: '', date_from: '', date_to: '', q: '' });
const purchaseTypes = [{ value: 'cash', label: 'Cash' }, { value: 'credit', label: 'Credit' }];
const taxTypes = [{ value: 'intrastate', label: 'Intrastate' }, { value: 'interstate', label: 'Interstate' }, { value: 'exempt', label: 'Exempt' }];
const discountTypes = [{ value: '', label: 'No Discount' }, { value: 'percentage', label: '%' }, { value: 'amount', label: 'Amount' }];
const statusFilters = [{ value: '', label: 'All Status' }, { value: 'draft', label: 'Draft' }, { value: 'posted', label: 'All posted' }, { value: 'approved', label: 'Approved' }, { value: 'cancelled', label: 'Cancelled' }, { value: 'reversed', label: 'Reversed' }];
const paymentFilters = [{ value: '', label: 'All Payment' }, { value: 'unpaid', label: 'Unpaid' }, { value: 'partial', label: 'Partial' }, { value: 'paid', label: 'Paid' }, { value: 'due', label: 'To pay (pending)' }];
const form = reactive({
    id: null,
    branch_id: '',
    warehouse_id: '',
    supplier_id: '',
    supplier_invoice_number: '',
    purchase_date: today,
    supplier_invoice_date: '',
    due_date: '',
    purchase_type: 'credit',
    tax_type: 'intrastate',
    discount_type: '',
    discount_value: 0,
    other_charges: 0,
    other_charges_gst_rate: 0,
    paid_amount: 0,
    remarks: '',
    items: [],
});
const supplierForm = reactive({
    supplier_code: '',
    supplier_name: '',
    contact_person: '',
    mobile: '',
    phone: '',
    email: '',
    gstin: '',
    gst_type: 'unregistered',
    pan: '',
    billing_address: '',
    shipping_address: '',
    state_id: '',
    city: '',
    pincode: '',
    opening_balance: 0,
    opening_balance_type: 'credit',
    credit_limit: '',
    credit_days: '',
    status: 'active',
});
const draftStorageKey = 'bill_iq_purchase_draft';

const filteredWarehouses = computed(() => {
    if (!form.branch_id) return references.value.warehouses || [];
    return (references.value.warehouses || []).filter((w) => Number(w.branch_id || 0) === Number(form.branch_id));
});

const filteredSupplierCities = computed(() => {
    if (!supplierForm.state_id) return references.value.cities || [];
    return (references.value.cities || []).filter((city) => Number(city.state_id) === Number(supplierForm.state_id));
});

const reset = () => {
    Object.assign(form, {
        goods_receipt_id: null,
        id: null, branch_id: '', warehouse_id: '', supplier_id: '', supplier_invoice_number: '',
        purchase_date: today, supplier_invoice_date: '', due_date: '', purchase_type: 'credit',
        tax_type: 'intrastate', discount_type: '', discount_value: 0, other_charges: 0, other_charges_gst_rate: 0, paid_amount: 0, remarks: '', items: [],
        network_source: null, supplier_total: null,
    });
    errors.value = {};
    paymentMode.value = 'unpaid';
    ratesIncludeTax.value = false;
};

const openPurchaseCreate = () => {
    viewOnly.value = false;
    editingPosted.value = false;
    reset();
    const warehouse = references.value.warehouses?.[0];
    if (warehouse) Object.assign(form, { warehouse_id: warehouse.id, branch_id: warehouse.branch_id || '' });
    showPurchaseDrawer.value = true;
};

const closePurchaseDrawer = () => {
    showPurchaseDrawer.value = false;
    viewOnly.value = false;
    editingPosted.value = false;
    clearProductSearch();
    productSearch.value = '';
    errors.value = {};
};

const loadReferences = async () => { references.value = await PurchaseApi.references(); };
const loadPurchases = async (page = 1) => {
    loadCards(); // the figures follow every reload
    loading.value = true;
    try {
        const response = await PurchaseApi.purchases({ ...filters, page });
        purchases.value = response.purchases || [];
        pagination.value = response.pagination || pagination.value;
    } finally { loading.value = false; }
};

// One tap for the lists people open most.
const localToday = () => new Date().toLocaleDateString('en-CA');
const chips = [
    { key: 'all', label: 'All purchases', set: () => ({}) },
    { key: 'today', label: 'Today', set: () => ({ date_from: localToday(), date_to: localToday() }) },
    { key: 'due', label: 'To pay', set: () => ({ payment_status: 'due' }) },
    { key: 'draft', label: 'Draft', set: () => ({ status: 'draft' }) },
    { key: 'reversed', label: 'Reversed', set: () => ({ status: 'reversed' }) },
];
const chosen = ['status', 'payment_status', 'supplier_id', 'date_from', 'date_to', 'purchase_type', 'tax_type'];
const showFilters = ref(false);
const activeChip = computed(() => {
    const used = JSON.stringify(chosen.filter((key) => filters[key]).map((key) => [key, String(filters[key])]).sort());
    return chips.find((chip) => JSON.stringify(Object.entries(chip.set()).sort()) === used)?.key || null;
});
const extraFilters = computed(() => (activeChip.value ? 0 : chosen.filter((key) => filters[key]).length));
const quickFilter = async (key) => {
    chosen.forEach((name) => { filters[name] = ''; });
    Object.assign(filters, chips.find((chip) => chip.key === key)?.set() || {});
    await loadPurchases(1);
};
const cards = ref({});
const loadCards = async () => { cards.value = await PurchaseApi.reportCards().catch(() => ({})); };
const isPosted = (row) => ['approved', 'confirmed'].includes(row.status);
// ---- Pay many bills at once ----
const picked = reactive({});            // id -> what is needed to show and pay the bill; kept while the person moves between pages
const payable = (row) => isAdmin.value && isPosted(row) && dueOf(row) > 0;
const pickRow = (row) => ({ id: row.id, voucher: row.voucher_number, supplier: row.supplier || 'Supplier', supplier_id: row.supplier_id, due: dueOf(row) });
const pickedList = computed(() => Object.values(picked));
const pickedTotal = computed(() => pickedList.value.reduce((sum, row) => sum + row.due, 0));
const pickedSuppliers = computed(() => {
    const groups = {};
    pickedList.value.forEach((row) => { (groups[row.supplier_id] ||= { supplier: row.supplier, bills: 0, total: 0 }); groups[row.supplier_id].bills += 1; groups[row.supplier_id].total += row.due; });
    return Object.values(groups).sort((a, b) => a.supplier.localeCompare(b.supplier));
});
const payableHere = computed(() => purchases.value.filter(payable));
const allHerePicked = computed(() => payableHere.value.length > 0 && payableHere.value.every((row) => picked[row.id]));
const togglePick = (row) => { if (picked[row.id]) delete picked[row.id]; else picked[row.id] = pickRow(row); };
const togglePage = () => { const on = !allHerePicked.value; payableHere.value.forEach((row) => { if (on) picked[row.id] = pickRow(row); else delete picked[row.id]; }); };
const clearPicked = () => Object.keys(picked).forEach((id) => delete picked[id]);
const pickingAll = ref(false);
const pickLimit = 200;
// Every unpaid bill of the list on screen, not only the page: loads the other pages and picks what can be paid.
const pickEverything = async () => {
    pickingAll.value = true;
    try {
        for (let page = 1; page <= 3; page += 1) {
            const response = await PurchaseApi.purchases({ ...filters, page, per_page: 100 });
            (response.purchases || []).filter(payable).forEach((row) => { if (pickedList.value.length < pickLimit || picked[row.id]) picked[row.id] = pickRow(row); });
            if (page >= (response.pagination?.last_page || 1)) break;
        }
    } finally { pickingAll.value = false; }
};
const morePagesToPick = computed(() => allHerePicked.value && Number(pagination.value.last_page || 1) > 1);
const payOpen = ref(false);
const payAccounts = ref([]);
const payForm = reactive({ payment_date: '', payment_mode: 'cash', cash_bank_account_id: '', reference_number: '' });
const payBusy = ref(false);
const payError = ref('');
const payNotice = ref('');
let payNoticeTimer = null;
const accountsForMode = computed(() => payAccounts.value.filter((a) => (payForm.payment_mode === 'cash' ? a.account_type === 'cash' : a.account_type === 'bank')));
const modeChanged = () => { payForm.cash_bank_account_id = accountsForMode.value[0]?.id || ''; };
const openPay = async () => {
    payError.value = '';
    Object.assign(payForm, { payment_date: localToday(), payment_mode: 'cash', cash_bank_account_id: '', reference_number: '' });
    payOpen.value = true;
    try { payAccounts.value = (await axios.get('/app/accounting/payments/accounts')).data.accounts || []; } catch { payAccounts.value = []; }
    modeChanged();
};
const payChosen = async () => {
    payBusy.value = true; payError.value = '';
    try {
        const response = await axios.post('/app/accounting/payments/bulk', { ...payForm, purchase_ids: pickedList.value.map((row) => row.id) });
        payOpen.value = false;
        clearPicked();
        payNotice.value = response.data.message;
        clearTimeout(payNoticeTimer); payNoticeTimer = setTimeout(() => { payNotice.value = ''; }, 9000);
        await loadPurchases(pagination.value.current_page || 1);
    } catch (error) {
        const errors = error.response?.data?.errors;
        payError.value = (errors && Object.values(errors)[0]?.[0]) || error.response?.data?.message || 'The payment could not be saved. Nothing was paid.';
    } finally { payBusy.value = false; }
};
const dueOf = (row) => (isPosted(row) ? Number(row.balance_amount || 0) : 0);
// One badge says where the bill stands: its payment when posted, otherwise its state.
const stateOf = (row) => {
    if (isPosted(row)) {
        return { paid: { label: 'Paid', tone: 'ok' }, partial: { label: 'Part paid', tone: '' }, unpaid: { label: 'Unpaid', tone: 'wait' } }[row.payment_status] || { label: row.payment_status, tone: '' };
    }
    if (row.status === 'reversed') return { label: /-R\d+$/.test(row.voucher_number || '') ? 'Old version' : 'Reversed', tone: 'off' };
    return { draft: { label: 'Draft', tone: 'draft' }, cancelled: { label: 'Cancelled', tone: 'off' } }[row.status] || { label: row.status, tone: '' };
};
const clearFilters = async () => {
    Object.assign(filters, { status: '', payment_status: '', purchase_type: '', tax_type: '', supplier_id: '', date_from: '', date_to: '', q: '' });
    await loadPurchases(1);
};

const searchProducts = () => {
    clearProductSearch();
    const query = productSearch.value.trim();
    if (!query) return;
    const version = searchVersion;
    searchingProducts.value = true;
    searchTimer = setTimeout(async () => {
        try {
            const results = await PurchaseApi.searchProducts(query);
            if (version !== searchVersion) return;
            if (!Array.isArray(results)) throw new Error('Unexpected product search response. Please refresh and try again.');
            products.value = results;
            productSearchComplete.value = true;
        } catch (error) {
            if (version === searchVersion) productSearchError.value = 'Product search failed. Please try again or refresh the page.';
        } finally {
            if (version === searchVersion) searchingProducts.value = false;
        }
    }, 250);
};

const persistDraftForProductCreate = () => {
    sessionStorage.setItem(draftStorageKey, JSON.stringify({
        form: JSON.parse(JSON.stringify(form)),
        productSearch: productSearch.value,
    }));
};

const restoreDraftAfterProductCreate = () => {
    const saved = sessionStorage.getItem(draftStorageKey);
    if (!saved) return;

    try {
        const draft = JSON.parse(saved);
        Object.assign(form, {
            ...form,
            ...(draft.form || {}),
            items: draft.form?.items || [],
        });
        ratesIncludeTax.value = Boolean(form.items[0]?.tax_inclusive);
        productSearch.value = draft.productSearch || '';
        showPurchaseDrawer.value = true;
    } catch (error) {
        console.error(error);
    } finally {
        sessionStorage.removeItem(draftStorageKey);
    }
};

const openProductMasterCreate = () => {
    persistDraftForProductCreate();

    const url = new URL('/app/inventory/products', window.location.origin);
    url.searchParams.set('return_to', '/app/purchase/bills');

    if (productSearch.value.trim()) {
        url.searchParams.set('prefill_name', productSearch.value.trim());
    }

    window.location.href = `${url.pathname}${url.search}`;
};

const resetSupplierForm = () => {
    Object.assign(supplierForm, {
        supplier_code: '',
        supplier_name: '',
        contact_person: '',
        mobile: '',
        phone: '',
        email: '',
        gstin: '',
        gst_type: 'unregistered',
        pan: '',
        billing_address: '',
        shipping_address: '',
        state_id: '',
        city: '',
        pincode: '',
        opening_balance: 0,
        opening_balance_type: 'credit',
        credit_limit: '',
        credit_days: '',
        status: 'active',
    });
    supplierErrors.value = {};
};

const openSupplierCreate = () => {
    resetSupplierForm();
    showSupplierModal.value = true;
};

const closeSupplierCreate = () => {
    showSupplierModal.value = false;
    supplierErrors.value = {};
};

const saveSupplierFromPurchase = async () => {
    if (savingSupplier.value) return;
    savingSupplier.value = true;
    supplierErrors.value = {};
    try {
        const response = await PurchaseApi.saveSupplier({ ...supplierForm });
        await loadReferences();
        form.supplier_id = response.supplier?.id || '';
        supplierPicked();
        closeSupplierCreate();
        alert(response.message || 'Supplier saved.');
    } catch (error) {
        if (error.response?.status === 422) {
            supplierErrors.value = error.response.data.errors || {};
            alert(Object.values(supplierErrors.value)?.[0]?.[0] || 'Please check supplier fields.');
            return;
        }
        const data = error.response?.data || {};
        alert(data.message || data.error || error.message || 'Could not save the supplier. Please try again.');
    } finally {
        savingSupplier.value = false;
    }
};

// A supplier's bill (received on BillIQ or pasted as a link) fills the purchase form; the user still checks and saves it.
const importing = ref(null);
const openBillImport = (source = null) => { importing.value = { source }; };
const useImportedBill = async (bill) => {
    await loadReferences();
    importing.value = null;
    openPurchaseCreate();
    Object.assign(form, {
        supplier_id: bill.supplier_id, supplier_invoice_number: bill.supplier_invoice_number, supplier_invoice_date: bill.supplier_invoice_date,
        purchase_date: bill.purchase_date, tax_type: bill.tax_type, other_charges: bill.other_charges, other_charges_gst_rate: bill.other_charges_gst_rate,
        items: bill.items, network_source: bill.network_source, supplier_total: bill.supplier_total,
    });
    ratesIncludeTax.value = bill.items.every((item) => item.tax_inclusive);
};
const supplierTotalDiffers = computed(() => form.supplier_total != null && totals.value && Math.abs(Number(totals.value.grand_total) - Number(form.supplier_total)) >= 0.5);

const receiptNumber = ref(''); // goods receipt this bill is made from
const openReceiptBill = async (id) => {
    try {
        const { data } = await axios.get(`/app/purchase/bills/from-receipt/${id}`);
        openPurchaseCreate();
        const { grn_number: number, ...fields } = data;
        Object.assign(form, fields);
        receiptNumber.value = number;
        ratesIncludeTax.value = false;
    } catch (error) {
        window.alert(Object.values(error.response?.data?.errors || {})[0]?.[0] || error.response?.data?.message || 'Could not open this goods receipt.');
    }
};

const addReturnedProduct = async () => {
    const params = new URLSearchParams(window.location.search);
    const productId = params.get('added_product_id');
    if (!productId) return;

    showPurchaseDrawer.value = true;
    try {
        const found = await PurchaseApi.searchProducts(`id:${productId}`);
        if (found?.[0]) addProduct(found[0]);
        else productSearchError.value = 'The new product is not available for stock purchases. Only active stock goods can be selected.';
    } catch (error) {
        productSearchError.value = 'Product was saved, but could not be loaded. Search for it again.';
    }

    window.history.replaceState({}, document.title, window.location.pathname);
};

const suggestedPurchaseQty = (product) => {
    const qty = Number(product.suggested_purchase_quantity || product.reorder_stock || product.maximum_stock || product.minimum_stock || 0);
    return qty > 0 ? qty : 1;
};

// The product's cost is stored without tax, so it is raised by the tax when the bill's rates include tax.
const rateFor = (cost, item, inclusive) => (inclusive ? Math.round(Number(cost) * (100 + Number(item.gst_rate || 0) + Number(item.cess_rate || 0))) / 100 : Number(cost));

const addProduct = (product) => {
    const cost = Number(product.purchase_rate || 0);
    form.items.push({
        product_id: product.id,
        product_name: product.name,
        sku: product.sku,
        variants: product.variants || [],
        tracking_type: product.tracking_type,
        batch_required: product.batch_required,
        expiry_required: product.expiry_required,
        product_variant_id: '',
        batch_id: '',
        quantity: suggestedPurchaseQty(product),
        unit: product.unit || '',
        pack: product.pack || null,
        hsn_code: product.hsn_code || '',
        product_hsn: product.hsn_code || '',
        pack_qty: '',
        pack_rate: '',
        tax_inclusive: ratesIncludeTax.value,
        free_quantity: 0,
        unit_id: product.unit_id || '',
        suggested_cost: cost,
        purchase_rate: rateFor(cost, product, ratesIncludeTax.value),
        selling_price: product.selling_price || 0,
        mrp: product.mrp || '',
        discount_type: '',
        discount_value: 0,
        other_charges: 0,
        other_charges_gst_rate: 0,
        gst_rate: product.gst_rate || 0,
        cess_rate: product.cess_rate || 0,
        batch_number: '',
        manufacturing_date: '',
        expiry_date: '',
        warehouse_location: '',
        remarks: '',
    });
    productSearch.value = '';
    clearProductSearch();
};

const totals = ref(null);
const totalsLoading = ref(false);
const totalsError = ref('');
let totalsTimer;
let totalsVersion = 0;
const calculationInput = computed(() => ({
    tax_type: form.tax_type, discount_type: form.discount_type || null, discount_value: form.discount_value || 0, other_charges: form.other_charges || 0, other_charges_gst_rate: form.other_charges_gst_rate || 0, paid_amount: form.paid_amount || 0,
    items: form.items.map(item => ({ quantity: item.quantity || 0, purchase_rate: item.purchase_rate || 0, discount_type: item.discount_type || null, discount_value: item.discount_value || 0, gst_rate: item.gst_rate || 0, cess_rate: item.cess_rate || 0, tax_inclusive: Boolean(item.tax_inclusive) })),
}));
watch(calculationInput, (data) => {
    clearTimeout(totalsTimer);
    const version = ++totalsVersion;
    totals.value = null;
    totalsError.value = '';
    totalsLoading.value = true;
    totalsTimer = setTimeout(async () => {
        try {
            const result = await PurchaseApi.previewTotals(data);
            if (version === totalsVersion) totals.value = result;
        } catch (error) {
            if (version === totalsVersion) totalsError.value = 'Totals unavailable. Check quantities, rates and discounts.';
        } finally {
            if (version === totalsVersion) totalsLoading.value = false;
        }
    }, 300);
}, { immediate: true });
onBeforeUnmount(() => { clearTimeout(totalsTimer); totalsVersion++; });
const summaryEntries = computed(() => {
    const t = totals.value || {};
    const always = ['subtotal', 'cgst', 'sgst', 'igst', 'grand_total', 'balance_amount'];
    return [
        { key: 'subtotal', label: form.items.some((item) => item.tax_inclusive) ? 'Subtotal (with tax)' : 'Subtotal', value: t.subtotal },
        { key: 'item_discount', label: 'Item discount', value: t.items?.reduce((sum, item) => sum + Number(item.discount_amount), 0) },
        { key: 'discount_amount', label: 'Voucher discount', value: t.discount_amount },
        { key: 'other_charges', label: 'Transport / other charges', value: t.other_charges },
        { key: 'taxable_amount', label: 'Taxable amount', value: t.taxable_amount },
        ...(form.tax_type === 'interstate'
            ? [{ key: 'igst', label: 'IGST', value: t.igst_amount }]
            : form.tax_type === 'exempt' ? [] : [{ key: 'cgst', label: 'CGST', value: t.cgst_amount }, { key: 'sgst', label: 'SGST', value: t.sgst_amount }]),
        { key: 'cess_amount', label: 'Cess', value: t.cess_amount },
        { key: 'round_off', label: 'Round off', value: t.round_off },
        { key: 'grand_total', label: 'Grand total', value: t.grand_total },
        { key: 'paid_amount', label: 'Paid amount', value: t.paid_amount },
        { key: 'balance_amount', label: 'Balance', value: t.balance_amount },
    ].filter((entry) => always.includes(entry.key) || Number(entry.value || 0) !== 0);
});

watch(() => form.purchase_type, (type) => { if (type === 'cash') paymentMode.value = 'paid'; });
watch(paymentMode, (mode) => {
    if (mode === 'unpaid') form.paid_amount = 0;
    else if (mode === 'paid' && totals.value) form.paid_amount = Number(totals.value.grand_total || 0);
});
// "Paid in full" follows the grand total as items change; the preview's own total does not depend on paid amount.
watch(() => totals.value?.grand_total, (grand) => {
    if (paymentMode.value === 'paid' && grand != null) form.paid_amount = Number(grand);
});

const setRatesIncludeTax = (included) => {
    ratesIncludeTax.value = included;
    form.items.forEach((item) => {
        if (Boolean(item.tax_inclusive) === included) return;
        // A rate still as filled in automatically follows the switch; a typed rate is left as typed.
        if (item.suggested_cost != null && Number(item.purchase_rate) === rateFor(item.suggested_cost, item, !included)) {
            item.purchase_rate = rateFor(item.suggested_cost, item, included);
        }
        item.tax_inclusive = included;
    });
};
const selectedSupplier = computed(() => (references.value.suppliers || []).find((s) => Number(s.id) === Number(form.supplier_id)) || null);
// Picking a supplier sets the tax type from the two states; it can still be changed under "Tax type".
const supplierPicked = () => {
    const supplier = selectedSupplier.value;
    const home = references.value.business_state_id;
    if (!supplier?.state_id || !home || form.tax_type === 'exempt') return;
    form.tax_type = Number(supplier.state_id) === Number(home) ? 'intrastate' : 'interstate';
};
const warehousePicked = () => { form.branch_id = (references.value.warehouses || []).find((w) => Number(w.id) === Number(form.warehouse_id))?.branch_id || form.branch_id; };
const errorList = computed(() => Object.entries(errors.value).map(([field, messages]) => {
    const row = field.match(/^items\.(\d+)\./);
    return `${row ? `Item ${Number(row[1]) + 1}: ` : ''}${messages[0]}`;
}));

const payload = (status) => { const { voucher_number, supplier_total, ...rest } = form; return { ...rest, status, branch_id: form.branch_id || null, warehouse_id: form.warehouse_id || null }; };

const savePurchase = async (status = 'draft') => {
    if (saving.value) return;
    saving.value = true;
    errors.value = {};
    try {
        // "Paid in full" must match the latest total, even if Save is clicked before the preview has refreshed.
        if (paymentMode.value === 'paid') {
            const latest = await PurchaseApi.previewTotals(calculationInput.value);
            form.paid_amount = Number(latest.grand_total || 0);
        }
        const response = await PurchaseApi.savePurchase(payload(status), form.id);
        alert(editingPosted.value ? 'Purchase updated. Stock and accounts have been corrected.' : (response.message || 'Purchase saved.'));
        reset();
        closePurchaseDrawer();
        await loadPurchases();
    } catch (error) {
        if (error.response?.status === 422) {
            errors.value = error.response.data.errors || {};
            alert(Object.values(errors.value)?.[0]?.[0] || 'Please check purchase fields.');
            return;
        }
        alert(error.response?.data?.message || 'Could not save the purchase. Please try again.');
    } finally { saving.value = false; }
};

const editPurchase = (purchase) => {
    viewOnly.value = false;
    editingPosted.value = ['approved', 'confirmed', 'reversed'].includes(purchase.status);
    settledAmount.value = editingPosted.value ? Number(purchase.settled_amount || 0) : 0;
    Object.assign(form, {
        id: purchase.id,
        voucher_number: purchase.voucher_number || '',
        branch_id: purchase.branch_id || '',
        warehouse_id: purchase.warehouse_id || '',
        supplier_id: purchase.supplier_id,
        supplier_invoice_number: purchase.supplier_invoice_number || '',
        purchase_date: purchase.purchase_date || today,
        supplier_invoice_date: purchase.supplier_invoice_date || '',
        due_date: purchase.due_date || '',
        purchase_type: purchase.purchase_type,
        tax_type: purchase.tax_type,
        discount_type: purchase.discount_type || '',
        discount_value: purchase.discount_value || 0,
        other_charges: purchase.other_charges || 0,
        other_charges_gst_rate: purchase.other_charges_gst_rate || 0,
        paid_amount: purchase.paid_amount || 0,
        remarks: purchase.remarks || '',
        network_source: null, supplier_total: null, goods_receipt_id: null,
        items: (purchase.items || []).map((item) => ({ ...item, product_name: item.product, discount_type: item.discount_type || '', variants: [] })),
    });
    editingReversed.value = purchase.status === 'reversed';
    originalTotal.value = Number(purchase.grand_total || 0);
    // With a payment voucher the paid amount is fixed; "Paid" would pay any increase in cash by itself.
    paymentMode.value = settledAmount.value > 0 ? 'partial' : (Number(purchase.paid_amount) <= 0 ? 'unpaid' : (purchase.payment_status === 'paid' ? 'paid' : 'partial'));
    ratesIncludeTax.value = Boolean(purchase.items?.[0]?.tax_inclusive);
    showPurchaseDrawer.value = true;
};

const simpleAction = async (fn, purchase, promptText) => {
    if (promptText && !window.confirm(promptText)) return;
    try {
        const response = await fn(purchase.id);
        alert(response.message || 'Done.');
    } catch (error) {
        alert(Object.values(error.response?.data?.errors || {})[0]?.[0] || error.response?.data?.message || 'Could not complete this action.');
    }
    await loadPurchases(pagination.value.current_page || 1);
};

const reversePurchase = async (purchase) => {
    const remarks = window.prompt('Reversal remarks');
    if (!remarks) return;
    const response = await PurchaseApi.reversePurchase(purchase.id, remarks);
    alert(response.message || 'Purchase reversed.');
    await loadPurchases(pagination.value.current_page || 1);
};
const viewPurchase = (purchase) => {
    editPurchase(purchase);
    viewOnly.value = true;
};
// Opens Accounting > Vouchers > Payment with this supplier and bill already selected.
const recordPayment = (purchase) => {
    window.location.href = `/app/accounting/vouchers?tab=payment&supplier_id=${purchase.supplier_id}&purchase_id=${purchase.id}`;
};
// Posted purchases are edited in place: the form opens directly and Save re-posts stock + accounts under the same voucher number.
const revisePurchase = (purchase) => editPurchase(purchase);
const toggleActionMenu = (purchase) => { openActionMenuId.value = openActionMenuId.value === purchase.id ? null : purchase.id; };
const closeActionMenu = () => { openActionMenuId.value = null; };

const formatMoney = (value) => Number(value || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

watch(() => supplierForm.gstin, (gstin) => { supplierForm.gst_type = gstTypeForGstin(supplierForm.gst_type, gstin); });
watch(() => supplierForm.state_id, () => {
    if (supplierForm.city && !filteredSupplierCities.value.some((city) => city.name === supplierForm.city)) {
        supplierForm.city = '';
    }
});

onMounted(async () => {
    restoreDraftAfterProductCreate();
    await loadReferences();
    await addReturnedProduct();
    if (new URLSearchParams(window.location.search).get('action') === 'create' && !form.items.length) openPurchaseCreate();
    // Opened from the dashboard with a filter in the link.
    const query = new URLSearchParams(window.location.search);
    ['status', 'payment_status'].forEach((key) => { if (query.get(key)) filters[key] = query.get(key); });
    if (query.get('date') === 'today') filters.date_from = filters.date_to = new Date().toLocaleDateString('en-CA');
    showFilters.value = extraFilters.value > 0; // filters set by a link are shown
    const billId = Number(query.get('network_bill'));
    const billLink = query.get('network_link');
    if (Number(query.get('receipt'))) {
        await openReceiptBill(Number(query.get('receipt')));
        window.history.replaceState({}, document.title, window.location.pathname);
    }
    if (billId || billLink) {
        openBillImport(billId ? { bill_id: billId } : { token: billLink });
        window.history.replaceState({}, document.title, window.location.pathname);
    }
    if (form.items.length || form.id) {
        showPurchaseDrawer.value = true;
    }
    await loadPurchases();
});
</script>

<template>
    <Layout :page="page" :title="title">
        <template #topbar-title>
            <div class="bill-page-title"><span>PURCHASE MANAGEMENT</span><h1>Purchase Vouchers</h1><p>Draft purchases and post confirmed stock into the stock ledger.</p></div>
        </template>
        <div class="purchase-page">
            <PurchaseImports v-if="importsEnabled && showImports" :references="references" @close="showImports = false" @submitted="loadReferences();loadPurchases(1)" />
            <NetworkImport v-if="importing" :source="importing.source" :suppliers="references.suppliers" @close="importing = null" @ready="useImportedBill" />
            <div v-if="showPurchaseDrawer" class="drawer-backdrop" @click.self="closePurchaseDrawer">
                <aside class="drawer-panel">
                    <div class="drawer-heading">
                        <div><span>PURCHASE MANAGEMENT</span><h2>{{ viewOnly ? 'View Purchase ' + (form.voucher_number || '') : (form.id ? 'Edit Purchase ' + (form.voucher_number || '') : 'New Purchase') }}</h2></div>
                        <button type="button" @click="closePurchaseDrawer">Close</button>
                    </div>

                    <p v-if="editingPosted && !viewOnly" class="edit-note">{{ editingReversed ? 'This purchase was reversed.' : 'This purchase is already posted.' }} Change anything you need and click <strong>Save Changes</strong> &mdash; stock and accounts are corrected automatically and the voucher number stays the same.<template v-if="settledAmount > 0"> ₹{{ formatMoney(settledAmount) }} is paid by payment voucher and stays on this bill; Paid Amount includes it.</template></p>
                    <p v-if="form.goods_receipt_id && !viewOnly" class="edit-note">Made from goods receipt {{ receiptNumber }}. Its stock is already added; posting this bill counts the same goods only once. Check the rates, then click <strong>Confirm &amp; Post</strong>.</p>
                    <p v-if="form.network_source && !viewOnly" :class="['edit-note', { 'amount-differs': supplierTotalDiffers }]">Filled from the supplier's bill of ₹{{ formatMoney(form.supplier_total) }}.
                        <template v-if="supplierTotalDiffers"><strong>This purchase totals ₹{{ formatMoney(totals.grand_total) }}.</strong> Please check the items before saving.</template>
                        <template v-else>Check it, then click <strong>Confirm &amp; Post</strong>.</template></p>
                    <div class="bill-head" :inert="viewOnly">
                        <div class="head-supplier">
                            <div class="supplier-picker">
                                <SearchSelect v-model="form.supplier_id" label="Supplier" :options="references.suppliers" option-value-key="id" option-label-key="supplier_name" option-subtext-key="picker_note" select-placeholder="Type supplier name" required @selected="supplierPicked" />
                                <button type="button" class="secondary-action add-supplier-btn" @click="openSupplierCreate">Add Supplier</button>
                            </div>
                            <p v-if="selectedSupplier" class="supplier-note">
                                <span :class="['chip', { due: Number(selectedSupplier.due) > 0 }]">{{ Number(selectedSupplier.due) > 0 ? `To pay ₹${formatMoney(selectedSupplier.due)}` : 'Nothing pending' }}</span>
                                <span v-if="selectedSupplier.mobile">{{ selectedSupplier.mobile }}</span>
                                <span v-if="selectedSupplier.gstin">GSTIN {{ selectedSupplier.gstin }}</span>
                            </p>
                        </div>
                        <label>Supplier Invoice No<input v-model="form.supplier_invoice_number" placeholder="Bill number on supplier's invoice" /></label>
                        <label><span>Purchase Date <span class="required-mark">*</span></span><input v-model="form.purchase_date" type="date" /></label>
                        <label>Warehouse<select v-model="form.warehouse_id" @change="warehousePicked"><option value="">Select warehouse</option><option v-for="w in filteredWarehouses" :key="w.id" :value="w.id">{{ w.name }}</option></select></label>
                        <label>Tax Type<select v-model="form.tax_type"><option v-for="t in taxTypes" :key="t.value" :value="t.value">{{ t.value === 'intrastate' ? 'Same state (CGST + SGST)' : t.value === 'interstate' ? 'Other state (IGST)' : 'No tax (exempt)' }}</option></select></label>
                    </div>

                    <PurchaseItemsGrid :inert="viewOnly" :items="form.items" :totals="totals" v-model:search="productSearch" :tax-inclusive="ratesIncludeTax" @update:tax-inclusive="setRatesIncludeTax" :results="products" :searching="searchingProducts" :search-error="productSearchError" :search-complete="productSearchComplete" :readonly="viewOnly" @search="searchProducts" @pick="addProduct" @new-product="openProductMasterCreate" />

                    <div class="bill-bottom">
                        <div class="bill-extra" :inert="viewOnly">
                            <div class="pair">
                                <label>Transport / Other Charges<input v-model="form.other_charges" type="number" min="0" step="any" placeholder="Freight, cartage" /></label>
                                <label>Charges GST %<input v-model="form.other_charges_gst_rate" type="number" min="0" max="100" step="any" /></label>
                            </div>
                            <div class="pair">
                                <label>Payment<select v-model="paymentMode"><option value="unpaid">Unpaid (pay later)</option><option value="paid">Paid in full</option><option value="partial">Partly paid</option></select></label>
                                <label v-if="paymentMode === 'partial'">Paid Amount<input v-model="form.paid_amount" type="number" min="0" step="any" placeholder="Amount paid now" /></label>
                            </div>
                            <label>Remarks<input v-model="form.remarks" placeholder="Any note for this bill" /></label>
                            <details class="more">
                                <summary>More details (not required)</summary>
                                <div class="pair">
                                    <label>Supplier Invoice Date<input v-model="form.supplier_invoice_date" type="date" /></label>
                                    <label>Due Date<input v-model="form.due_date" type="date" /></label>
                                    <label>Bill Discount Type<select v-model="form.discount_type"><option v-for="d in discountTypes" :key="d.value" :value="d.value">{{ d.label }}</option></select></label>
                                    <label>Bill Discount<input v-model="form.discount_value" type="number" min="0" step="any" /></label>
                                    <label>Purchase Type<select v-model="form.purchase_type"><option v-for="t in purchaseTypes" :key="t.value" :value="t.value">{{ t.label }}</option></select></label>
                                    <label>Branch<select v-model="form.branch_id"><option value="">Select branch</option><option v-for="b in references.branches" :key="b.id" :value="b.id">{{ b.name }}</option></select></label>
                                </div>
                            </details>
                        </div>
                        <section class="bill-total" aria-label="Purchase totals" aria-live="polite">
                            <p v-if="totalsLoading || totalsError">{{ totalsLoading ? 'Updating totals…' : totalsError }}</p>
                            <dl>
                                <template v-for="entry in summaryEntries" :key="entry.key"><dt :class="{ 'summary-total': entry.key === 'grand_total' }">{{ entry.label }}</dt><dd :class="{ 'summary-total': entry.key === 'grand_total' }">{{ totals ? formatMoney(entry.value) : '—' }}</dd></template>
                            </dl>
                        </section>
                    </div>
                    <p v-if="editingPosted && !viewOnly && totals && Math.abs(Number(totals.grand_total) - originalTotal) >= 0.01" class="edit-note amount-differs" role="status">Total will change from ₹{{ formatMoney(originalTotal) }} to ₹{{ formatMoney(totals.grand_total) }}. Check it before saving.</p>
                    <div v-if="errorList.length" class="error-box" role="alert"><span v-for="message in errorList" :key="message">{{ message }}</span></div>
                    <div class="actions purchase-footer"><button type="button" @click="closePurchaseDrawer">{{ viewOnly ? 'Close' : 'Cancel' }}</button><template v-if="!viewOnly"><button v-if="!editingPosted" :disabled="saving" @click="savePurchase('draft')">Save Draft</button><button class="primary" :disabled="saving" @click="savePurchase('approved')">{{ saving ? 'Saving...' : (editingPosted ? 'Save Changes' : 'Confirm & Post') }}</button></template></div>
                </aside>
            </div>

            <div v-if="showSupplierModal" class="modal-backdrop" @click.self="closeSupplierCreate">
                <section class="modal-panel">
                    <div class="modal-heading">
                        <div><span>PURCHASE MASTER</span><h2>Add Supplier</h2></div>
                        <button type="button" @click="closeSupplierCreate">Close</button>
                    </div>
                    <div class="form-grid supplier-form-grid">
                        <label>Supplier Code<input v-model="supplierForm.supplier_code" placeholder="Auto if blank" /></label>
                        <label><span>Supplier Name <span class="required-mark">*</span></span><input v-model="supplierForm.supplier_name" placeholder="Supplier Name" /></label>
                        <label>Contact Person<input v-model="supplierForm.contact_person" placeholder="Contact Person" /></label>
                        <label><span>Mobile <span class="required-mark">*</span></span><input v-model="supplierForm.mobile" placeholder="9876543210" /></label>
                        <label>Phone<input v-model="supplierForm.phone" placeholder="Phone" /></label>
                        <label>Email<input v-model="supplierForm.email" placeholder="Email" /></label>
                        <label>GST Type<select v-model="supplierForm.gst_type"><option v-for="type in gstTypes" :key="type.value" :value="type.value">{{ type.label }}</option></select></label>
                        <label>GSTIN<input v-model="supplierForm.gstin" maxlength="15" placeholder="15-character GSTIN" /></label>
                        <label>PAN<input v-model="supplierForm.pan" maxlength="10" placeholder="PAN" /></label>
                        <SearchSelect v-model="supplierForm.state_id" label="State" :options="references.states" option-value-key="id" option-label-key="name" select-placeholder="Select State" />
                        <SearchSelect v-model="supplierForm.city" label="City" :options="filteredSupplierCities" option-value-key="name" option-label-key="name" select-placeholder="Search City" required allow-custom />
                        <label>Pincode<input v-model="supplierForm.pincode" maxlength="12" placeholder="Pincode" /></label>
                        <label>Credit Days<input v-model="supplierForm.credit_days" type="number" min="0" placeholder="Credit Days" /></label>
                        <label class="wide"><span>Billing Address</span><textarea v-model="supplierForm.billing_address" placeholder="Billing Address"></textarea></label>
                        <label class="wide">Shipping Address<textarea v-model="supplierForm.shipping_address" placeholder="Shipping Address"></textarea></label>
                    </div>
                    <div v-if="Object.keys(supplierErrors).length" class="error-box"><span v-for="(messages, field) in supplierErrors" :key="field">{{ messages[0] }}</span></div>
                    <div class="actions"><button type="button" @click="closeSupplierCreate">Cancel</button><button type="button" class="primary" :disabled="savingSupplier" @click="saveSupplierFromPurchase">{{ savingSupplier ? 'Saving...' : 'Save Supplier' }}</button></div>
                </section>
            </div>

            <section class="bq-cards" aria-label="Summary">
                <button type="button" class="bq-card" @click="quickFilter('today')"><span>Today’s Purchases</span><strong>₹{{ formatMoney(cards.today_total) }}</strong><small>{{ cards.today_count || 0 }} bills · tap to see</small></button>
                <button type="button" class="bq-card due" @click="quickFilter('due')"><span>To Pay</span><strong>₹{{ formatMoney(cards.to_pay) }}</strong><small>{{ cards.to_pay_count || 0 }} unpaid bills</small></button>
                <button type="button" class="bq-card draft" @click="quickFilter('draft')"><span>Draft Purchases</span><strong>{{ cards.drafts || 0 }}</strong><small>Stock is added after posting</small></button>
            </section>
            <section class="panel">
                <form class="bq-search" role="search" @submit.prevent="loadPurchases(1)">
                    <input v-model="filters.q" type="search" aria-label="Search purchases" placeholder="Search supplier name, voucher number or supplier bill number" />
                    <button type="submit">Search</button>
                    <button type="button" :aria-expanded="showFilters" @click="showFilters = !showFilters">Filters<b v-if="extraFilters">{{ extraFilters }}</b></button>
                    <button type="button" class="secondary-action bill-import-btn" @click="openBillImport()">From Supplier Bill</button>
                    <button v-if="importsEnabled" type="button" @click="showImports = true">Smart Import</button>
                    <button type="button" class="primary" @click="openPurchaseCreate">New Purchase</button>
                </form>
                <div class="bq-chips">
                    <button v-for="chip in chips" :key="chip.key" type="button" :class="{ active: activeChip === chip.key }" :aria-pressed="activeChip === chip.key" @click="quickFilter(chip.key)">{{ chip.label }}</button>
                </div>
                <div v-if="showFilters" class="bq-filters">
                    <SearchSelect v-model="filters.supplier_id" label="Supplier" :options="references.filter_suppliers || references.suppliers" option-value-key="id" option-label-key="supplier_name" option-subtext-key="picker_note" select-placeholder="All Suppliers" @selected="loadPurchases(1)" />
                    <SearchSelect v-model="filters.status" label="Status" :options="statusFilters" option-value-key="value" option-label-key="label" select-placeholder="All Status" @selected="loadPurchases(1)" />
                    <SearchSelect v-model="filters.payment_status" label="Payment" :options="paymentFilters" option-value-key="value" option-label-key="label" select-placeholder="All Payment" @selected="loadPurchases(1)" />
                    <label class="filter-field">From<input v-model="filters.date_from" type="date" @change="loadPurchases(1)" /></label>
                    <label class="filter-field">To<input v-model="filters.date_to" type="date" @change="loadPurchases(1)" /></label>
                    <div class="bq-filter-actions"><button type="button" class="ghost-action" @click="clearFilters">Clear</button></div>
                </div>
                <p v-if="payNotice" class="bp-done" role="status">{{ payNotice }} <button type="button" class="bq-link" @click="payNotice = ''">OK</button></p>
                <div v-if="pickedList.length || (isAdmin && payableHere.length > 1 && activeChip === 'due')" class="bp-bar" role="region" aria-label="Pay selected bills">
                    <template v-if="pickedList.length">
                        <span><b>{{ pickedList.length }}</b> bill{{ pickedList.length === 1 ? '' : 's' }} · {{ pickedSuppliers.length }} supplier{{ pickedSuppliers.length === 1 ? '' : 's' }} · <b>₹{{ formatMoney(pickedTotal) }}</b> to pay</span>
                        <button v-if="morePagesToPick" type="button" class="bq-link" :disabled="pickingAll" @click="pickEverything">{{ pickingAll ? 'Selecting…' : `Select all ${pagination.total} bills` }}</button>
                        <button type="button" class="bq-link" @click="clearPicked">Clear</button>
                        <button type="button" class="primary bp-go" @click="openPay">Pay selected</button>
                    </template>
                    <template v-else>
                        <span>Tick the bills you want to pay, or</span>
                        <button type="button" class="primary bp-go" :disabled="pickingAll" @click="pickEverything">{{ pickingAll ? 'Selecting…' : 'Select all unpaid bills' }}</button>
                    </template>
                </div>
                <div class="table-wrapper" :class="{ 'is-reloading': loading }">
                    <table class="bq-table">
                        <thead><tr><th v-if="isAdmin" class="bp-pick"><input type="checkbox" :checked="allHerePicked" :disabled="!payableHere.length" aria-label="Select all bills on this page that can be paid" title="Select all bills on this page that can be paid" @change="togglePage" /></th><th>Voucher</th><th>Date</th><th>Supplier</th><th v-if="showLocation">Branch</th><th v-if="showLocation">Warehouse</th><th class="num">Amount</th><th class="num">Due</th><th>Status</th><th v-if="showCreatedBy">Created By</th><th></th></tr></thead>
                        <tbody :class="{ 'is-loading': loading }">
                            <tr v-if="loading" class="loading-row"><td :colspan="columnCount"><AppLoadingState /></td></tr>
                            <tr v-for="purchase in purchases" :key="purchase.id" :class="{ 'bp-picked': picked[purchase.id] }">
                                <td v-if="isAdmin" class="bp-pick"><input v-if="payable(purchase)" type="checkbox" :checked="!!picked[purchase.id]" :aria-label="`Select ${purchase.voucher_number} to pay`" @change="togglePick(purchase)" /></td>
                                <td data-label="Voucher"><button type="button" class="bq-link" @click="viewPurchase(purchase)">{{ purchase.voucher_number }}</button></td>
                                <td data-label="Date">{{ formatDate(purchase.purchase_date) }}</td>
                                <td data-label="Supplier" class="bq-name">{{ purchase.supplier }}<small v-if="purchase.supplier_invoice_number">Bill no. {{ purchase.supplier_invoice_number }}</small></td>
                                <td v-if="showLocation" data-label="Branch">{{ purchase.branch || '-' }}</td>
                                <td v-if="showLocation" data-label="Warehouse">{{ purchase.warehouse || '-' }}</td>
                                <td data-label="Amount" class="num"><b>₹{{ formatMoney(purchase.grand_total) }}</b></td>
                                <td data-label="Due" class="num" :class="{ due: dueOf(purchase) > 0 }">{{ dueOf(purchase) > 0 ? `₹${formatMoney(dueOf(purchase))}` : '—' }}</td>
                                <td data-label="Status"><span class="bq-badge" :class="stateOf(purchase).tone">{{ stateOf(purchase).label }}</span></td>
                                <td v-if="showCreatedBy" data-label="Created By">{{ purchase.created_by || '-' }}</td>
                                <td class="bq-actions"><div class="row-actions">
                                    <button v-if="purchase.status === 'draft'" type="button" class="primary bq-quick" @click="editPurchase(purchase)">Complete</button>
                                    <button v-else-if="isAdmin && dueOf(purchase) > 0" type="button" class="secondary-action bq-quick pay-now" @click="recordPayment(purchase)">Pay</button>
                                    <button v-else type="button" class="bq-quick" @click="viewPurchase(purchase)">View</button>
                                    <RowActionMenu :open="openActionMenuId === purchase.id" :show-view="false" more-label="More" more-title="Purchase actions" @toggle="toggleActionMenu(purchase)" @close="closeActionMenu"><button type="button" @click="viewPurchase(purchase); closeActionMenu()">View</button><button v-if="isAdmin && ['approved','confirmed'].includes(purchase.status) && Number(purchase.balance_amount) > 0" type="button" @click="recordPayment(purchase); closeActionMenu()">Record Payment</button><button v-if="purchase.status === 'draft'" type="button" @click="editPurchase(purchase); closeActionMenu()">Edit</button><button v-if="['approved','confirmed'].includes(purchase.status)" type="button" @click="revisePurchase(purchase); closeActionMenu()">Edit</button><button v-if="canEditClosed(purchase)" type="button" @click="editPurchase(purchase); closeActionMenu()">Edit</button><button v-if="purchase.status === 'draft'" type="button" @click="simpleAction(PurchaseApi.approvePurchase, purchase, 'Post purchase?'); closeActionMenu()">Post</button><button type="button" @click="simpleAction(PurchaseApi.duplicatePurchase, purchase); closeActionMenu()">Copy</button><button v-if="purchase.status === 'draft'" type="button" class="danger" @click="simpleAction(PurchaseApi.cancelPurchase, purchase, 'Cancel draft?'); closeActionMenu()">Cancel</button><button v-if="isAdmin && ['approved','confirmed'].includes(purchase.status)" type="button" class="danger" @click="reversePurchase(purchase); closeActionMenu()">Reverse</button></RowActionMenu>
                                </div></td>
                            </tr>
                            <tr v-if="!purchases.length && !loading"><td :colspan="columnCount" class="empty">No purchases found. <button v-if="activeChip !== 'all'" type="button" class="bq-link" @click="clearFilters">Show all purchases</button></td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="pagination"><button :disabled="pagination.current_page <= 1 || loading" @click="loadPurchases(pagination.current_page - 1)">Previous</button><span>{{ loading ? 'Loading…' : `${pagination.from || 0}-${pagination.to || 0} of ${pagination.total || 0}` }}</span><button :disabled="pagination.current_page >= pagination.last_page || loading" @click="loadPurchases(pagination.current_page + 1)">Next</button></div>
            </section>
        </div>
        <template v-if="payOpen">
            <div class="bp-backdrop" @click="payOpen = false"></div>
            <aside class="bp-drawer" role="dialog" aria-modal="true" aria-label="Pay selected bills">
                <header><strong>Pay {{ pickedList.length }} bill{{ pickedList.length === 1 ? '' : 's' }}</strong><button type="button" @click="payOpen = false">Close</button></header>
                <div class="bp-body">
                    <p class="bp-total">₹{{ formatMoney(pickedTotal) }}<small>full balance of every selected bill</small></p>
                    <table class="bp-suppliers"><thead><tr><th>Supplier</th><th class="num">Bills</th><th class="num">Pays</th></tr></thead><tbody>
                        <tr v-for="g in pickedSuppliers" :key="g.supplier"><td>{{ g.supplier }}</td><td class="num">{{ g.bills }}</td><td class="num"><b>₹{{ formatMoney(g.total) }}</b></td></tr>
                    </tbody></table>
                    <p class="bp-hint">One payment voucher is made for each supplier. If one fails, none is saved.</p>
                    <label>Payment date<input v-model="payForm.payment_date" type="date" /></label>
                    <label>How are you paying?<select v-model="payForm.payment_mode" @change="modeChanged"><option value="cash">Cash</option><option value="bank_transfer">Bank transfer</option><option value="upi">UPI</option><option value="cheque">Cheque</option><option value="card">Card</option></select></label>
                    <label>{{ payForm.payment_mode === 'cash' ? 'Cash account' : 'Bank account' }}<select v-model="payForm.cash_bank_account_id"><option v-for="a in accountsForMode" :key="a.id" :value="a.id">{{ a.account_name }}</option></select></label>
                    <p v-if="!accountsForMode.length" class="bp-error">There is no {{ payForm.payment_mode === 'cash' ? 'cash' : 'bank' }} account. Add one in Accounts first.</p>
                    <label>Reference / UTR / cheque no. (optional)<input v-model="payForm.reference_number" maxlength="255" /></label>
                    <p v-if="payError" class="bp-error" role="alert">{{ payError }}</p>
                </div>
                <footer><button type="button" class="primary" :disabled="payBusy || !payForm.cash_bank_account_id || !payForm.payment_date" @click="payChosen">{{ payBusy ? 'Paying…' : `Pay ₹${formatMoney(pickedTotal)}` }}</button></footer>
            </aside>
        </template>
    </Layout>
</template>

<style scoped>
.purchase-page{padding:4px 0 28px}.page-heading,.toolbar,.actions,.pagination,.row-actions,.modal-heading,.drawer-heading{display:flex;align-items:center;justify-content:space-between;gap:10px}.page-heading{margin-bottom:18px}.page-heading span,.modal-heading span,.drawer-heading span{color:#2457d6;font-size:10px;font-weight:800;letter-spacing:1.2px}.page-heading h1{margin:0;color:#142139;font-weight:800}.page-heading p{margin:6px 0 0;color:#758197;font-size:13px}.panel{margin-bottom:18px;padding:18px;background:#fff;border:1px solid #dfe6ef;border-radius:8px}.form-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}.form-grid label{display:grid;gap:5px;color:#667085;font-size:11px;font-weight:800}.form-grid :deep(.search-select){display:block}.toolbar :deep(.search-select){width:220px;min-width:0}.toolbar :deep(.search-select-hint){display:none}.required-mark{color:#dc2626;font-weight:900;margin-left:3px}input,select,textarea,button{min-height:38px;padding:8px 10px;color:#344159;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font-size:12px}textarea{min-height:72px;resize:vertical}button{font-weight:750;cursor:pointer}.primary{color:#fff;background:#2457d6;border-color:#2457d6}.secondary-action{color:#2457d6;background:#edf4ff;border-color:#cfe0ff}.danger{color:#d23f49;background:#fff3f4;border-color:#ffd6da}.supplier-picker{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:end;gap:8px}.add-supplier-btn{height:38px;align-self:end;white-space:nowrap}.product-search{position:relative;z-index:1;margin:14px 0}.product-search-row{display:flex;gap:10px}.product-search-row input{flex:1;min-width:0}.product-search-row button{white-space:nowrap}.search-results{position:absolute;z-index:20;top:calc(100% + 6px);left:0;right:0;display:grid;max-height:220px;overflow:auto;background:#fff;border:1px solid #dce4ef;border-radius:9px;box-shadow:0 12px 30px rgba(15,34,66,.12)}.search-results button{display:grid;justify-items:start;border:0;border-bottom:1px solid #eef2f6;border-radius:0}.table-wrapper{overflow-x:auto}table{width:100%;border-collapse:collapse}th{padding:12px 8px;color:#69758a;background:#f8fafc;border-bottom:1px solid #e7ecf2;text-align:left;white-space:nowrap;font-size:10px;font-weight:800;text-transform:uppercase}td{padding:11px 8px;color:#27344c;border-bottom:1px solid #edf1f5;white-space:nowrap;font-size:12px}td input,td select{min-width:92px}td span,.search-results span{display:block;color:#7a869a;font-size:10px}.action-cell{width:1%;text-align:right}.action-cell .row-actions{justify-content:flex-end}.actions,.pagination{justify-content:flex-end;margin-top:12px}.toolbar{justify-content:space-between;margin-bottom:12px;flex-wrap:wrap}.drawer-panel{width:min(1320px,calc(100vw - 24px))!important}.bill-head{display:grid;grid-template-columns:minmax(0,2fr) repeat(4,minmax(0,1fr));gap:12px;align-items:start}.bill-head label,.bill-extra label{display:grid;gap:5px;color:#667085;font-size:11px;font-weight:800}.bill-head input,.bill-head select,.bill-extra input,.bill-extra select{width:100%;min-width:0}.head-supplier :deep(.search-select){display:block}.head-supplier :deep(.search-select-hint){display:none}.supplier-note{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:6px 0 0;color:#758197;font-size:11px}.chip{padding:3px 9px;color:#168757;background:#eaf8f1;border-radius:999px;font-weight:800}.chip.due{color:#b02a34;background:#fdecee}.bill-bottom{display:grid;grid-template-columns:minmax(0,1.4fr) minmax(280px,.8fr);gap:18px;align-items:start}.bill-extra{display:grid;gap:10px}.pair{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.more summary{cursor:pointer;color:#2457d6;font-size:12px;font-weight:800;margin:4px 0 10px}.bill-total{padding:14px 16px;background:#f8fafc;border:1px solid #e3e9f2;border-radius:10px}.bill-total p{margin:0 0 8px;color:#758197;font-size:12px}.bill-total dl{display:grid;grid-template-columns:1fr auto;gap:7px 16px;margin:0;font-size:13px}.bill-total dt{color:#475569}.bill-total dd{margin:0;text-align:right;font-weight:700}.bill-total .summary-total{padding-top:8px;border-top:1px solid #dfe6ef;color:#142139;font-size:18px;font-weight:800}@media(max-width:1100px){.bill-head{grid-template-columns:repeat(2,minmax(0,1fr))}.head-supplier{grid-column:1/-1}.bill-bottom{grid-template-columns:minmax(0,1fr)}}@media(max-width:600px){.bill-head,.pair{grid-template-columns:minmax(0,1fr)}}.edit-note{margin:0 0 12px;padding:10px 12px;color:#1d4ed8;background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;font-size:12px}.edit-note.amount-differs{color:#92400e;background:#fffbeb;border-color:#fde68a}.pay-now{display:block;min-height:26px;margin-top:6px;padding:3px 12px;font-size:11px}.filter-field{display:grid;gap:5px;color:#667085;font-size:11px;font-weight:800}.filter-group{display:flex;align-items:end;gap:10px;flex-wrap:wrap}.ghost-action{color:#475569;background:#f8fafc;border-color:#dfe6ef}.toolbar > .primary{margin-left:auto;white-space:nowrap}.badge{padding:5px 8px;border-radius:7px;background:#edf2ff;color:#2457d6;font-size:10px;font-weight:800;text-transform:capitalize}.due{color:#b42318;font-weight:800}.badge.pay{background:#fff4e5;color:#b54708}.badge.pay.paid{background:#eaf8f1;color:#168757}.badge.pay.partial{background:#edf2ff;color:#2457d6}.badge.approved,.badge.confirmed{color:#168757;background:#eaf8f1}.badge.cancelled,.badge.reversed{color:#d23f49;background:#fff3f4}.empty{padding:28px!important;color:#8490a2;text-align:center}.error-box{display:grid;gap:4px;margin-top:12px;padding:10px;color:#96333a;background:#fff3f4;border:1px solid #ffd4d8;border-radius:8px;font-size:11px}.is-loading tr:not(.loading-row){opacity:.38}.loading-row td{padding:14px 10px}.skeleton-line{display:block;width:100%;height:12px;border-radius:999px;background:linear-gradient(90deg,#eef3fb 25%,#f8fbff 38%,#eef3fb 63%);background-size:240% 100%;animation:shimmer 1.05s ease-in-out infinite}.skeleton-line.w-1{width:46%}.skeleton-line.w-2{width:64%}.skeleton-line.w-3{width:78%}.skeleton-line.w-4{width:92%}@keyframes shimmer{0%{background-position:120% 0}100%{background-position:-120% 0}}.drawer-backdrop{position:fixed;z-index:950;inset:0;display:flex;justify-content:flex-end;background:rgba(15,23,42,.38)}.drawer-panel{width:min(1120px,calc(100vw - 28px));height:100vh;overflow:auto;padding:18px;background:#fff;border-left:1px solid #dfe6ef;box-shadow:-24px 0 70px rgba(15,23,42,.2)}.drawer-heading{position:sticky;z-index:30;top:0;margin:-18px -18px 16px;padding:16px 18px;background:#fff;border-bottom:1px solid #edf1f5}.drawer-heading h2{margin:2px 0 0;color:#142139;font-size:20px}.modal-backdrop{position:fixed;z-index:1000;inset:0;display:grid;place-items:center;padding:20px;background:rgba(15,23,42,.42)}.modal-panel{width:min(920px,100%);max-height:calc(100vh - 40px);overflow:auto;padding:18px;background:#fff;border:1px solid #dfe6ef;border-radius:8px;box-shadow:0 24px 70px rgba(15,23,42,.22)}.modal-heading{margin-bottom:14px}.modal-heading h2{margin:2px 0 0;color:#142139;font-size:20px}.supplier-form-grid .wide{grid-column:span 2}@media(max-width:1000px){.form-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:700px){.page-heading,.toolbar,.product-search-row,.modal-heading,.drawer-heading{align-items:stretch;flex-direction:column}.form-grid{grid-template-columns:1fr}.toolbar :deep(.search-select){min-width:0;width:100%}.filter-group{width:100%;align-items:stretch}.toolbar > .primary{width:100%;margin-left:0}.supplier-picker{grid-template-columns:1fr}.supplier-form-grid .wide{grid-column:auto}.drawer-panel{width:100vw}}
/* Keep sticky purchase cells inside the table's own stacking context. */
.drawer-panel .table-wrapper{isolation:isolate;z-index:0}

.drawer-panel{width:min(1360px,calc(100vw - 32px))}
.drawer-panel > .form-grid{align-items:start;gap:16px 12px}
.drawer-panel > .form-grid > label{align-content:start}
.drawer-panel > .form-grid :deep(.search-select-hint){display:none}
.purchase-items{position:relative;isolation:isolate;min-width:0}
.items-heading,.item-heading{display:flex;align-items:center;justify-content:space-between;gap:16px}
.items-heading h3,.purchase-summary h3{margin:0;font-size:15px;color:#142139}
.items-heading{margin:20px 0 10px}.items-heading>span{font-size:12px;color:#758197}
.purchase-item{padding:16px;margin-bottom:12px;border:1px solid #dfe6ef;border-radius:8px;background:#fff}
.item-heading{margin-bottom:16px;padding-bottom:12px;border-bottom:1px solid #edf1f5}.item-identity{flex:1;min-width:0}.item-identity strong{display:block;overflow-wrap:anywhere;font-size:14px;color:#142139}.item-identity span,.line-amount span{display:block;font-size:11px;color:#758197;margin-top:4px}.line-amount{text-align:right;white-space:nowrap}.line-amount strong{display:block;margin-top:4px;font-size:16px;color:#142139}
.item-fields{display:grid;grid-template-columns:repeat(3,minmax(0,1fr)) minmax(180px,1.6fr) repeat(3,minmax(0,1fr));gap:12px}
.item-fields label,.inventory-fields label{display:grid;align-content:start;gap:6px;font-size:11px;font-weight:750;color:#667085;min-width:0}
.item-fields input,.item-fields select,.inventory-fields input,.inventory-fields select{width:100%;min-width:0;height:40px;box-sizing:border-box}
.discount-input{display:grid;grid-template-columns:80px minmax(0,1fr);gap:5px}
.inventory-details{margin-top:14px;border-top:1px solid #edf1f5;padding-top:12px}.inventory-details summary{cursor:pointer;font-size:12px;font-weight:750;color:#2457d6}.inventory-details summary span{font-weight:400;color:#758197;margin-left:8px}
.inventory-fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;margin-top:12px}
.purchase-summary{display:flex;justify-content:space-between;align-items:start;gap:24px;background:#f8fafc;border:1px solid #dfe6ef;border-radius:8px;padding:18px;margin:20px 0}.purchase-summary p{font-size:12px;color:#758197}.purchase-summary dl{display:grid;grid-template-columns:minmax(170px,1fr) minmax(100px,auto);gap:9px 24px;margin:0;font-size:12px}.purchase-summary dd{margin:0;text-align:right;font-variant-numeric:tabular-nums;font-weight:750}.summary-total{font-size:16px;border-top:1px solid #dfe6ef;padding-top:12px;color:#142139}
.purchase-footer{position:sticky;bottom:-18px;z-index:25;background:#fff;border-top:1px solid #dfe6ef;padding:14px 18px;margin:18px -18px -18px;box-shadow:0 -6px 18px rgba(15,23,42,.04)}
@media(max-width:1150px){.item-fields{grid-template-columns:repeat(4,minmax(0,1fr))}.item-discount{grid-column:span 2}}
@media(max-width:700px){.drawer-panel{width:100vw}.item-fields{grid-template-columns:repeat(2,minmax(0,1fr))}.inventory-fields{grid-template-columns:repeat(2,minmax(0,1fr))}.item-heading{flex-wrap:wrap}.item-identity{flex-basis:100%}.purchase-summary{flex-direction:column}.purchase-summary dl{width:100%}.purchase-footer{flex-wrap:wrap}.inventory-details summary span{display:block;margin:5px 0 0}}
@media(max-width:400px){.inventory-fields{grid-template-columns:1fr}}

th.bp-pick,td.bp-pick{width:44px;padding:0!important;text-align:center}.bp-pick input[type=checkbox]{width:18px!important;height:18px!important;min-height:0!important;padding:0!important;margin:0;cursor:pointer;accent-color:#2457d6}
.bq-table tr.bp-picked td{background:#f1f6ff}
.bp-bar{display:flex;flex-wrap:wrap;align-items:center;gap:6px 16px;margin:12px 0 0;padding:11px 14px;background:#eef4ff;border:1px solid #c9d9fb;border-radius:10px;color:#1c2f5c;font-size:14px}.bp-bar .bq-link{font-weight:800}.bp-go{margin-left:auto;min-height:40px;padding:8px 18px;font-weight:800}
.bp-done{margin:12px 0 0;padding:10px 14px;background:#e9f8f0;border:1px solid #b6e6cc;border-radius:10px;color:#0f6a41;font-weight:700}
.bp-backdrop{position:fixed;inset:0;z-index:1500;background:rgba(15,23,42,.45)}
.bp-drawer{position:fixed;top:0;right:0;bottom:0;z-index:1501;display:flex;flex-direction:column;width:min(460px,100vw);background:#fff;box-shadow:-12px 0 40px rgba(15,23,42,.25)}
.bp-drawer header,.bp-drawer footer{display:flex;align-items:center;justify-content:space-between;padding:14px 18px;border-bottom:1px solid #e6ebf3}.bp-drawer footer{border:0;border-top:1px solid #e6ebf3}.bp-drawer footer button{width:100%;min-height:46px;font-size:15px;font-weight:900}
.bp-body{display:grid;gap:12px;align-content:start;padding:16px 18px;overflow:auto;flex:1}.bp-body label{display:grid;gap:5px;color:#475569;font-size:13px;font-weight:800}.bp-body input,.bp-body select{min-height:42px;padding:8px 12px;font-size:15px}
.bp-total{margin:0;font-size:30px;font-weight:900;color:#142139}.bp-total small{display:block;font-size:12px;font-weight:600;color:#758197}
.bp-suppliers{width:100%;border-collapse:collapse;font-size:14px}.bp-suppliers th{padding:6px 4px;color:#758197;font-size:11px;text-align:left;text-transform:uppercase}.bp-suppliers td{padding:8px 4px;border-top:1px solid #edf1f7}.bp-suppliers .num{text-align:right}
.bp-hint{margin:0;color:#64748b;font-size:13px}.bp-error{margin:0;padding:9px 12px;background:#fdecee;border-radius:8px;color:#b02a34;font-size:13px;font-weight:700}
</style>
