<script setup>
import { closeSuggestions } from '../Support/closeSuggestions.js';
import PartyPicker from '../Components/Common/PartyPicker.vue';
import { showStockHelp } from '../Support/stockHelp.js';
import CameraScanner from '../Components/Common/CameraScanner.vue';
import { focusScanBox, useScanAnywhere } from '../Support/scanAnywhere.js';
import { gstTypes, gstTypeForGstin } from '../Components/Form/gstTypes.js';
import { allowsFraction, applyBillRate, applyPackRate, fixedPackOf, fixedPacksOfSize, hasAmbiguousPackSize, isFixedPack, packName, packFields, selectFixedPack, syncFixedPack } from '../Support/packRates.js';
import { lineSaving, saleLine, saleSaving, saleSums } from '../Support/saleTotals.js';
import { computed, nextTick, onMounted, onUnmounted, reactive, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import Layout from './Layout.vue';
import SalesApi from './Sales/SalesApi';
import ActionFooter from '@/Components/Billing/ActionFooter.vue';
import FilterCard from '@/Components/Billing/FilterCard.vue';
import PaymentPanel from '@/Components/Billing/PaymentPanel.vue';
import SerialAssignment from '../Components/Common/SerialAssignment.vue';
import PackingSelection from '@/Components/Billing/PackingSelection.vue';
import DispatchDetailsFields from '@/Components/Billing/DispatchDetailsFields.vue';
import { blankDispatch, dispatchFrom } from '../Support/dispatchDetails.js';
import ProductTable from '@/Components/Billing/ProductTable.vue';
import SummaryCard from '@/Components/Billing/SummaryCard.vue';
import AppToast from '@/Components/Common/AppToast.vue';
import PosOfflineStatus from '@/Components/Billing/PosOfflineStatus.vue';
import PosPendingBills from '@/Components/Billing/PosPendingBills.vue';
import PosRecovery from '@/Components/Billing/PosRecovery.vue';
import { createOfflineDatabase } from '../Support/offlineDatabase.js';
import { offlineBasePath, offlineScope } from '../Support/offlineContext.js';
import { enrollOfflineAccess, hasOfflineAccess } from '../Support/offlineAccess.js';
import { catalogExpired, catalogRequest } from '../Support/offlineStorage.js';
import { syncOfflineCounter } from '../Support/offlineSync.js';
import { beginOnlineAttempt, findOfflineProducts, offlineBillForPrint, offlineReferences, pendingBills, resolveOnlineAttempt, saveOfflineCashSale, unsupportedOfflineInventory } from '../Support/offlineSales.js';
import { preferredOfflinePrintFormat, renderOfflineBill } from '../Support/offlineBillPrint.js';

const props = defineProps({
    page: { type: String, default: 'pos' },
    title: { type: String, default: 'POS Billing' },
    role_id: { type: [Number, String], default: 2 },
    endpoints: { type: Object, default: () => ({}) },
    offlineCatalogUrl: { type: String, default: null },
    offlinePilotCounters: { type: Array, default: null },
    offlineWorkspace: { type: Object, default: null },
    context: { type: Object, default: () => ({}) },
    pos: { type: Object, default: () => ({ categories: [], recent_products: [], held_bills: [] }) },
});
const inertiaPage = props.offlineWorkspace ? null : usePage();
const operatorId = computed(() => Number(props.offlineWorkspace?.operator_id || inertiaPage?.props.auth?.user?.id));
const localBase = props.offlineCatalogUrl ? offlineBasePath(props.offlineCatalogUrl) : null;
const localDb = localBase && window.isSecureContext && typeof crypto.randomUUID === 'function'
    ? createOfflineDatabase(localBase) : null;
const localMode = ref(Boolean(props.offlineWorkspace));
const localStatus = ref({ connection: 'Checking API', locked: false, downloaded: false });
const localCatalog = ref(null);
const catalogRefreshRequired = ref(false);
const localCartPrice = ref(null);
const localBills = ref([]);
// The backup / recovery panel is for support staff only: open POS with ?recovery=1.
const showRecovery = new URLSearchParams(window.location.search).has('recovery');
const accessEnrolled = ref(localBase ? hasOfflineAccess(localBase) : true);
const preparingLocal = ref(false);
let sessionChannel;
let disposed = false;
let syncTimer;
const syncRunning = ref(false);
const syncMessage = ref('');
const browserOnline = ref(navigator.onLine);

const today = new Date().toISOString().slice(0, 10);
const localDate = () => {
    const now = new Date();
    return new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
};
const scanInput = ref(null);
const cameraOpen = ref(false);
const counterDetailsOpen = ref(false);
const saleActionsOpen = ref(false);

function goToPayment() {
    const panel = document.getElementById('payment-panel');
    panel?.focus({ preventScroll: true });
    panel?.scrollIntoView({ block: 'start' });
}
const customerSelect = ref(null);
const search = ref('');
const productResults = ref([]);
closeSuggestions('.pos-autocomplete', () => { productResults.value = []; });
const references = ref({ customers: [], branches: [], warehouses: [], payment_methods: [] });
const heldBills = ref([...(props.pos.held_bills || [])]);
const recentProducts = ref([...(props.pos.recent_products || [])]);
const paymentMode = ref('cash');
const saving = ref(false);
const packingShortage = ref(false);
const submissionKey = ref(null);
const packingOverride = ref('');
const canOverridePacking = computed(() => [1, 2].includes(Number(props.role_id)));

function newSubmissionKey() {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
}
const savingAction = ref('');
const scanning = ref(false);
const message = ref('');
const messageTone = ref('info');
const lastSale = ref(null);
const lastOfflineUuid = ref(null);
const offlinePrintWindows = new Set();
const invoiceStatus = ref('draft');
const scannerFocused = ref(false);
const highlightedRowKey = ref('');
const customerMobileLookup = ref('');
const customerLookup = ref({ status: '', message: '', normalized_mobile: '' });
const customerInsight = ref(null);
const showQuickCustomer = ref(false);
const sharingWhatsApp = ref(false);
const postSaleActions = reactive({
    printA4: false,
    printThermal: false,
    whatsapp: false,
});
// A new item is added in Product Master; the bill in this tab is kept.
const canAddProduct = computed(() => !localMode.value && [1, 2].includes(Number(props.role_id)));
const canChangeCounterScope = computed(() => !localMode.value && Number(props.role_id || 0) === 1);
let customerLookupTimer = null;
let toastTimer = null;
let syncingCustomerLookup = false;

const quickCustomer = reactive({
    customer_name: '',
    mobile: '',
    whatsapp_number: '',
    whatsapp_same_as_mobile: true,
    gstin: '',
    gst_type: 'unregistered',
    email: '',
    billing_address: '',
    shipping_address: '',
});

const form = reactive({
    id: null,
    branch_id: props.context?.branch?.id || '',
    warehouse_id: props.offlineWorkspace?.warehouse_id || '',
    customer_id: '',
    invoice_date: today,
    sale_type: 'cash',
    invoice_type: 'retail_invoice',
    tax_type: 'intrastate',
    voucher_discount_type: '',
    voucher_discount_value: '',
    shipping_amount: '',
    other_charges: '',
    remarks: '',
    reference_number: '',
    terms_and_conditions: '',
    ...blankDispatch(),
    items: [],
    payments: [],
});

const counter = computed(() => {
    const scope = offlineScope(operatorId.value, props.context?.business?.id, form.branch_id, form.warehouse_id);
    if (!scope || !props.offlinePilotCounters) return scope;
    return props.offlinePilotCounters.some((entry) => Number(entry.branch_id) === scope.branch_id
        && Number(entry.warehouse_id) === scope.warehouse_id) ? scope : null;
});
const contextSettings = computed(() => localCatalog.value?.settings || props.context?.settings || {});
const currencySymbol = computed(() => contextSettings.value.currency_symbol || '₹');
const printSettings = computed(() => ({
    defaultFormat: ['a4', 'thermal'].includes(contextSettings.value.default_print_format) ? contextSettings.value.default_print_format : 'a4',
    autoPrint: Boolean(contextSettings.value.auto_print_after_payment),
    showThermalLogo: contextSettings.value.show_logo_on_thermal_receipt !== false,
    thermalPaperWidth: contextSettings.value.thermal_paper_width || '80mm',
}));
const defaultPrintFormat = computed(() => printSettings.value.defaultFormat);
const primaryPrintLabel = computed(() => defaultPrintFormat.value === 'thermal' ? 'Print Receipt' : 'Print A4 Invoice');
const customers = computed(() => references.value.customers || []);
const paymentMethods = computed(() => references.value.payment_methods || []);
const selectedCustomer = computed(() => customers.value.find((customer) => Number(customer.id) === Number(form.customer_id)));
const lastSaleCustomer = computed(() => customers.value.find((customer) => Number(customer.id) === Number(lastSale.value?.customer_id)));
const selectedIsWalkIn = computed(() => !selectedCustomer.value || selectedCustomer.value.customer_type === 'walk_in');
const hasCustomerGstin = computed(() => Boolean(selectedCustomer.value?.gstin));
const invoicePartyType = computed(() => form.invoice_type === 'bill_of_supply' ? 'BOS' : (form.invoice_type === 'tax_invoice' ? 'B2B' : 'B2C'));
const invoicePartyLabel = computed(() => {
    if (invoicePartyType.value === 'BOS') return 'Bill of Supply';
    if (invoicePartyType.value === 'B2B') return hasCustomerGstin.value ? 'B2B (With GSTIN)' : 'B2B (GSTIN Optional)';
    return 'B2C (Without GSTIN)';
});
const priceType = computed(() => selectedCustomer.value?.price_type || 'retail');
const selectedBranch = computed(() => references.value.branches.find((branch) => Number(branch.id) === Number(form.branch_id)));
const selectedWarehouse = computed(() => references.value.warehouses.find((warehouse) => Number(warehouse.id) === Number(form.warehouse_id)));
const filteredWarehouses = computed(() => {
    const all = references.value.warehouses || [];
    return form.branch_id ? all.filter((warehouse) => Number(warehouse.branch_id || 0) === Number(form.branch_id)) : all;
});
const methodByType = (type) => paymentMethods.value.find((method) => method.type === type) || null;

const line = (item) => saleLine(item, form.tax_type, form.invoice_type);

const totals = computed(() => {
    const sums = saleSums(form);
    const subtotal = sums.subtotal;
    const { mrpTotal, saved } = saleSaving(form);
    const { grand, tax } = sums;
    const paid = form.payments.reduce((sum, payment) => sum + Number(payment.amount || 0), 0);
    return {
        subtotal,
        taxable: sums.taxable,
        mrpTotal,
        priceSaving: saved,
        discount: sums.lineDiscount + sums.voucherDiscount,
        tax,
        roundOff: sums.roundOff,
        grand,
        paid,
        balance: Math.max(0, grand - paid),
        change: Math.max(0, paid - grand),
    };
});

const totalQuantity = computed(() => form.items.reduce((sum, item) => sum + Number(item.quantity || 0), 0));
const savingPercent = computed(() => totals.value.mrpTotal > 0 ? (totals.value.priceSaving / totals.value.mrpTotal) * 100 : 0);

const paymentStatus = computed(() => {
    if (invoiceStatus.value === 'cancelled') return 'cancelled';
    if (invoiceStatus.value === 'hold') return 'hold';
    if (totals.value.grand <= 0) return 'draft';
    if (totals.value.paid >= totals.value.grand) return 'paid';
    if (totals.value.paid > 0) return 'partial';
    return 'draft';
});
const statusLabel = computed(() => ({ draft: 'Draft', hold: 'Hold', paid: 'Paid', partial: 'Partial', cancelled: 'Cancelled' }[paymentStatus.value] || 'Draft'));
const hasInclusiveTax = computed(() => form.items.some((item) => item.tax_inclusive && (Number(item.gst_rate || 0) + Number(item.cess_rate || 0)) > 0));
const manualDiscountLabel = computed(() => {
    const value = Number(form.voucher_discount_value || 0);
    if (!form.voucher_discount_type || value <= 0) return 'No manual discount';
    return form.voucher_discount_type === 'percentage' ? `${value}% manual discount` : `${formatMoney(value)} manual discount`;
});
const summaryRows = computed(() => [
    { label: 'MRP Total', value: formatMoney(totals.value.mrpTotal) },
    { label: 'You Saved on MRP', value: formatMoney(totals.value.priceSaving), saving: true },
    { label: 'Selling Price Total', value: formatMoney(totals.value.subtotal), divider: true },
    { label: 'Additional Discount', value: formatMoney(totals.value.discount) },
    { label: 'Taxable Value', value: formatMoney(totals.value.taxable) },
    { label: hasInclusiveTax.value ? 'Tax (included)' : 'Total Tax', value: formatMoney(totals.value.tax) },
    { label: 'Round-off', value: formatMoney(totals.value.roundOff) },
    { label: 'Grand Total', value: formatMoney(totals.value.grand), grand: true },
]);
const hasCartItems = computed(() => form.items.length > 0);
const footerState = computed(() => {
    if (!hasCartItems.value) return 'Scan a product to start billing';
    if (paymentMode.value === 'credit') return 'Unpaid sale';
    if (totals.value.balance > 0) return `Balance ${formatMoney(totals.value.balance)}`;
    if (totals.value.change > 0) return `Change ${formatMoney(totals.value.change)}`;
    return 'Ready to complete';
});

const formatMoney = (value) => `${currencySymbol.value}${Number(value || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
const productLineTotal = (item) => formatMoney(line(item).total);
const productLineDetails = (item) => {
    const detail = line(item);
    return {
        taxable: formatMoney(detail.taxable),
        gstAmount: formatMoney(detail.tax),
        total: formatMoney(detail.total),
        saving: lineSaving(item, detail),
    };
};
let lastToast = '';
const showToast = (text, tone = 'info') => {
    lastToast = text;
    if (toastTimer) clearTimeout(toastTimer);
    message.value = text;
    messageTone.value = tone;
    toastTimer = window.setTimeout(() => {
        message.value = '';
        toastTimer = null;
    }, tone === 'error' ? 5200 : 3600);
};
const formatDate = (value) => value ? new Date(value).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }) : '-';
const applyManualDiscount = () => {
    const value = Number(form.voucher_discount_value || 0);
    if (value <= 0) {
        form.voucher_discount_type = '';
        form.voucher_discount_value = '';
    } else if (!form.voucher_discount_type) {
        form.voucher_discount_type = 'amount';
    }
    syncPaymentAmount();
};
const clearManualDiscount = () => {
    form.voucher_discount_type = '';
    form.voucher_discount_value = '';
    syncPaymentAmount();
};
const firstWarehouseForBranch = (branchId = form.branch_id) => {
    const warehouses = references.value.warehouses || [];
    if (!warehouses.length) return '';
    return (branchId
        ? warehouses.find((warehouse) => Number(warehouse.branch_id || 0) === Number(branchId))
        : warehouses[0])?.id || warehouses[0]?.id || '';
};
const ensureDefaultCounterScope = () => {
    if (!form.branch_id) {
        form.branch_id = props.context?.branch?.id || references.value.branches?.[0]?.id || '';
    }
    if (!form.warehouse_id) {
        form.warehouse_id = firstWarehouseForBranch(form.branch_id);
    }
};
const updateCustomerTaxTreatment = () => {
    const customer = selectedCustomer.value;
    if (!customer || customer.customer_type === 'walk_in') {
        form.invoice_type = 'retail_invoice';
        form.tax_type = 'intrastate';
        return;
    }
    form.invoice_type = customer.gstin ? 'tax_invoice' : 'retail_invoice';
    // Start from the same state, so the last customer's "Interstate" does not carry over.
    form.tax_type = 'intrastate';
    const sourceStateId = localCatalog.value?.settings.branch?.state_id || props.context?.branch?.state_id || props.context?.business?.state_id;
    if (customer.state_id && sourceStateId) {
        form.tax_type = Number(customer.state_id) === Number(sourceStateId) ? 'intrastate' : 'interstate';
    }
};
const stockKey = (item) => `${item.product_id}-${item.product_variant_id || 0}-${item.batch_id || 0}`;
const rowKey = (item) => `${stockKey(item)}-${item.pack_snapshot?.factor || 'loose'}-${item.pack_snapshot?.price ?? ''}-${item.pack_snapshot?.label ?? ''}`;
const cartStockQuantity = (item) => roundQty(form.items
    .filter((other) => stockKey(other) === stockKey(item))
    .reduce((sum, other) => sum + Number(other.quantity || 0) + Number(other.free_quantity || 0), 0));
const flashRow = (item) => {
    highlightedRowKey.value = rowKey(item);
    window.setTimeout(() => {
        if (highlightedRowKey.value === rowKey(item)) highlightedRowKey.value = '';
    }, 1200);
};
// Items that allow negative stock (and have no batch picked) are never limited by available stock, same as the server.
const isStockItem = (item) => item.available_stock !== null && item.available_stock !== undefined && !item.allow_negative;
const validateCartStock = () => {
    for (const item of form.items) {
        if (!item.pack_snapshot && item.sale_packs?.length && item.sale_packs.every(isFixedPack)
            && !Number(item.usual_rate) && !Number(item.selling_rate)) {
            showToast(`Select a pack for ${item.product} before billing.`, 'error');
            return false;
        }
        if (item.pack_snapshot && (!Number.isInteger(item.pack_snapshot.count) || item.pack_snapshot.count < 1)) {
            showToast(`Enter a whole pack quantity for ${item.product}.`, 'error');
            return false;
        }
        if (isStockItem(item) && cartStockQuantity(item) > Number(item.available_stock || 0)) {
            showStockHelp(`Not enough stock of ${item.product}: ${item.available_stock} available, ${cartStockQuantity(item)} needed.`);
            return false;
        }
        if (item.serial_required && ((item.serials || []).length !== Number(item.quantity) + Number(item.free_quantity || 0) || !Number.isInteger(Number(item.quantity) + Number(item.free_quantity || 0)))) {
            showToast(`Serial number is required for ${item.product}.`, 'error');
            return false;
        }
    }
    return true;
};
const validatePaymentBeforeSave = (status) => {
    const paid = Number(totals.value.paid.toFixed(2));
    if (localMode.value && totals.value.grand > 0 && (!methodByType('cash') || paid < totals.value.grand)) {
        showToast('An active cash payment method and sufficient cash received are required.', 'error');
        return false;
    }
    if (!['confirmed', 'approved'].includes(status)) {
        // Cash, UPI and Card fill the amount by themselves, so it must not stop a bill from being held. Amounts
        // typed for a part or split payment are real money: those bills have to be completed.
        if (paid > 0 && ['partial', 'split'].includes(paymentMode.value)) {
            showToast('A payment amount is entered. Click Complete Sale to post this invoice.', 'error');
            return false;
        }
        return true;
    }
    const grand = Number(totals.value.grand.toFixed(2));
    if (paymentMode.value === 'credit') return true;
    if (paymentMode.value === 'partial' && (paid <= 0 || paid >= grand)) {
        showToast('Part paid: enter an amount greater than 0 and less than the invoice total.', 'error');
        return false;
    }
    if (paymentMode.value === 'partial') return true;
    if (paymentMode.value === 'split' && paid !== grand) {
        showToast('Split payment total must exactly match invoice total.', 'error');
        return false;
    }
    if (paid < grand) {
        showToast('Received amount is less than invoice total. Use Credit sale for outstanding.', 'error');
        return false;
    }
    return true;
};

const loadReferences = async () => {
    references.value = await SalesApi.references();
    ensureDefaultCounterScope();
    // Opened from a customer's "New Invoice": start the bill for that customer.
    const asked = Number(new URLSearchParams(window.location.search).get('customer_id'));
    form.customer_id = customers.value.find((customer) => Number(customer.id) === asked)?.id
        || customers.value.find((customer) => customer.customer_type === 'walk_in')?.id || customers.value[0]?.id || '';
    setPaymentMode('cash');
};

const pendingVerification = computed(() => localBills.value.some((bill) => bill.status === 'pending_verification'));
const lastSynchronizedAt = computed(() => localBills.value.reduce(
    (latest, bill) => bill.synced_at && (!latest || bill.synced_at > latest) ? bill.synced_at : latest, null,
));
const refreshLocalBills = async () => {
    const scope = counter.value;
    if (!localDb || !scope || localStatus.value.locked) return;
    try {
        const bills = await pendingBills(localDb, scope);
        if (scope === counter.value && !localStatus.value.locked) localBills.value = bills;
    } catch {
        // The status panel reports storage availability.
    }
};

const synchronize = async (manual = false, onlyUuid = null) => {
    catalogRefreshRequired.value = catalogExpired(localCatalog.value);
    const scope = counter.value;
    if (!localDb || !scope || syncRunning.value || saving.value || !navigator.onLine || localStatus.value.locked) return;
    syncRunning.value = true;
    syncMessage.value = '';
    try {
        await syncOfflineCounter(localDb, props.offlineCatalogUrl.replace(/-catalog$/, '-sync'), scope, {
            manual,
            onlyUuid,
            active: () => !disposed && !saving.value && scope === counter.value && !localStatus.value.locked,
            changed: refreshLocalBills,
        });
        await refreshLocalBills();
    } catch {
        if (!disposed) syncMessage.value = 'Local synchronization state could not be saved. Retry to verify the original bill.';
    } finally {
        syncRunning.value = false;
        if (disposed && !saving.value) localDb.close();
    }
};

const connectivityChanged = () => {
    browserOnline.value = navigator.onLine;
    if (browserOnline.value) void (localMode.value ? returnOnline() : synchronize());
};

const useLocalCounter = async () => {
    const scope = counter.value;
    if (!localDb || !scope || localStatus.value.locked || preparingLocal.value) return;
    if (form.items.length || form.id) {
        showToast('Clear the cart before opening offline checkout.', 'error');
        return;
    }
    preparingLocal.value = true;
    try {
        const { record, references: downloaded } = await offlineReferences(localDb, scope);
        if (record.settings.offline_checkout_version !== 1) throw new Error('Refresh the catalog to enable offline checkout.');
        if (scope !== counter.value || localStatus.value.locked) return;
        localCatalog.value = record;
        catalogRefreshRequired.value = catalogExpired(record);
        localMode.value = true;
        references.value = downloaded;
        newBill();
        productResults.value = [];
        await refreshLocalBills();
    } catch (error) {
        showToast(error.message, 'error');
    } finally {
        preparingLocal.value = false;
    }
};

const saveOfflineAccess = async () => {
    const scope = counter.value;
    if (!scope || preparingLocal.value || localStatus.value.connection !== 'Online') return;
    preparingLocal.value = true;
    try {
        await catalogRequest(props.offlineCatalogUrl, { ...scope, section: 'settings' });
        const { record } = await offlineReferences(localDb, scope);
        if (record.settings.offline_checkout_version !== 1) throw new Error('Refresh the catalog first.');
        await enrollOfflineAccess(localBase, scope,
            () => !disposed && scope === counter.value && !localStatus.value.locked && localStatus.value.connection === 'Online');
        accessEnrolled.value = true;
    } catch {
        // Tried again the next time the catalog status changes.
    } finally {
        preparingLocal.value = false;
    }
};

// No buttons: once the catalog is on this device and the server is reachable, the device is ready for offline.
watch(() => [localStatus.value.downloaded, localStatus.value.connection, accessEnrolled.value, counter.value], () => {
    if (!localMode.value && localStatus.value.downloaded && localStatus.value.connection === 'Online' && !accessEnrolled.value) void saveOfflineAccess();
});

// The server cannot be reached: switch to the local workspace by itself (after a short wait, so one slow
// request does not flip it). The cart must be empty; otherwise the button below is kept.
let goOfflineTimer;
watch(() => [localStatus.value.connection, localStatus.value.downloaded, localStatus.value.locked], () => {
    clearTimeout(goOfflineTimer);
    if (localMode.value || localStatus.value.locked || !localStatus.value.downloaded) return;
    if (!['Offline', 'API unavailable'].includes(localStatus.value.connection)) return;
    goOfflineTimer = setTimeout(() => {
        if (!localMode.value && ['Offline', 'API unavailable'].includes(localStatus.value.connection) && !form.items.length && !form.id) void useLocalCounter();
    }, 3000);
});

// Back online: send the saved bills, then return to the live POS by itself (never in the middle of a bill).
let returning = false;
const returnOnline = async () => {
    const scope = counter.value;
    if (!localMode.value || returning || !navigator.onLine || !scope || form.items.length || form.id || saving.value) return;
    returning = true;
    try {
        const result = await catalogRequest(props.offlineCatalogUrl, { ...scope, section: 'status' });
        if (result.available !== true) return;
        await synchronize();
        if (!form.items.length && !form.id && !saving.value) window.location.href = props.offlineCatalogUrl.replace('/offline-catalog', '');
    } catch {
        // Still unreachable (or the session ended): stay in the local workspace.
    } finally {
        returning = false;
    }
};

const updateLocalStatus = (status) => {
    localStatus.value = status;
    if (status.locked) {
        closeOfflinePrintWindows();
        localBills.value = [];
        if (localMode.value) window.location.reload();
    }
};

function closeOfflinePrintWindows() {
    for (const popup of offlinePrintWindows) popup.close();
    offlinePrintWindows.clear();
}

const openOfflinePrintWindow = () => {
    const popup = window.open('about:blank', '_blank');
    if (!popup) {
        showToast('Allow pop-ups for Bill IQ to open the print view.', 'error');
        return null;
    }
    for (const previous of offlinePrintWindows) {
        if (previous.closed) offlinePrintWindows.delete(previous);
    }
    popup.opener = null;
    offlinePrintWindows.add(popup);
    return popup;
};

const printSavedOfflineBill = async (uuid, format, target = null, autoPrint = false) => {
    const scope = counter.value;
    if (!localDb || !scope || localStatus.value.locked) {
        target?.close();
        return;
    }
    const popup = target || openOfflinePrintWindow();
    if (!popup) return;
    try {
        const { bill, profile } = await offlineBillForPrint(localDb, scope, uuid);
        if (scope !== counter.value || localStatus.value.locked || disposed || popup.closed) {
            popup.close();
            return;
        }
        await renderOfflineBill(popup, bill, profile, format || preferredOfflinePrintFormat(profile || {}), autoPrint);
    } catch (error) {
        popup.close();
        showToast(error.message || 'The offline print view could not be opened.', 'error');
    }
};

const addOrReplaceCustomerReference = (customer) => {
    const index = references.value.customers.findIndex((item) => Number(item.id) === Number(customer.id));
    if (index >= 0) {
        references.value.customers.splice(index, 1, customer);
        return;
    }

    references.value.customers.push(customer);
};

const customerContactNumber = (customer) => customer?.whatsapp_number || customer?.mobile || customer?.normalized_mobile || customer?.phone || '';
const lastSaleWhatsAppNumber = computed(() => (
    lastSale.value?.customer_whatsapp
    || lastSale.value?.customer_mobile
    || customerContactNumber(lastSale.value?.customer)
    || customerContactNumber(lastSaleCustomer.value)
));

const syncCustomerLookupFromSelection = () => {
    syncingCustomerLookup = true;
    customerMobileLookup.value = selectedIsWalkIn.value ? '' : customerContactNumber(selectedCustomer.value);
    customerLookup.value = { status: '', message: '', normalized_mobile: '' };
    showQuickCustomer.value = false;
    nextTick(() => {
        syncingCustomerLookup = false;
    });
};

// Without this a number one digit short looks as if nothing is happening.
const mobileDigitsLeft = computed(() => {
    const digits = customerMobileLookup.value.replace(/\D+/g, '').length;
    return digits > 0 && digits < 10 ? 10 - digits : 0;
});
const quickCustomerName = ref(null);
// A new number opens the form with the cursor ready on the name.
watch(showQuickCustomer, async (open) => {
    if (!open) return;
    await nextTick();
    quickCustomerName.value?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    quickCustomerName.value?.focus({ preventScroll: true });
});

const resetQuickCustomer = (mobile = customerMobileLookup.value) => {
    Object.assign(quickCustomer, {
        customer_name: '',
        mobile,
        whatsapp_number: mobile,
        whatsapp_same_as_mobile: true,
        gstin: '',
        gst_type: 'unregistered',
        email: '',
        billing_address: '',
        shipping_address: '',
    });
};

const startQuickCustomer = () => {
    customerLookup.value = { status: '', message: '', normalized_mobile: '' };
    resetQuickCustomer('');
    showQuickCustomer.value = true;
};

const lookupCustomerByMobile = async () => {
    const mobile = customerMobileLookup.value.trim();

    if (mobile.replace(/\D+/g, '').length < 10) {
        customerLookup.value = { status: '', message: '', normalized_mobile: '' };
        return;
    }

    customerLookup.value = { status: 'searching', message: 'Searching customer...', normalized_mobile: '' };

    try {
        const response = await SalesApi.lookupCustomerByMobile(mobile);
        customerLookup.value = response;

        if (response.status === 'found' && response.customer) {
            addOrReplaceCustomerReference(response.customer);
            form.customer_id = response.customer.id;
            customerInsight.value = response.insight || null;
            showQuickCustomer.value = false;
            showToast('Customer found and selected.', 'success');
            return;
        }

        // The form is only for a number nobody has.
        showQuickCustomer.value = false;

        if (response.status === 'new') {
            resetQuickCustomer(response.normalized_mobile || mobile);
            showQuickCustomer.value = true;
        }
    } catch (error) {
        customerLookup.value = {
            status: 'invalid',
            message: error.response?.data?.message || Object.values(error.response?.data?.errors || {})?.[0]?.[0] || 'Invalid mobile number.',
            normalized_mobile: '',
        };
    }
};

const quickCreateCustomer = async () => {
    try {
        const response = await SalesApi.quickCreateCustomer({
            ...quickCustomer,
            shipping_address: quickCustomer.shipping_address || quickCustomer.billing_address,
        });
        addOrReplaceCustomerReference(response.customer);
        form.customer_id = response.customer.id;
        customerInsight.value = response.insight || null;
        customerLookup.value = { status: 'found', message: 'Customer created and selected.', normalized_mobile: response.customer.normalized_mobile };
        showQuickCustomer.value = false;
        showToast(response.message || 'Customer created.', 'success');
    } catch (error) {
        showToast(error.response?.data?.message || Object.values(error.response?.data?.errors || {})?.[0]?.[0] || 'Customer could not be created.', 'error');
    }
};

const loadCustomerInsight = async () => {
    if (localMode.value || !form.customer_id || selectedIsWalkIn.value) {
        customerInsight.value = null;
        return;
    }

    try {
        customerInsight.value = await SalesApi.customerInsight(form.customer_id);
    } catch (error) {
        customerInsight.value = null;
    }
};

const openCustomerHistory = () => {
    if (!customerInsight.value?.customer) return;
    const query = customerInsight.value.customer.mobile || customerInsight.value.customer.customer_name || '';
    window.location.href = `/app/sales/customers?search=${encodeURIComponent(query)}`;
};

const searchProducts = async () => {
    const q = search.value.trim();
    if (q.length < 2) {
        productResults.value = [];
        return;
    }
    const scope = counter.value;
    const mode = localMode.value;
    try {
        const found = mode ? await findOfflineProducts(localDb, scope, q, priceType.value) : await SalesApi.searchProducts(q, {
            branch_id: form.branch_id,
            warehouse_id: form.warehouse_id,
            price_type: priceType.value,
        });
        // An answer for what was typed a moment ago must not replace the newer one.
        if (search.value.trim() === q && mode === localMode.value && (!mode || scope === counter.value)) productResults.value = found;
    } catch (error) {
        if (mode) showToast(error.message, 'error');
    }
};

// Waits for a pause in the typing: a scanned barcode must not start a search for each of its digits.
let searchTimer = null;
const searchTyped = () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(searchProducts, 200);
};

const addProduct = async (product, fromScan = false) => {
    if (localMode.value && (!localCatalog.value || localStatus.value.locked || product.generation !== localCatalog.value.generation || unsupportedOfflineInventory(product, product.batch_id))) {
        showToast(`${product.name} requires online inventory validation or a current offline catalog.`, 'error');
        return false;
    }
    if (localMode.value && form.items.length && localCartPrice.value !== priceType.value) {
        showToast('The customer uses a different price list. Clear the cart and add the items again.', 'error');
        return false;
    }
    const batch = (product.batches || []).find((item) => Number(item.id || 0) === Number(product.batch_id || 0));
    const available = Number(batch?.available_stock ?? product.available_stock ?? 0);
    const allowNegative = Boolean(product.allow_negative_stock) && !(batch?.id || product.batch_id);
    // A packet's own label was scanned: the line is that packet, not one loose unit.
    // A bottle and its refill of one size print the same label: ask which one this is.
    if (product.scanned_pack && !product.scanned_pack_label && hasAmbiguousPackSize(product.sale_packs, product.scanned_pack)) {
        packChoice.value = { product, packs: fixedPacksOfSize(product.sale_packs, product.scanned_pack), unit: product.unit || 'PCS' };
        showToast(`Which pack of ${product.name} is this? Choose one.`, 'info');
        return false;
    }
    const pack = product.scanned_pack ? fixedPackOf(product.sale_packs, product.scanned_pack, product.scanned_pack_label, product.unit || 'PCS') : null;
    if (product.scanned_pack && (!pack || priceType.value !== 'retail')) {
        showToast(`Packet labels work at the retail price. Search ${product.name} and type the quantity.`, 'error');
        return false;
    }
    const needed = pack ? Number(pack.quantity) : 1;
    if (!(localMode.value && product.available_stock === null) && product.product_type !== 'service' && product.item_type !== 'non_stock' && !allowNegative && (pack ? available < needed : available <= 0)) {
        showStockHelp(`Not enough stock of ${product.name}: ${Math.max(0, available)} available, ${needed} needed.`);
        return false;
    }
    const variantId = product.product_variant_id || '';
    const batchId = batch?.id || product.batch_id || '';
    const existing = form.items.find((item) => (pack ? item.pack_snapshot?.factor === needed && item.pack_snapshot?.label === packName(pack, product.unit || 'PCS') : !item.pack_snapshot) && Number(item.product_id) === Number(product.id) && Number(item.product_variant_id || 0) === Number(variantId || 0) && Number(item.batch_id || 0) === Number(batchId || 0));
    let touched = existing;
    if (existing) {
        if (isStockItem(existing) && cartStockQuantity(existing) + needed > Number(existing.available_stock || 0)) {
            showStockHelp(`Not enough stock of ${existing.product}: ${existing.available_stock} available, ${roundQty(Number(existing.quantity || 0) + needed)} needed.`);
            return false;
        }
        if (pack) {
            existing.pack_snapshot.count = Number(existing.pack_snapshot.count || 0) + 1;
            syncFixedPack(existing);
        } else {
            existing.quantity = roundQty(Number(existing.quantity || 0) + 1);
            applyPackRate(existing);
        }
    } else {
        touched = {
            product_id: product.id,
            packing_options: product.packing_options || [],
            packing_selection: [],
            product: product.name,
            sku: product.sku,
            barcode: product.barcode,
            image_url: product.image_url,
            product_variant_id: variantId,
            batch_id: batchId,
            unit_id: product.unit_id || '',
            unit: product.unit || 'PCS',
            hsn_code: product.hsn_code || '',
            quantity: 1,
            free_quantity: 0,
            selling_rate: product.selling_rate || '',
            mrp: product.mrp || '',
            discount_type: '',
            discount_value: '',
            gst_rate: product.gst_rate ?? '',
            cess_rate: product.cess_rate ?? '',
            batches: product.batches || [],
            available_stock: (localMode.value && product.available_stock === null) || product.product_type === 'service' || product.item_type === 'non_stock' ? null : available,
            allow_negative: allowNegative,
            tax_inclusive: product.tax_inclusive || false,
            serial_required: Boolean(product.serial_required),
            serials: [],
            remarks: '',
            previous_purchase: null,
            ...packFields(product, priceType.value),
        };
        if (pack) {
            touched.pack_snapshot = selectFixedPack(pack, touched.unit);
            touched.mrp = Number(pack.mrp || 0) || null;
            syncFixedPack(touched);
        } else {
            // Less than one unit left of something sold loose: start with what is there.
            if (allowsFraction(touched) && !allowNegative && touched.available_stock !== null && touched.available_stock < 1) touched.quantity = touched.available_stock;
            applyPackRate(touched);
            applyBillRate(touched, form.invoice_type);
        }
        form.items.push(touched);
        touched = form.items[form.items.length - 1];
    }
    if (localMode.value) localCartPrice.value = priceType.value;
    search.value = '';
    productResults.value = [];
    if (fromScan) showToast('Product added to cart.', 'success');
    flashRow(touched);
    if (!localMode.value && form.customer_id && !selectedIsWalkIn.value) {
        try {
            const response = await SalesApi.productLastPurchase(form.customer_id, product.id);
            touched.previous_purchase = response.last_purchase;
        } catch (error) {
            touched.previous_purchase = null;
        }
    }
    syncPaymentAmount();
    return true;
};

// The scan box passes nothing (or its key event); the camera passes the barcode it read.
const packChoice = ref(null);
const choosePack = (pack) => {
    const { product, unit } = packChoice.value;
    packChoice.value = null;
    return addProduct({ ...product, scanned_pack_label: packName(pack, unit) }, true);
};
const scan = async (code) => {
    const barcode = (typeof code === 'string' ? code : search.value).trim();
    if (packChoice.value) return { ok: false, text: 'Choose the pack on the screen first.' };
    if (!barcode || scanning.value) return { ok: false, text: 'Please scan again.' };
    ensureDefaultCounterScope();
    if (!form.branch_id || !form.warehouse_id) {
        search.value = '';
        productResults.value = [];
        showToast('Please select branch and warehouse before scanning.', 'error');
        return { ok: false, text: 'Please select branch and warehouse first.' };
    }
    scanning.value = true;
    try {
        const product = localMode.value ? (await findOfflineProducts(localDb, counter.value, barcode, priceType.value, true))[0] : await SalesApi.scanProduct(barcode, {
            branch_id: form.branch_id,
            warehouse_id: form.warehouse_id,
            price_type: priceType.value,
            packs: 1,
        });
        if (!product) throw new Error('Product not found in the offline catalog.');
        if (localMode.value && unsupportedOfflineInventory(product, product.batch_id)) throw new Error('This item requires online batch or serial validation.');
        lastToast = '';
        const added = await addProduct(product, true);
        if (packChoice.value) return { ok: true, text: `Choose which pack of ${product.name} this is.` };
        return added ? { ok: true, text: `Added: ${product.name}` } : { ok: false, text: lastToast || `Could not add ${product.name}.` };
    } catch (error) {
        const serverMessage = error.response?.data?.message || Object.values(error.response?.data?.errors || {})?.[0]?.[0] || '';
        const problem = serverMessage || (localMode.value ? error.message : 'Product not found');
        showToast(problem, 'error');
        return { ok: false, text: problem };
    } finally {
        scanning.value = false;
        search.value = '';
        productResults.value = [];
    }
};

// The scanner works wherever the cursor is: after choosing a customer, changing a quantity or taking a payment.
useScanAnywhere((code) => {
    if (saving.value) return showToast('The bill is being saved. Scan again after that.', 'error');
    if (packChoice.value) return showToast('Choose the pack on the screen first.', 'error');
    return scan(code);
}, () => scanInput.value);
const addFromList = (product) => {
    focusScanBox(scanInput.value);
    return addProduct(product);
};

const roundQty = (value) => Math.round(value * 1000) / 1000;
// Counted goods stay at 1 or more; goods sold loose (KG, litre) can be any part of a unit.
const smallestQty = (item) => (allowsFraction(item) ? 0.001 : 1);
const limitToStock = (item) => {
    if (isStockItem(item) && Number(item.quantity || 0) > Number(item.available_stock || 0)) {
        item.quantity = Number(item.available_stock || smallestQty(item));
        showStockHelp(`Not enough stock of ${item.product}: only ${item.available_stock} available.`);
    }
};
const quantityChanged = (item) => {
    if (item.pack_snapshot) {
        syncFixedPack(item);
    } else {
        limitToStock(item);
        applyPackRate(item);
    }
    flashRow(item);
    syncPaymentAmount();
};
const updateQty = (item, amount) => {
    if (item.pack_snapshot) {
        item.pack_snapshot.count = Math.max(1, Number(item.pack_snapshot.count || 0) + amount);
        quantityChanged(item);
        return;
    }
    const next = roundQty(Number(item.quantity || 0) + amount);
    // Taking one off half a kilo leaves it as it is; type the smaller quantity or tap a packet.
    item.quantity = next >= smallestQty(item) ? next : Math.min(Number(item.quantity || 0), 1) || smallestQty(item);
    quantityChanged(item);
};
const normalizeQty = (item) => {
    // A loose quantity is typed digit by digit ("0.5"), so it is not forced up while typing.
    if (!item.pack_snapshot && !allowsFraction(item)) item.quantity = Math.max(1, Number(item.quantity || 1));
    quantityChanged(item);
};
const setPackQty = ({ item, quantity, pack }) => {
    if (pack && isFixedPack(pack)) {
        const snapshot = selectFixedPack(pack, item.unit);
        const existing = form.items.find((other) => stockKey(other) === stockKey(item)
            && other.pack_snapshot?.factor === snapshot.factor
            && other.pack_snapshot.label === snapshot.label
            && Number(other.pack_snapshot.price) === snapshot.price);
        const unmodified = !item.remarks && !Number(item.discount_value) && !Number(item.free_quantity) && !item.serials?.length;
        if (existing && (item.pack_snapshot || unmodified)) {
            if (!item.pack_snapshot) form.items.splice(form.items.indexOf(item), 1);
            updateQty(existing, 1);
            return;
        }

        const target = item.pack_snapshot ? {
            ...item,
            serials: [],
            free_quantity: 0,
            discount_type: '',
            discount_value: '',
            remarks: '',
        } : item;
        target.pack_snapshot = snapshot;
        target.mrp = Number(pack.mrp || 0) || null;
        if (target !== item) form.items.push(target);
        quantityChanged(target);
        return;
    }
    if (item.pack_snapshot) return;
    item.quantity = quantity;
    // Choosing a packet means "charge the packet rate".
    if (item.sale_packs?.length) item.rate_auto = true;
    quantityChanged(item);
};
const updateBatchStock = (item) => {
    const selected = (item.batches || []).find((batch) => Number(batch.id) === Number(item.batch_id));
    if (selected) {
        item.allow_negative = false; // a chosen batch is always limited to its own stock
        item.available_stock = Number(selected.available_stock || 0);
    } else {
        item.available_stock = (item.batches || []).reduce((sum, batch) => sum + Number(batch.available_stock || 0), 0);
    }
    normalizeQty(item);
};
const removeItem = (index) => {
    form.items.splice(index, 1);
    syncPaymentAmount();
};

const paymentPayload = (method, amount) => ({
    payment_method_id: method?.id || '',
    amount: Number(amount || 0),
    reference_number: '',
    payment_date: localMode.value ? localDate() : today,
    notes: '',
});

const setPaymentMode = (mode) => {
    if (localMode.value && mode !== 'cash') return;
    paymentMode.value = mode;
    form.sale_type = ['credit', 'partial'].includes(mode) ? 'credit' : 'cash';
    if (mode === 'credit') {
        form.payments = [];
        return;
    }
    if (mode === 'split') {
        const cash = methodByType('cash') || paymentMethods.value[0];
        const upi = methodByType('upi') || paymentMethods.value[1] || cash;
        const first = Math.ceil(totals.value.grand / 2);
        form.payments = [paymentPayload(cash, first), paymentPayload(upi, Math.max(0, totals.value.grand - first))];
        return;
    }
    if (mode === 'partial') {
        const cash = methodByType('cash') || paymentMethods.value[0];
        form.payments = cash ? [paymentPayload(cash, Math.floor(totals.value.grand / 2))] : [];
        return;
    }
    const method = methodByType(mode) || (!localMode.value && paymentMethods.value[0]);
    form.payments = method ? [paymentPayload(method, totals.value.grand)] : [];
};

const syncPaymentAmount = () => {
    if (paymentMode.value === 'credit') return;
    if (!['split', 'partial'].includes(paymentMode.value) && form.payments[0]) {
        form.payments[0].amount = totals.value.grand;
    }
};

const newBill = (options = {}) => {
    const previousSale = lastSale.value;
    packingShortage.value = false;
    packingOverride.value = '';
    submissionKey.value = null;
    Object.assign(form, {
        id: null,
        customer_id: customers.value.find((customer) => customer.customer_type === 'walk_in')?.id || (!localMode.value && customers.value[0]?.id) || '',
        invoice_date: localMode.value ? localDate() : today,
        sale_type: 'cash',
        invoice_type: 'retail_invoice',
        tax_type: 'intrastate',
        voucher_discount_type: '',
        voucher_discount_value: '',
        shipping_amount: '',
        other_charges: '',
        remarks: '',
        reference_number: '',
        terms_and_conditions: '',
        ...blankDispatch(),
        items: [],
        payments: [],
    });
    invoiceStatus.value = 'draft';
    paymentMode.value = 'cash';
    message.value = '';
    messageTone.value = 'info';
    customerMobileLookup.value = '';
    customerLookup.value = { status: '', message: '', normalized_mobile: '' };
    customerInsight.value = null;
    showQuickCustomer.value = false;
    lastSale.value = options.keepLastSale ? previousSale : null;
    setPaymentMode('cash');
};

const recallBill = async (bill) => {
    try {
        const sale = await SalesApi.getSale(bill.id);
        if (!['draft', 'hold'].includes(sale.status)) {
            heldBills.value = heldBills.value.filter((heldBill) => heldBill.id !== sale.id);
            showToast('This invoice is no longer a draft or on hold.', 'error');
            return;
        }
        submissionKey.value = null;
        packingShortage.value = false;
        packingOverride.value = '';
        form.id = sale.id;
        form.branch_id = sale.branch_id || form.branch_id;
        form.warehouse_id = sale.warehouse_id || form.warehouse_id;
        form.customer_id = sale.customer_id || form.customer_id;
        form.invoice_date = sale.invoice_date || today;
        form.sale_type = sale.sale_type || 'cash';
        form.invoice_type = sale.invoice_type || 'retail_invoice';
        form.tax_type = sale.tax_type || 'intrastate';
        form.voucher_discount_type = sale.voucher_discount_type || '';
        form.voucher_discount_value = sale.voucher_discount_value || '';
        // Everything the held bill carries, so saving it again loses nothing.
        form.shipping_amount = sale.shipping_amount || '';
        form.other_charges = sale.other_charges || '';
        form.remarks = sale.remarks || '';
        form.reference_number = sale.reference_number || '';
        form.terms_and_conditions = sale.terms_and_conditions || '';
        Object.assign(form, dispatchFrom(sale));
        form.items = (sale.items || []).map((item) => ({
            product_id: item.product_id,
            serials: item.serials || [],
            serial_required: item.serial_required,
            product: item.product,
            sku: item.sku_snapshot || item.sku || '',
            barcode: item.barcode_snapshot || item.barcode || '',
            image_url: item.image_url || '',
            product_variant_id: item.product_variant_id || '',
            batch_id: item.batch_id || '',
            unit_id: item.unit_id || '',
            unit: item.unit || 'PCS',
            hsn_code: item.hsn_code_snapshot || item.hsn_code || '',
            quantity: item.quantity,
            pack_snapshot: item.pack_snapshot || null,
            packing_options: item.packing_options || [],
            packing_selection: item.packing_selection || [],
            free_quantity: item.free_quantity || 0,
            selling_rate: item.selling_rate,
            mrp: item.mrp || '',
            discount_type: item.discount_type || '',
            discount_value: item.discount_value || '',
            gst_rate: item.gst_rate ?? '',
            cess_rate: item.cess_rate ?? '',
            tax_inclusive: Boolean(item.tax_inclusive),
            remarks: item.remarks || '',
            available_stock: null,
            batches: [],
        }));
        // Choosing the customer above sets the bill and tax type by itself; the saved bill's own win.
        await nextTick();
        form.invoice_type = sale.invoice_type || 'retail_invoice';
        form.tax_type = sale.tax_type || 'intrastate';
        invoiceStatus.value = sale.status;
        setPaymentMode(form.sale_type === 'credit' ? 'credit' : 'cash');
        showToast(`Recalled ${sale.invoice_number}.`, 'info');
    } catch (error) {
        showToast(error.response?.data?.message || 'Held bill could not be recalled.', 'error');
    }
};

const payload = (status) => ({
    ...form,
    submission_key: submissionKey.value ||= newSubmissionKey(),
    packing_override_reason: canOverridePacking.value && packingShortage.value ? packingOverride.value.trim() || null : null,
    due_date: '',
    place_of_supply_state_id: null,
    status,
    branch_id: form.branch_id || null,
    warehouse_id: form.warehouse_id || null,
    customer_id: form.customer_id || null,
    // Dispatch details belong to a B2B invoice; a B2C or bill-of-supply bill sends them blank.
    ...(form.invoice_type === 'tax_invoice' ? {} : blankDispatch()),
    // A held or draft bill has received nothing yet.
    payments: paymentMode.value === 'credit' || !['confirmed', 'approved'].includes(status) ? [] : form.payments.filter((payment) => payment.payment_method_id && Number(payment.amount || 0) > 0),
});

const save = async (status, options = {}) => {
    if (saving.value || !form.items.length) return null;
    ensureDefaultCounterScope();
    if (!validateCartStock() || !validatePaymentBeforeSave(status)) return null;
    // A name typed for a new customer but not saved would otherwise go on the bill as Walk-in.
    if (showQuickCustomer.value && quickCustomer.customer_name.trim()) {
        showToast('Press “Create & Select” to add the new customer first, or clear the name.', 'error');
        quickCustomerName.value?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        return null;
    }
    saving.value = true;
    savingAction.value = status;
    message.value = '';
    let attemptUuid;
    let dispatched = false;
    try {
        if (status === 'approved' && paymentMode.value !== 'credit' && !form.payments.length) setPaymentMode('cash');
        const scope = counter.value;
        if (localMode.value) {
            if (!scope || !localCatalog.value || localStatus.value.locked || status !== 'approved' || paymentMode.value !== 'cash' || form.id) {
                throw new Error('Only new cash bills can be completed offline.');
            }
            if (localCartPrice.value !== priceType.value) throw new Error('The customer uses a different price list. Clear the cart and add the items again.');
            const bill = await saveOfflineCashSale(localDb, scope, localCatalog.value.generation, crypto.randomUUID(), payload(status));
            newBill();
            lastOfflineUuid.value = bill.transaction_uuid;
            await refreshLocalBills();
            showToast(`Saved locally as ${bill.temporary_reference}. Pending synchronization.`, 'success');
            return bill;
        }
        if (pendingVerification.value || (localDb && scope && localStatus.value.locked)) {
            throw new Error('Verify the pending checkout or reload your POS session before saving.');
        }
        if (localDb && scope && (!navigator.onLine || localStatus.value.connection === 'API unavailable')) {
            throw new Error('The online cart has not been sent. Open offline checkout to save a cash bill locally.');
        }
        const config = {};
        const requestPayload = payload(status);
        const saleId = form.id;
        let submitted = requestPayload;
        if (localDb && scope && status === 'approved') {
            submitted = JSON.parse(JSON.stringify(requestPayload));
            const uuid = crypto.randomUUID();
            await beginOnlineAttempt(localDb, scope, uuid, totals.value.grand, submitted);
            attemptUuid = uuid;
            config.headers = {
                'X-BillIQ-Transaction': uuid, 'X-BillIQ-Operator': scope.operator_id, 'X-BillIQ-Business': scope.business_id,
            };
        }
        dispatched = true;
        const response = await SalesApi.saveSale(submitted, saleId, config);
        if (attemptUuid) {
            if (!response?.sale?.id) throw new Error('The server did not confirm the completed sale.');
            await resolveOnlineAttempt(localDb, attemptUuid, 'online_confirmed', response.sale).catch(() => {});
            attemptUuid = null;
        }
        form.id = response.sale.id;
        lastSale.value = response.sale;
        invoiceStatus.value = status === 'approved' ? 'paid' : status;
        showToast(response.message || 'Sale saved.', 'success');
        if (status === 'hold') {
            heldBills.value = [{ id: response.sale.id, invoice_number: response.sale.invoice_number, customer: response.sale.customer, grand_total: response.sale.grand_total, created_at: response.sale.invoice_date }, ...heldBills.value.filter((bill) => bill.id !== response.sale.id)].slice(0, 10);
        } else {
            heldBills.value = heldBills.value.filter((bill) => bill.id !== response.sale.id);
        }
        if (options.print) printInvoice(response.sale, options.printWindow || null, options.printFormat || defaultPrintFormat.value);
        if (status === 'approved' && printSettings.value.autoPrint && !options.print) printInvoice(response.sale, null, defaultPrintFormat.value);
        if (options.reset) newBill({ keepLastSale: options.keepLastSale });
        return response.sale;
    } catch (error) {
        if (attemptUuid && dispatched) {
            // A network failure or server error can occur after posting committed.
            const rejected = [400, 401, 403, 404, 405, 419, 422, 429].includes(error.response?.status);
            if (rejected) await resolveOnlineAttempt(localDb, attemptUuid, 'online_rejected').catch(() => {});
            await refreshLocalBills();
            if (!rejected) {
                showToast(`Checkout pending verification. Reference ${attemptUuid}.`, 'error');
                return null;
            }
        }
        if (localMode.value || (localDb && !dispatched)) {
            showToast(error.message || 'The bill could not be saved.', 'error');
            await refreshLocalBills();
            return null;
        }
        const errors = error.response?.data?.errors || {};
        packingShortage.value = Boolean(errors.packing_stock);
        showToast(Object.values(errors)[0]?.[0] || error.response?.data?.message || 'POS sale could not be saved.', 'error');
        return null;
    } finally {
        saving.value = false;
        savingAction.value = '';
        if (disposed) localDb?.close();
    }
};

const printInvoice = (sale = lastSale.value, targetWindow = null, format = defaultPrintFormat.value) => {
    if (!sale?.id) {
        if (targetWindow) targetWindow.close();
        showToast('Complete or save a sale before printing.', 'error');
        return;
    }
    const printUrl = SalesApi.printUrl(sale.id, format);
    if (targetWindow) {
        targetWindow.opener = null;
        targetWindow.location.href = printUrl;
        return;
    }
    window.open(printUrl, '_blank', 'noopener');
};

const shareLastSaleWhatsApp = async (sale = lastSale.value, targetWindow = null) => {
    if (!sale?.id) {
        showToast('Complete or save a posted invoice before WhatsApp sharing.', 'error');
        return;
    }

    const shareWindow = targetWindow || window.open('about:blank', '_blank');
    sharingWhatsApp.value = true;
    try {
        let whatsappNumber = sale.id === lastSale.value?.id ? lastSaleWhatsAppNumber.value : (sale.customer_mobile || customerContactNumber(sale.customer));
        if (!whatsappNumber) {
            whatsappNumber = window.prompt('Enter WhatsApp mobile number for this invoice') || '';
        }
        const response = await SalesApi.whatsappShare(lastSale.value.id, {
            whatsapp_number: whatsappNumber,
        });
        if (shareWindow) {
            shareWindow.opener = null;
            shareWindow.location.href = response.url;
        } else {
            window.location.href = response.url;
        }
        showToast(`WhatsApp opened for ${response.recipient || whatsappNumber}.`, 'success');
    } catch (error) {
        if (shareWindow) shareWindow.close();
        showToast(error.response?.data?.message || Object.values(error.response?.data?.errors || {})?.[0]?.[0] || 'WhatsApp share could not be prepared.', 'error');
    } finally {
        sharingWhatsApp.value = false;
    }
};

const selectedPostSaleActionCount = computed(() => Object.values(postSaleActions).filter(Boolean).length);
const completeSale = async () => {
    if (localMode.value) {
        const settings = localCatalog.value?.settings;
        const autoPrint = settings?.print_profile?.auto_print_after_payment ?? settings?.auto_print_after_payment;
        // Open while the checkout click is active, before the IndexedDB write.
        const target = autoPrint ? openOfflinePrintWindow() : null;
        const bill = await save('approved');
        if (bill && target) await printSavedOfflineBill(bill.transaction_uuid, null, target, true);
        else target?.close();
        return;
    }
    const printA4Window = postSaleActions.printA4 ? window.open('about:blank', '_blank') : null;
    const printThermalWindow = postSaleActions.printThermal ? window.open('about:blank', '_blank') : null;
    const whatsappWindow = postSaleActions.whatsapp ? window.open('about:blank', '_blank') : null;

    const sale = await save('approved', { reset: true, keepLastSale: true });
    if (!sale) {
        [printA4Window, printThermalWindow, whatsappWindow].forEach((target) => target?.close());
        return;
    }

    if (postSaleActions.printA4) printInvoice(sale, printA4Window, 'a4');
    if (postSaleActions.printThermal) printInvoice(sale, printThermalWindow, 'thermal');
    if (postSaleActions.whatsapp) await shareLastSaleWhatsApp(sale, whatsappWindow);
};

// Preview: keep the bill as a draft and show it as an invoice in a new tab, before taking payment.
const previewBill = async () => {
    if (localMode.value) return;
    const previewWindow = window.open('about:blank', '_blank');
    const sale = await save('draft', { print: true, printWindow: previewWindow, printFormat: 'a4' });
    if (!sale && previewWindow) previewWindow.close();
};

const printAndNew = async (format = defaultPrintFormat.value) => {
    const printWindow = window.open('about:blank', '_blank');
    const sale = await save('approved', { print: true, printWindow, printFormat: format });
    if (!sale && printWindow) printWindow.close();
    if (sale) newBill({ keepLastSale: true });
};

const handleShortcut = (event) => {
    if (!['F1', 'F2', 'F3', 'F4', 'F5', 'F6'].includes(event.key)) return;
    event.preventDefault();
    if (event.key === 'F1') newBill();
    if (event.key === 'F2') customerSelect.value?.focus();
    if (event.key === 'F3') scanInput.value?.focus();
    if (event.key === 'F4' && !localMode.value) save('hold');
    if (event.key === 'F5') document.getElementById('payment-panel')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    if (event.key === 'F6' && localMode.value && lastOfflineUuid.value) printSavedOfflineBill(lastOfflineUuid.value);
    if (event.key === 'F6' && !localMode.value) printInvoice();
};

watch(() => totals.value.grand, syncPaymentAmount);
watch(counter, () => {
    closeOfflinePrintWindows();
    lastOfflineUuid.value = null;
    localBills.value = [];
    if (!localMode.value) localStatus.value = { connection: 'Checking API', locked: false, downloaded: false };
    void refreshLocalBills().then(() => synchronize());
});
watch(() => form.branch_id, () => {
    form.warehouse_id = firstWarehouseForBranch(form.branch_id);
});
watch(() => form.customer_id, () => {
    updateCustomerTaxTreatment();
    syncCustomerLookupFromSelection();
    loadCustomerInsight();
});
watch(() => form.invoice_type, (type) => {
    form.items.forEach((item) => applyBillRate(item, type));
    syncPaymentAmount();
    if (type === 'bill_of_supply') {
        form.tax_type = 'exempt';
        return;
    }
    if (form.tax_type === 'exempt') {
        form.tax_type = 'intrastate';
    }
});
watch(() => quickCustomer.gstin, (gstin) => { quickCustomer.gst_type = gstTypeForGstin(quickCustomer.gst_type, gstin); });
watch(() => quickCustomer.whatsapp_same_as_mobile, (checked) => {
    if (checked) quickCustomer.whatsapp_number = quickCustomer.mobile;
});
watch(() => quickCustomer.mobile, (mobile) => {
    if (quickCustomer.whatsapp_same_as_mobile) quickCustomer.whatsapp_number = mobile;
});
watch(customerMobileLookup, () => {
    if (syncingCustomerLookup || localMode.value) return;
    clearTimeout(customerLookupTimer);
    customerLookupTimer = setTimeout(lookupCustomerByMobile, 450);
});

onMounted(async () => {
    window.addEventListener('keydown', handleShortcut);
    focusScanBox(scanInput.value);
    if (localDb) {
        window.addEventListener('online', connectivityChanged);
        window.addEventListener('offline', connectivityChanged);
        syncTimer = window.setInterval(() => (localMode.value ? returnOnline() : synchronize()), 15000);
    }
    if (localBase && 'BroadcastChannel' in window) {
        sessionChannel = new BroadcastChannel(`billiq-pos-session:${localBase}`);
        sessionChannel.onmessage = ({ data }) => {
            if (data === operatorId.value) updateLocalStatus({ locked: true });
        };
    }
    if (props.offlineWorkspace) {
        await useLocalCounter();
        await synchronize();
        return;
    }
    SalesApi.configure(props.endpoints);
    try {
        await loadReferences();
    } catch (error) {
        if (!localDb) throw error;
        showToast('Online counter details are unavailable. Use the offline workspace if enabled.', 'error');
        return;
    }
    // Opened from Sales Invoices > Complete.
    const bill = Number(new URLSearchParams(window.location.search).get('bill'));
    if (bill) {
        await recallBill({ id: bill });
        window.history.replaceState(window.history.state, '', window.location.pathname);
    }
});

onUnmounted(() => {
    disposed = true;
    closeOfflinePrintWindows();
    window.removeEventListener('keydown', handleShortcut);
    window.removeEventListener('online', connectivityChanged);
    window.removeEventListener('offline', connectivityChanged);
    clearInterval(syncTimer);
    if (toastTimer) clearTimeout(toastTimer);
    clearTimeout(customerLookupTimer);
    sessionChannel?.close();
    if (!saving.value && !syncRunning.value) localDb?.close();
});
</script>

<template>
    <component :is="offlineWorkspace ? 'main' : Layout" page="pos" title="POS Billing">
        <template #topbar-title>
            <div class="bill-page-title">
                <span>SALES</span>
                <h1>POS Billing</h1>
                <p>Counter-ready GST billing with stock, payment, hold and print workflows.</p>
            </div>
        </template>

        <div class="pos-saas-page">
            <PosOfflineStatus
                v-if="localDb && counter && !offlineWorkspace && !localMode"
                :key="`${counter.branch_id}:${counter.warehouse_id}`"
                :endpoint="offlineCatalogUrl"
                :operator-id="operatorId"
                :business-id="Number(context.business?.id)"
                :branch-id="Number(form.branch_id)"
                :warehouse-id="Number(form.warehouse_id)"
                :last-synchronized-at="lastSynchronizedAt"
                @state="updateLocalStatus"
            />
            <p v-if="offlineCatalogUrl && !localDb" role="status">Offline checkout requires a secure browser connection.</p>
            <div v-if="localDb && counter && !localStatus.locked" class="pos-local-controls">
                <template v-if="localMode">
                    <Teleport to="#pos-net-slot" defer :disabled="Boolean(offlineWorkspace)">
                        <strong class="pos-net off" title="Bills are saved on this device and sent when the internet is back.">Offline · Cash only</strong>
                    </Teleport>
                    <strong v-if="catalogRefreshRequired" role="status">Refresh the catalog online before starting another offline bill.</strong>
                    <a v-if="offlineWorkspace" :href="offlineCatalogUrl.replace('/offline-catalog', '')">Try online</a>
                </template>
                <template v-else-if="localStatus.downloaded">
                    <button v-if="['Offline', 'API unavailable'].includes(localStatus.connection)" type="button" :disabled="preparingLocal" @click="useLocalCounter">Open offline checkout</button>
                </template>
                <a v-if="!localMode && !localStatus.downloaded && ['Offline', 'API unavailable'].includes(localStatus.connection)"
                    :href="`${localBase === '/' ? '' : localBase}/pos-offline.html`">Open saved counter</a>
            </div>
            <PosPendingBills v-if="!localStatus.locked" :bills="localBills" :format-money="formatMoney"
                :sync-running="syncRunning" :online="browserOnline" :message="syncMessage"
                @sync="synchronize(true, $event)" @print="printSavedOfflineBill" />
            <PosRecovery v-if="showRecovery && localDb && counter && !localStatus.locked"
                :key="`${counter.business_id}:${counter.operator_id}:${counter.branch_id}:${counter.warehouse_id}`"
                :db="localDb" :context="counter" :endpoint="offlineCatalogUrl.replace(/-catalog$/, '-sync')"
                :online="browserOnline" @restored="refreshLocalBills().then(() => synchronize())" />
            <div v-if="localMode && lastOfflineUuid && !localStatus.locked" class="pos-local-controls">
                <button type="button" @click="printSavedOfflineBill(lastOfflineUuid)">Print last offline bill</button>
            </div>
            <p v-if="pendingVerification" role="status">An online checkout is pending verification at this counter.</p>
	            <AppToast
	                :show="Boolean(message)"
	                title="POS Billing"
	                :message="message"
	                :type="messageTone"
	            />

            <section v-if="lastSale" class="pos-payment-success">
                <div>
                    <span>Payment Successful</span>
                    <strong>Invoice {{ lastSale.invoice_number }}</strong>
                    <small>Grand Total: {{ formatMoney(lastSale.grand_total) }}<template v-if="lastSaleWhatsAppNumber"> | WhatsApp {{ lastSaleWhatsAppNumber }}</template></small>
                </div>
                <div class="pos-payment-success-actions">
                    <button type="button" class="primary" @click.stop.prevent="printInvoice(lastSale, null, defaultPrintFormat)">{{ primaryPrintLabel }}</button>
                    <button v-if="defaultPrintFormat !== 'thermal'" type="button" @click.stop.prevent="printInvoice(lastSale, null, 'thermal')">Print Receipt</button>
                    <button v-else type="button" @click.stop.prevent="printInvoice(lastSale, null, 'a4')">Print A4 Invoice</button>
                    <button type="button" :disabled="sharingWhatsApp" @click.stop.prevent="shareLastSaleWhatsApp">{{ sharingWhatsApp ? 'Opening WhatsApp...' : 'Share WhatsApp' }}</button>
                    <button type="button" @click.stop.prevent="newBill()">New Sale</button>
                </div>
            </section>

            <section class="pos-saas-layout">
                <main class="pos-saas-main">
                    <button class="pos-mobile-counter" type="button" aria-controls="pos-counter-details" :aria-expanded="counterDetailsOpen" @click="counterDetailsOpen = !counterDetailsOpen">
                        <span><strong>{{ selectedCustomer?.customer_name || 'Walk-in Customer' }}</strong><small>{{ invoicePartyLabel }}</small></span>
                        <span>{{ counterDetailsOpen ? 'Close' : 'Edit bill' }}</span>
                    </button>
                    <FilterCard id="pos-counter-details" class="pos-counter-details" :class="{ 'is-open': counterDetailsOpen || showQuickCustomer }" title="Counter Details" eyebrow="BILLING">
                        <div class="pos-print-preview">
                            <div>
                                <strong>{{ localMode ? 'OFFLINE BILL' : 'TAX INVOICE' }}</strong>
                                <span>{{ invoicePartyLabel }}</span>
                            </div>
                            <small>{{ selectedCustomer?.customer_name || 'Walk-in Customer' }} | {{ selectedCustomer?.gstin || (invoicePartyType === 'B2B' ? 'GSTIN optional' : 'No GSTIN') }}</small>
                        </div>
                        <div v-if="!canChangeCounterScope" class="pos-counter-scope">
                            <span>Branch / Warehouse</span>
                            <strong>{{ selectedBranch?.name || 'Default Branch' }} / {{ selectedWarehouse?.name || 'Default Warehouse' }}</strong>
                        </div>
                        <label v-if="canChangeCounterScope" class="bill-field">
                            <span>Branch</span>
                            <select v-model="form.branch_id" title="Select branch">
                                <option value="">Select branch</option>
                                <option v-for="branch in references.branches" :key="branch.id" :value="branch.id">{{ branch.name }}</option>
                            </select>
                        </label>
                        <label v-if="canChangeCounterScope" class="bill-field">
                            <span>Warehouse</span>
                            <select v-model="form.warehouse_id" title="Select warehouse">
                                <option value="">Select warehouse</option>
                                <option v-for="warehouse in filteredWarehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option>
                            </select>
                        </label>
                        <label class="bill-field">
                            <span>Invoice Date</span>
                            <input v-model="form.invoice_date" type="date" />
                        </label>
                        <label class="bill-field">
                            <span>Status</span>
                            <span class="bill-status-badge" :class="paymentStatus">{{ statusLabel }}</span>
                        </label>
                        <label class="bill-field">
                            <span>Bill Type</span>
                            <select v-model="form.invoice_type" title="Select B2B, B2C or bill of supply">
                                <option value="retail_invoice">B2C Retail</option>
                                <option value="tax_invoice">B2B Tax Invoice</option>
                                <option value="bill_of_supply">Bill of Supply</option>
                            </select>
                        </label>
                        <label class="bill-field">
                            <span>Tax Type</span>
                            <span class="bill-status-badge" :class="form.tax_type">{{ form.tax_type }}</span>
                        </label>
                        <div class="bill-field pos-customer-field">
                            <div class="pos-customer-picker-row">
                                <PartyPicker ref="customerSelect" v-model="form.customer_id" :parties="customers" empty-label="Walk-in Customer" />
                                <button v-if="!localMode" type="button" class="pos-add-customer" @click="startQuickCustomer">+ New Customer</button>
                            </div>
                        </div>
                        <label v-if="!localMode" class="bill-field pos-customer-field">
                            <span>Mobile / WhatsApp Lookup</span>
                            <input v-model="customerMobileLookup" type="search" placeholder="Enter mobile number" />
                        </label>
                        <div v-if="mobileDigitsLeft && !customerLookup.status" class="pos-customer-lookup">Enter the full 10 digit number ({{ mobileDigitsLeft }} more).</div>
                        <div v-if="customerLookup.status" class="pos-customer-lookup" :class="customerLookup.status">
                            {{ customerLookup.message || (customerLookup.status === 'searching' ? 'Searching customer...' : '') }}
                        </div>
                        <div v-if="customerInsight" class="pos-customer-insight">
                            <strong>{{ customerInsight.customer.customer_name }}</strong>
                            <span>{{ customerInsight.summary.customer_status_label }}</span>
                            <small>{{ customerInsight.summary.total_orders }} Orders | {{ formatMoney(customerInsight.summary.lifetime_sales) }} Lifetime Purchase</small>
                            <small>Last Purchase: {{ formatDate(customerInsight.summary.last_purchase_date) }} | Outstanding: {{ formatMoney(customerInsight.summary.outstanding) }}</small>
                            <button type="button" @click="openCustomerHistory">View Purchase History</button>
                        </div>
                        <div v-if="showQuickCustomer" class="pos-quick-customer" @keydown.enter.prevent="quickCreateCustomer">
                            <strong class="wide">New customer: fill the name and press “Create &amp; Select”.</strong>
                            <label><span>Name</span><input ref="quickCustomerName" v-model="quickCustomer.customer_name" placeholder="Customer name" /></label>
                            <label><span>Mobile</span><input v-model="quickCustomer.mobile" placeholder="9876543210" /></label>
                            <label class="check"><input v-model="quickCustomer.whatsapp_same_as_mobile" type="checkbox" /> WhatsApp same as mobile</label>
                            <label v-if="!quickCustomer.whatsapp_same_as_mobile"><span>WhatsApp</span><input v-model="quickCustomer.whatsapp_number" placeholder="WhatsApp number" /></label>
                            <label><span>GST Type</span><select v-model="quickCustomer.gst_type"><option v-for="type in gstTypes" :key="type.value" :value="type.value">{{ type.label }}</option></select></label>
                            <label><span>GSTIN</span><input v-model="quickCustomer.gstin" maxlength="15" placeholder="Optional GSTIN" /></label>
                            <label><span>Email</span><input v-model="quickCustomer.email" placeholder="Optional email" /></label>
                            <label class="wide"><span>Address</span><input v-model="quickCustomer.billing_address" placeholder="Billing address" /></label>
                            <button type="button" @click="quickCreateCustomer">Create & Select</button>
                        </div>
                        <DispatchDetailsFields v-if="invoicePartyType === 'B2B'" :form="form" class="pos-dispatch" />
                    </FilterCard>

	                    <FilterCard class="pos-product-entry">
	                        <label class="bill-field pos-product-search">
	                            <input ref="scanInput" v-model="search" class="pos-scan-input" type="search" aria-label="Search products or enter barcode" placeholder="Search products or barcode" @focus="scannerFocused = true" @blur="scannerFocused = false" @keyup.enter="scan" @input="searchTyped" />
                            <button type="button" class="pos-camera-button" aria-label="Scan barcode with camera" @click.prevent="cameraOpen = true">Scan<span class="pos-camera-long-label"> with camera</span></button>
                            <div v-if="productResults.length" class="pos-autocomplete">
                                <button v-for="product in productResults" :key="`${product.id}:${product.product_variant_id || 0}`" type="button" :title="`Add ${product.name}`" @click="addFromList(product)">
                                    <span class="pos-product-thumb">
                                        <img v-if="product.image_url" :src="product.image_url" :alt="product.name" />
                                        <b v-else>{{ product.name.slice(0, 2).toUpperCase() }}</b>
                                    </span>
                                    <strong>{{ product.name }}</strong>
                                    <small>{{ product.sku || product.barcode || 'No SKU' }} - HSN {{ product.hsn_code || '-' }} - Stock {{ product.available_stock ?? 'Service' }} - GST {{ product.gst_rate || 0 }}% - {{ formatMoney(product.selling_rate) }}</small>
                                </button>
                            </div>
                        </label>
                        <CameraScanner v-if="cameraOpen" :on-code="scan" @close="cameraOpen = false" />
                        <div v-if="packChoice" class="pos-pack-choice" role="dialog" aria-modal="true" aria-label="Choose the pack">
                            <div>
                                <strong>{{ packChoice.product.name }}</strong>
                                <p>These packs are the same size and share one label. Which one is this?</p>
                                <button v-for="pack in packChoice.packs" :key="packName(pack, packChoice.unit)" type="button" @click="choosePack(pack)">
                                    <span>{{ packName(pack, packChoice.unit) }}</span><b>{{ formatMoney(pack.pack_price) }}</b>
                                </button>
                                <button type="button" class="cancel" @click="packChoice = null">Cancel</button>
                            </div>
                        </div>
                        <div v-if="!localMode" class="pos-recent-products">
                            <button v-for="product in recentProducts" :key="product.id" type="button" :title="`Add ${product.name}`" @click="addFromList(product)">
                                <span class="pos-product-thumb">
                                    <img v-if="product.image_url" :src="product.image_url" :alt="product.name" />
                                    <b v-else>{{ product.name.slice(0, 2).toUpperCase() }}</b>
                                </span>
                                <strong>{{ product.name }}</strong>
                                <small>{{ formatMoney(product.selling_rate) }}</small>
                            </button>
                        </div>
                    </FilterCard>

	                    <ProductTable
	                        :items="form.items"
	                        :line-total="productLineTotal"
                        :line-details="productLineDetails"
                        :highlight-key="highlightedRowKey"
                        @increment="updateQty($event, 1)"
                        @decrement="updateQty($event, -1)"
                        @remove="removeItem"
                        @change="syncPaymentAmount"
	                        @quantity-change="normalizeQty"
	                        @pack="setPackQty"
	                        @batch-change="updateBatchStock"
	                    >
	                        <template #packing="{ item }"><PackingSelection :item="item" /></template>
                            <template #serials="{ item }">
                            <SerialAssignment v-if="item.serial_required" v-model="item.serials" :quantity="Number(item.quantity) + Number(item.free_quantity || 0)" :scope="{ product_id: item.product_id, branch_id: form.branch_id, warehouse_id: form.warehouse_id, product_variant_id: item.product_variant_id || null, batch_id: item.batch_id || null }" purpose="sale" @error="showToast($event, 'error')" />
                        </template>
                        <template #footer>
	                            <a v-if="canAddProduct" class="pos-manual-product-button" href="/app/inventory/products?action=create" target="_blank" rel="noopener" title="Opens in a new tab, so this bill stays here">+ New Product</a>
	                            <span v-if="hasCartItems" class="pos-table-items">{{ form.items.length }} Items</span>
	                            <button v-if="hasCartItems" type="button" class="pos-clear-cart-button" @click="form.items = []; syncPaymentAmount()">Clear Cart</button>
	                        </template>
	                    </ProductTable>

                    <label v-if="packingShortage && canOverridePacking" class="pos-remarks">
                        <span>Packing stock override reason</span>
                        <textarea v-model="packingOverride" maxlength="255" rows="2" placeholder="Record why this sale can proceed with the available packing." />
                    </label>
                    <label class="pos-remarks">
                        <span>Remarks (saved with the bill, not printed)</span>
                        <textarea v-model="form.remarks" rows="2" maxlength="2000" placeholder="e.g. delivery on Friday, paid by son"></textarea>
                    </label>

                    <FilterCard v-if="!localMode && heldBills.length" title="Held Bills" eyebrow="RECALL">
                        <template #actions>
                            <span class="bill-status-badge hold">{{ heldBills.length }} held</span>
                        </template>
                        <div class="pos-held-list">
                            <button v-for="bill in heldBills" :key="bill.id" type="button" @click="recallBill(bill)">
                                <span class="pos-held-number">{{ bill.invoice_number }}</span>
                                <span class="pos-held-meta">{{ bill.customer }}</span>
                                <strong>{{ formatMoney(bill.grand_total) }}</strong>
                            </button>
                        </div>
                    </FilterCard>
                </main>

                <aside class="pos-saas-side">
                    <SummaryCard title="Invoice Summary" eyebrow="TOTALS" :rows="summaryRows">
                        <template #badge>
                            <span class="bill-status-badge" :class="paymentStatus">{{ statusLabel }}</span>
                        </template>
                        <div class="pos-manual-discount">
                            <label>
                                <span>Manual Discount</span>
                                <select v-model="form.voucher_discount_type" @change="applyManualDiscount">
                                    <option value="">None</option>
                                    <option value="amount">Amount</option>
                                    <option value="percentage">Percent</option>
                                </select>
                            </label>
                            <label>
                                <span>Value</span>
                                <input
                                    v-model.number="form.voucher_discount_value"
                                    type="number"
                                    min="0"
                                    :max="form.voucher_discount_type === 'percentage' ? 100 : undefined"
                                    step="0.01"
                                    placeholder="0"
                                    @input="applyManualDiscount"
                                />
                            </label>
                            <button type="button" :disabled="!form.voucher_discount_type && !form.voucher_discount_value" @click="clearManualDiscount">Clear</button>
                            <small>{{ manualDiscountLabel }}</small>
                        </div>
                    </SummaryCard>

                    <PaymentPanel
                        tabindex="-1"
                        :cash-only="localMode"
                        v-model:payment-mode="paymentMode"
                        :payments="form.payments"
                        :methods="localMode ? paymentMethods.filter((method) => method.type === 'cash') : paymentMethods"
                        :grand-total="formatMoney(totals.grand)"
                        :received="formatMoney(totals.paid)"
                        :balance="formatMoney(totals.balance)"
                        :change="formatMoney(totals.change)"
                        @update:payment-mode="setPaymentMode"
                    >
                        <template #actions>
                            <div v-if="!localMode" class="pos-post-sale-actions">
                                <div class="pos-post-sale-actions-head">
                                    <span>After Complete</span>
                                    <strong>{{ selectedPostSaleActionCount }} selected</strong>
                                </div>
                                <label>
                                    <input v-model="postSaleActions.printThermal" type="checkbox" />
                                    <span>Print 80mm</span>
                                </label>
                                <label>
                                    <input v-model="postSaleActions.printA4" type="checkbox" />
                                    <span>Print A4</span>
                                </label>
                                <label>
                                    <input v-model="postSaleActions.whatsapp" type="checkbox" />
                                    <span>Share WhatsApp</span>
                                </label>
                            </div>
                        </template>
                    </PaymentPanel>
                </aside>
            </section>

	            <ActionFooter>
	                <div class="pos-footer-cart">
	                    <div class="pos-footer-cart-icon">▣</div>
	                    <div>
	                        <strong>{{ form.items.length }} Items in Cart</strong>
	                        <span>You Saved {{ formatMoney(totals.priceSaving) }} ({{ savingPercent.toFixed(2) }}%)</span>
	                    </div>
	                </div>
	                <div class="pos-footer-metrics">
	                    <div><span>Total Quantity</span><strong>{{ Math.round(totalQuantity * 1000) / 1000 }}</strong></div>
	                    <div><span>Taxable Value</span><strong>{{ formatMoney(totals.taxable) }}</strong></div>
	                    <div><span>Total Tax</span><strong>{{ formatMoney(totals.tax) }}</strong></div>
	                    <div class="grand"><span>Grand Total</span><strong>{{ formatMoney(totals.grand) }}</strong></div>
	                </div>
	                <div class="pos-footer-actions">
	                    <div v-if="!localMode" id="pos-secondary-actions" class="pos-footer-group pos-secondary-actions" :class="{ 'is-open': saleActionsOpen }">
                        <button class="pos-action secondary" type="button" title="See how the invoice will look (saves it as a draft)" :disabled="saving || !hasCartItems" @click="previewBill">Preview</button>
                        <button class="pos-action secondary" type="button" title="Save invoice as draft" :disabled="saving || !hasCartItems" @click="save('draft')">{{ saving && savingAction === 'draft' ? 'Saving...' : 'Save Draft' }}</button>
                        <button class="pos-action secondary" type="button" title="Hold invoice for later recall" :disabled="saving || !hasCartItems" @click="save('hold')">{{ saving && savingAction === 'hold' ? 'Holding...' : 'Hold Bill' }}</button>
                    </div>
                    <div class="pos-footer-group">
	                        <button class="pos-action complete primary" type="button" :title="localMode ? 'Save cash bill locally' : 'Complete sale and post invoice'" :disabled="saving || !hasCartItems || sharingWhatsApp || pendingVerification || (counter && localStatus.locked) || (localMode && catalogRefreshRequired)" @click.stop.prevent="completeSale">
                            <span>{{ saving && savingAction === 'approved' ? 'Completing...' : (localMode ? 'Save Offline Cash Bill' : 'Complete Sale') }}</span>
                            <strong>{{ formatMoney(totals.grand) }}</strong>
                        </button>
                    </div>
                    <button class="pos-action pos-mobile-more" type="button" aria-controls="pos-secondary-actions" :aria-expanded="saleActionsOpen" :disabled="!hasCartItems" @click="saleActionsOpen = !saleActionsOpen">{{ saleActionsOpen ? 'Close' : 'More' }}</button>
                    <button class="pos-action pos-mobile-payment" type="button" :disabled="!hasCartItems" @click="goToPayment">Payment</button>
                </div>
            </ActionFooter>
        </div>
    </component>
</template>

<style scoped>
.pos-pack-choice { position: fixed; inset: 0; z-index: 3000; display: grid; place-items: center; padding: 16px; background: rgba(15, 23, 42, .55); }
.pos-pack-choice > div { display: grid; gap: 8px; width: min(380px, 100%); padding: 18px; background: #fff; border-radius: 12px; }
.pos-pack-choice p { margin: 0 0 4px; color: #5f6d82; font-size: 13px; }
.pos-pack-choice button { display: flex; justify-content: space-between; gap: 10px; min-height: 48px; padding: 10px 14px; border: 1px solid #b9cbf5; border-radius: 10px; background: #f3f7ff; color: #142139; font-size: 15px; font-weight: 700; }
.pos-pack-choice button.cancel { justify-content: center; border-color: #d8e0eb; background: #fff; color: #64748b; font-weight: 600; }
.pos-mobile-counter,
.pos-action.pos-mobile-more,
.pos-action.pos-mobile-payment { display: none; }

.pos-local-controls { display: flex; flex-wrap: wrap; align-items: center; gap: .6rem; margin: .6rem 0; }
.pos-local-controls button, .pos-local-controls a { color: #1749b9; text-decoration: underline; }
.pos-local-controls input { margin: 0 .5rem; border: 1px solid #a7b4c8; border-radius: .25rem; }
a.pos-manual-product-button{display:inline-flex;align-items:center;text-decoration:none}
.pos-saas-page {
    display: grid;
    gap: 12px;
    padding-bottom: 92px;
}

.pos-saas-layout {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 360px;
    gap: 18px;
    align-items: start;
}

.pos-payment-success {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    padding: 12px 14px;
    border: 1px solid #bbf7d0;
    border-radius: 8px;
    background: #f0fdf4;
}

.pos-payment-success span,
.pos-payment-success small {
    display: block;
    color: #15803d;
    font-size: 11px;
    font-weight: 900;
}

.pos-payment-success strong {
    display: block;
    margin: 3px 0;
    color: #0f172a;
    font-size: 16px;
    font-weight: 950;
}

.pos-payment-success-actions {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 8px;
}

.pos-payment-success-actions button {
    min-height: 38px;
    padding: 8px 12px;
    border: 1px solid #bbd1f4;
    border-radius: 8px;
    background: #fff;
    color: #24446f;
    font-size: 12px;
    font-weight: 900;
    cursor: pointer;
}

.pos-payment-success-actions .primary {
    border-color: #155ee8;
    background: #155ee8;
    color: #fff;
}

.pos-saas-main,
.pos-saas-side {
    display: grid;
    gap: 14px;
    min-width: 0;
}

.pos-saas-side {
    position: sticky;
    top: 86px;
}

.pos-print-preview {
    grid-column: 1 / -1;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    min-height: 66px;
    padding: 12px 14px;
    border-bottom: 1px solid #e6edf5;
    background: #ffffff;
}

.pos-print-preview strong {
    display: inline-flex;
    align-items: center;
    min-height: 38px;
    padding: 7px 16px;
    border-radius: 7px;
    background: #082747;
    color: #fff;
    font-size: 14px;
    font-weight: 950;
}

.pos-print-preview span {
    display: inline-flex;
    margin-left: 8px;
    padding: 7px 12px;
    border: 1px solid #bae6d4;
    border-radius: 7px;
    background: #e9fbf3;
    color: #047857;
    font-size: 11px;
    font-weight: 900;
}

.pos-print-preview small {
    color: #0f5de8;
    font-size: 12px;
    font-weight: 900;
    text-align: right;
}

.pos-counter-scope {
    grid-column: span 2;
    display: grid;
    gap: 3px;
    min-height: 54px;
    padding: 10px 12px;
    border: 1px solid var(--bill-line);
    border-radius: 8px;
    background: #f8fafc;
}

.pos-counter-scope span,
.pos-counter-scope strong {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.pos-counter-scope span { color: var(--bill-muted); font-size: 11px; font-weight: 850; }
.pos-counter-scope strong { color: #142139; font-size: 13px; }
.pos-customer-field { min-width: 0; }
.pos-customer-picker-row { display: flex; align-items: end; gap: 8px; }
.pos-customer-picker-row :deep(.search-select) { flex: 1; min-width: 0; }
.pos-add-customer { min-height: 38px; padding: 8px 10px; border: 1px solid #cfe0ff; border-radius: 8px; background: #edf4ff; color: #2457d6; font-size: 12px; font-weight: 800; white-space: nowrap; }

.pos-customer-lookup,
.pos-customer-insight,
.pos-dispatch { grid-column: 1 / -1; }
.pos-quick-customer {
    grid-column: 1 / -1;
    border: 1px solid var(--bill-line);
    border-radius: 8px;
    background: #f8fafc;
}

.pos-remarks {
    display: grid;
    gap: 6px;
    padding: 12px 14px;
    background: #fff;
    border: 1px solid var(--bill-line);
    border-radius: 8px;
    color: #536179;
    font-size: 12px;
    font-weight: 800;
}

.pos-remarks textarea {
    width: 100%;
    min-height: 44px;
    padding: 10px;
    border: 1px solid #d8e0eb;
    border-radius: 8px;
    color: #26344d;
    font: inherit;
    font-size: 14px;
    font-weight: 500;
    resize: vertical;
}

.pos-quick-customer > strong {
    color: #1e40af;
    font-size: 13px !important;
}

.pos-customer-lookup {
    padding: 9px 10px;
    color: #536179;
    font-size: 12px;
    font-weight: 850;
}

.pos-customer-lookup.found { border-color: #bbf7d0; background: #ecfdf5; color: #15803d; }
.pos-customer-lookup.new { border-color: #bfdbfe; background: #eff6ff; color: #1e40af; }
.pos-customer-lookup.unavailable,
.pos-customer-lookup.invalid,
.pos-customer-lookup.multiple { border-color: #fecdd3; background: #fff1f2; color: #be123c; }

.pos-customer-insight {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 3px 12px;
    padding: 10px 12px;
}

.pos-customer-insight strong { color: #142139; font-size: 13px; }
.pos-customer-insight span { color: #2457d6; font-size: 11px; font-weight: 900; }
.pos-customer-insight small { color: #64748b; font-size: 11px; }

.pos-customer-insight button,
.pos-quick-customer button,
.pos-manual-product-button,
.pos-clear-cart-button {
    min-height: 36px;
    padding: 7px 11px;
    border: 1px solid #d8e0eb;
    border-radius: 8px;
    background: #fff;
    color: #2457d6;
    font-size: 12px;
    font-weight: 900;
    cursor: pointer;
}

.pos-customer-insight button {
    grid-row: 1 / span 3;
    grid-column: 2;
    align-self: center;
}

.pos-quick-customer {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 8px;
    padding: 10px;
}

.pos-quick-customer label {
    display: grid;
    gap: 4px;
    color: #64748b;
    font-size: 11px;
    font-weight: 850;
}

.pos-quick-customer input { min-height: 36px; }
.pos-quick-customer .wide { grid-column: span 2; }
.pos-quick-customer .check { display: flex; align-items: center; gap: 7px; }
.pos-quick-customer .check input { min-height: auto; width: auto; }
.pos-quick-customer button { border-color: #2457d6; background: #2457d6; color: #fff; }

.pos-product-search {
    position: relative;
    grid-column: 1 / -1;
    display: block;
    width: 100%;
}

.pos-camera-button {
    min-height: 44px;
    margin-top: 8px;
    padding: 8px 16px;
    color: #2457d6;
    background: #fff;
    border: 1px solid #b9cbf5;
    border-radius: 8px;
    font-weight: 750;
    cursor: pointer;
}

@media (max-width: 720px) {
    .pos-camera-button { width: 100%; }
}

.pos-scan-input {
    display: block;
    width: 100% !important;
    min-height: 56px !important;
    border: 2px solid #2f6bff !important;
    border-radius: 8px !important;
    background: #fff !important;
    font-size: 17px !important;
    font-weight: 650;
}

.pos-scan-input:focus {
    border-color: #1457ff !important;
    box-shadow: 0 0 0 4px rgba(36, 87, 214, .12);
    outline: 0;
}

.pos-autocomplete {
    position: absolute;
    top: 82px;
    left: 0;
    right: 0;
    z-index: 12;
    display: grid;
    max-height: min(420px, 55vh);
    overflow: auto;
    border: 1px solid var(--bill-line);
    border-radius: 8px;
    background: #fff;
    box-shadow: 0 18px 40px rgba(15, 34, 66, .14);
}

.pos-autocomplete button {
    display: grid;
    grid-template-columns: 40px 1fr;
    column-gap: 10px;
    align-items: center;
    justify-items: start;
    padding: 9px 10px;
    border: 0;
    border-bottom: 1px solid #edf2f7;
    background: #fff;
    text-align: left;
    cursor: pointer;
}

.pos-autocomplete small { grid-column: 2; color: var(--bill-muted); font-size: 11px; }

.pos-product-thumb {
    width: 36px;
    height: 36px;
    overflow: hidden;
    display: grid;
    place-items: center;
    border-radius: 8px;
    background: #eef2ff;
    color: var(--bill-accent-dark);
    font-size: 11px;
    font-weight: 900;
}

.pos-product-thumb img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.pos-recent-products { display: none; }

.pos-held-list {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
    gap: 8px;
}

.pos-held-list button {
    width: 100%;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    grid-template-areas: "number amount" "meta amount";
    align-items: center;
    gap: 3px 10px;
    padding: 10px 12px;
    border: 1px solid var(--bill-line);
    border-radius: 8px;
    background: #f8fafc;
    text-align: left;
    cursor: pointer;
}

.pos-held-list button:hover { border-color: #9ec2ff; background: #eef6ff; }
.pos-held-number { grid-area: number; color: #142139; font-size: 12px; font-weight: 900; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.pos-held-meta { grid-area: meta; color: var(--bill-muted); font-size: 11px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.pos-held-list strong { grid-area: amount; color: #173b77; font-size: 12px; white-space: nowrap; }

.pos-manual-product-button { justify-self: start; }
.pos-clear-cart-button { color: #ef4444; }
.pos-clear-cart-button:disabled { opacity: .45; cursor: not-allowed; }
.pos-table-items { color: #64748b; font-size: 12px; font-weight: 850; }

.pos-manual-discount {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 92px auto;
    gap: 8px;
    align-items: end;
    padding-top: 12px;
    margin-top: 10px;
    border-top: 1px solid #e6edf5;
}

.pos-manual-discount label {
    display: grid;
    gap: 4px;
    min-width: 0;
}

.pos-manual-discount span,
.pos-manual-discount small {
    color: #64748b;
    font-size: 11px;
    font-weight: 850;
}

.pos-manual-discount small {
    grid-column: 1 / -1;
    color: #15803d;
}

.pos-manual-discount button {
    min-height: 40px;
    padding: 7px 10px;
    border: 1px solid #d8e0eb;
    border-radius: 8px;
    background: #fff;
    color: #ef4444;
    font-size: 12px;
    font-weight: 900;
    cursor: pointer;
}

.pos-manual-discount button:disabled {
    opacity: .45;
    cursor: not-allowed;
}

.pos-post-sale-actions {
    display: grid;
    gap: 8px;
    padding-top: 12px;
    margin-top: 12px;
    border-top: 1px solid #e6edf5;
}

.pos-post-sale-actions-head,
.pos-post-sale-actions label {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}

.pos-post-sale-actions-head span {
    color: #2563eb;
    font-size: 11px;
    font-weight: 950;
    letter-spacing: .08em;
    text-transform: uppercase;
}

.pos-post-sale-actions-head strong {
    color: #64748b;
    font-size: 11px;
    font-weight: 850;
}

.pos-post-sale-actions label {
    min-height: 38px;
    justify-content: flex-start;
    padding: 8px 10px;
    border: 1px solid #d8e0eb;
    border-radius: 8px;
    background: #f8fafc;
    color: #24354f;
    font-size: 12px;
    font-weight: 900;
    cursor: pointer;
}

.pos-post-sale-actions input {
    width: 16px;
    height: 16px;
    accent-color: #155ee8;
}

:deep(.bill-ui-card) {
    border-color: #dfe7f1;
    box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 14px 34px rgba(15, 23, 42, .05);
}

:deep(.bill-filter-card:first-child) {
    padding: 0;
    overflow: hidden;
}

:deep(.bill-filter-card:first-child .bill-ui-card-head) {
    display: none;
}

:deep(.bill-filter-grid) {
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px 16px;
}

:deep(.bill-filter-card:first-child .bill-filter-grid) {
    padding: 0 14px 14px;
}

:deep(.bill-filter-card:nth-of-type(2) .bill-filter-grid) {
    display: block;
}

:deep(.bill-filter-card:nth-of-type(2)) {
    padding: 12px 14px;
}

:deep(.bill-filter-grid > .bill-field) {
    grid-column: span 1;
}

/* The customer picker and mobile lookup need room: two columns each (this rule is more specific than the one above). */
:deep(.bill-filter-grid > .bill-field.pos-customer-field) {
    grid-column: span 2;
}

:deep(.bill-field > span) {
    color: #334155;
    font-size: 11px;
}

:deep(.bill-ui-card input),
:deep(.bill-ui-card select) {
    min-height: 40px;
}

:deep(.bill-product-table-wrap) {
    max-height: calc(100vh - 420px);
    min-height: 230px;
    border: 1px solid #dfe7f1;
    border-radius: 8px;
    margin: 0 14px;
}

:deep(.bill-product-table-card.is-empty .bill-product-table-wrap) {
    min-height: 170px;
}

:deep(.bill-product-table-card.is-empty .bill-empty-row) {
    height: 118px;
}

:deep(.bill-product-table) {
    min-width: 820px;
}

:deep(.bill-product-table th:nth-child(9)),
:deep(.bill-product-table td:nth-child(9)),
:deep(.bill-product-table th:nth-child(10)),
:deep(.bill-product-table td:nth-child(10)) {
    display: none;
}

:deep(.bill-product-table th) {
    background: #f8fafc;
    color: #475569;
}

:deep(.bill-product-table td) {
    padding: 12px 10px;
}

:deep(.bill-product-table-footer) {
    display: grid;
    grid-template-columns: auto 1fr auto;
    align-items: center;
    gap: 12px;
    padding: 12px 14px 14px;
}

:deep(.bill-summary-card),
:deep(.bill-payment-panel) {
    position: static;
}

:deep(.bill-summary-row) {
    padding: 8px 0;
    font-size: 12px;
}

:deep(.bill-summary-row.divider),
:deep(.bill-summary-row:nth-child(3)) {
    margin-top: 6px;
    padding-top: 13px;
    border-top: 1px dashed #b8c4d6;
}

:deep(.bill-summary-row strong) {
    color: #0f172a;
}

:deep(.bill-summary-row.saving strong) {
    color: #078044;
}

:deep(.bill-summary-row.grand strong),
:deep(.bill-payment-total) {
    color: #155ee8;
    font-size: 25px;
}

:deep(.bill-payment-methods) {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 1px;
    background: #dfe7f1;
    overflow: hidden;
    border: 1px solid #dfe7f1;
    border-radius: 8px;
}

:deep(.bill-payment-methods button) {
    border: 0;
    border-radius: 0;
    background: #fff;
    min-height: 38px;
    padding: 6px 4px;
    font-size: 11px;
}

:deep(.bill-payment-methods button.active) {
    background: #eff6ff;
    color: #155ee8;
}

:deep(.bill-payment-line) {
    grid-template-columns: 1fr 120px;
}

:deep(.bill-payment-balance div:first-child) {
    background: #effaf4;
}

:deep(.bill-payment-balance div:nth-child(2)) {
    background: #fff7ed;
}

:deep(.bill-payment-balance div:nth-child(3)) {
    background: #f5f8ff;
}

:deep(.bill-action-footer) {
    position: fixed;
    left: 0;
    right: 0;
    bottom: 0;
    z-index: 40;
    display: grid;
    grid-template-columns: minmax(230px, 1.1fr) minmax(360px, 2.2fr) auto;
    gap: 18px;
    align-items: center;
    padding: 14px 20px;
    border-top: 1px solid #dfe7f1;
    background: #ffffff;
    box-shadow: 0 -18px 44px rgba(15, 23, 42, .12);
}

.pos-footer-cart {
    display: grid;
    grid-template-columns: 52px minmax(0, 1fr);
    gap: 10px;
    align-items: center;
}

.pos-footer-cart-icon {
    display: grid;
    place-items: center;
    width: 52px;
    height: 52px;
    border: 1px solid #d8e3f1;
    border-radius: 8px;
    color: #155ee8;
    font-size: 22px;
}

.pos-footer-cart strong,
.pos-footer-cart span {
    display: block;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.pos-footer-cart strong {
    color: #0f172a;
    font-size: 13px;
    font-weight: 950;
}

.pos-footer-cart span {
    margin-top: 4px;
    color: #078044;
    font-size: 12px;
    font-weight: 900;
}

.pos-footer-metrics {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 0;
}

.pos-footer-metrics div {
    min-width: 0;
    padding: 0 18px;
    border-left: 1px solid #e2e8f0;
}

.pos-footer-metrics span {
    display: block;
    color: #475569;
    font-size: 11px;
    font-weight: 800;
    text-align: center;
}

.pos-footer-metrics strong {
    display: block;
    margin-top: 4px;
    color: #0f172a;
    font-size: 15px;
    font-weight: 950;
    text-align: center;
}

.pos-footer-metrics .grand strong {
    color: #155ee8;
    font-size: 24px;
    line-height: 1;
}

.pos-footer-actions {
    display: flex;
    justify-content: flex-end;
    gap: 12px;
    flex-wrap: nowrap;
}

.pos-footer-group {
    display: flex;
    gap: 10px;
}

.pos-action {
    min-height: 52px;
    padding: 9px 16px;
    border: 1px solid #d8e0eb;
    border-radius: 8px;
    background: #fff;
    color: #344159;
    font-size: 12px;
    font-weight: 900;
    cursor: pointer;
    white-space: nowrap;
}

.pos-action.secondary { background: #ffffff; }
.pos-action.print { color: #24446f; }

.pos-action.complete {
    display: grid;
    grid-template-columns: auto auto;
    gap: 12px;
    align-items: center;
    min-width: 226px;
    border-color: #155ee8;
    background: #155ee8;
    color: #fff;
}

.pos-action.complete strong {
    font-size: 14px;
}

.pos-action:disabled {
    cursor: not-allowed;
    opacity: .52;
}

.pos-action.print:disabled {
    background: #f8fafc;
    color: #94a3b8;
}

@media (min-width: 1500px) {
    .pos-saas-layout {
        grid-template-columns: minmax(0, 1fr) 390px;
    }
}

@media (max-width: 1366px) {
    .pos-saas-layout {
        grid-template-columns: minmax(0, 1fr) 330px;
        gap: 14px;
    }

    .pos-scan-input {
        min-height: 52px !important;
        font-size: 15px !important;
    }

    :deep(.bill-filter-grid) {
        grid-template-columns: repeat(4, minmax(0, 1fr));
    }

    :deep(.bill-action-footer) {
        grid-template-columns: minmax(210px, .9fr) minmax(340px, 1.4fr) auto;
        gap: 12px;
        padding: 12px 16px;
    }

    .pos-footer-metrics div {
        padding: 0 12px;
    }

    .pos-action {
        padding-inline: 14px;
    }
}

@media (max-width: 1180px) {
    .pos-saas-layout {
        grid-template-columns: 1fr;
    }

    .pos-saas-side {
        position: static;
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    :deep(.bill-product-table-wrap) {
        max-height: 520px;
    }

    :deep(.bill-action-footer) {
        grid-template-columns: 1fr;
    }

    .pos-footer-actions,
    .pos-footer-group {
        justify-content: stretch;
    }

    .pos-action {
        flex: 1 1 auto;
    }
}

@media (max-width: 760px) {
    .pos-saas-page {
        padding-bottom: calc(96px + env(safe-area-inset-bottom));
    }

    .pos-saas-layout,
    .pos-saas-main,
    .pos-saas-side { gap: 10px; }
    .pos-product-entry { order: -2; }
    .pos-mobile-counter {
        order: -1;
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        min-width: 0;
        min-height: 52px;
        padding: 8px 12px;
        border: 1px solid #dfe7f1;
        border-radius: 12px;
        background: #fff;
        color: #155ee8;
        font-weight: 750;
        text-align: left;
    }
    .pos-mobile-counter strong,
    .pos-mobile-counter small { display: block; }
    .pos-mobile-counter strong { color: #142139; overflow-wrap: anywhere; }
    .pos-mobile-counter small { color: #64748b; font-size: 11px; }
    .pos-mobile-counter > span:last-child { white-space: nowrap; }
    .pos-counter-details:not(.is-open) { display: none; }
    .pos-product-entry :deep(.bill-filter-grid) { grid-template-columns: minmax(0, 1fr); }
    .pos-product-search { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; gap: 8px; }
    .pos-product-search .pos-camera-button { width: auto; min-height: 46px; margin-top: 0; }
    .pos-camera-long-label { display: none; }
    :deep(.bill-product-table-card .empty-state) { min-height: 0; padding: 22px 12px; }
    :deep(.bill-product-table-card .empty-icon) { display: none; }
    :deep(.bill-payment-balance) { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 5px; }
    :deep(.bill-payment-balance div) { min-width: 0; padding-inline: 6px; overflow-wrap: anywhere; }
    :deep(.bill-payment-panel) { scroll-margin-top: 12px; }
    .pos-post-sale-actions label { min-height: 44px; padding-block: 6px; }

    .pos-saas-side,
    .pos-held-list {
        grid-template-columns: 1fr;
    }

    .pos-payment-success {
        align-items: stretch;
        flex-direction: column;
    }

    .pos-payment-success-actions {
        justify-content: stretch;
    }

    .pos-payment-success-actions button {
        flex: 1 1 auto;
    }

    .pos-print-preview {
        align-items: stretch;
        flex-direction: column;
    }

    .pos-print-preview small {
        text-align: left;
    }

    .pos-quick-customer,
    .pos-footer-metrics {
        grid-template-columns: 1fr;
    }

    .pos-quick-customer .wide,
    :deep(.bill-filter-grid > .bill-field),
    .pos-customer-field,
    .pos-counter-scope {
        grid-column: auto;
    }

    .pos-customer-insight {
        grid-template-columns: 1fr;
    }

    .pos-customer-insight button {
        grid-row: auto;
        grid-column: auto;
    }

    :deep(.bill-filter-grid) {
        grid-template-columns: 1fr;
    }

    :deep(.bill-action-footer) {
        gap: 6px;
        padding: 6px 10px calc(6px + env(safe-area-inset-bottom));
    }

    .pos-footer-cart,
    .pos-footer-metrics {
        display: none;
    }

    .pos-footer-actions {
        display: grid;
        grid-template-columns: auto auto minmax(0, 1fr);
        gap: 6px;
    }

    .pos-secondary-actions {
        display: none;
        grid-column: 1 / -1;
        grid-row: 1;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 6px;
    }

    .pos-secondary-actions.is-open { display: grid; }
    .pos-footer-actions > .pos-footer-group:not(.pos-secondary-actions) {
        grid-column: 3;
        grid-row: 2;
        min-width: 0;
    }

    .pos-action.pos-mobile-more,
    .pos-action.pos-mobile-payment { display: block; grid-row: 2; }
    .pos-action.pos-mobile-more { grid-column: 1; }
    .pos-action.pos-mobile-payment { grid-column: 2; }
    .pos-footer-actions .pos-action {
        min-width: 0;
        min-height: 48px;
        padding: 5px 8px;
    }

    .pos-footer-actions .pos-action.complete { grid-template-columns: 1fr; gap: 1px; width: 100%; }

    /* Branch, warehouse, date and status sit two to a row, so the product search comes up on the first screen. */
    :deep(.bill-filter-grid) {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 8px;
    }

    :deep(.bill-filter-grid > .bill-field:nth-last-child(1):nth-child(odd)) { grid-column: 1 / -1; }
    .pos-customer-field,
    .pos-counter-scope { grid-column: 1 / -1; }
}

/* Readability: bigger, bolder text on the billing counter. Cashiers read it at arm's length, often in poor light. */
.pos-saas-page { font-size: 15px; }
.pos-saas-page :deep(.bill-ui-card-head > div > span) { font-size: 12px; font-weight: 900; }
.pos-saas-page :deep(.bill-field > span) { font-size: 13px; font-weight: 800; color: #334155; }
.pos-saas-page :deep(.bill-field input), .pos-saas-page :deep(.bill-field select) { font-size: 15px; font-weight: 600; }
.pos-saas-page :deep(.bill-status-badge) { font-size: 13px; font-weight: 800; }
.pos-saas-page :deep(.search-select-label) { font-size: 13px; font-weight: 800; color: #334155; }
.pos-print-preview span { font-size: 13px; }
.pos-print-preview small { font-size: 14px; }
.pos-counter-scope span { font-size: 13px; font-weight: 800; color: #334155; }
.pos-counter-scope strong { font-size: 15px; font-weight: 800; }
.pos-add-customer, .pos-manual-product-button, .pos-clear-cart-button, .pos-table-items, .pos-remarks { font-size: 14px; font-weight: 800; }
.pos-camera-button, .pos-camera-long-label { font-size: 15px; font-weight: 800; }
.pos-saas-page :deep(.bill-ui-card > div > strong) { font-size: 16px; font-weight: 900; }
.pos-saas-page :deep(.bill-ui-card > div > span) { font-size: 13px; font-weight: 600; color: #475569; }
.pos-saas-page :deep(.bill-summary-row) { font-size: 15px; font-weight: 600; color: #1f2937; }
.pos-saas-page :deep(.bill-summary-row span) { font-size: 15px; font-weight: 600; color: #1f2937; }
.pos-saas-page :deep(.bill-summary-row strong) { font-size: 15px; font-weight: 800; }
.pos-saas-page :deep(.bill-summary-row.grand span) { font-size: 17px; font-weight: 900; }
.pos-saas-page :deep(.bill-summary-row.grand strong) { font-size: 26px; font-weight: 900; }
.pos-manual-discount select, .pos-manual-discount input { font-size: 15px; font-weight: 600; }
.pos-manual-discount span, .pos-manual-discount small { font-size: 13px; font-weight: 800; }
.pos-manual-discount button { font-size: 14px; }
.pos-saas-page :deep(.bill-payment-methods button) { font-size: 14px; font-weight: 800; min-height: 44px; }
.pos-saas-page :deep(.bill-payment-hint) { font-size: 14px; font-weight: 700; color: #334155; }
.pos-saas-page :deep(.bill-payment-balance span) { font-size: 12px; font-weight: 900; }
.pos-saas-page :deep(.bill-payment-balance strong) { font-size: 16px; font-weight: 900; }
.pos-post-sale-actions-head span, .pos-post-sale-actions-head strong { font-size: 13px; }
.pos-post-sale-actions label, .pos-post-sale-actions label span { font-size: 14px; font-weight: 800; }
.pos-footer-cart strong { font-size: 16px; font-weight: 900; }
.pos-footer-cart span { font-size: 14px; font-weight: 800; }
.pos-footer-metrics span { font-size: 13px; font-weight: 800; color: #334155; }
.pos-action { font-size: 15px; font-weight: 900; }
.pos-autocomplete small, .pos-autocomplete :deep(small) { font-size: 13.5px; font-weight: 600; color: #475569; }
.pos-autocomplete strong { font-size: 16px; font-weight: 800; }
.pos-held-meta, .pos-customer-insight small { font-size: 13px; font-weight: 600; }
.pos-customer-insight strong, .pos-quick-customer > strong, .pos-held-list strong { font-size: 14px; font-weight: 800; }
.pos-customer-insight span, .pos-quick-customer label, .pos-customer-lookup { font-size: 13px; font-weight: 800; }
</style>
