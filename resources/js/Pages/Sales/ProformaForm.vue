<script setup>
import { closeSuggestions } from '../../Support/closeSuggestions.js';
import { gstTypes, gstTypeForGstin } from '../../Components/Form/gstTypes.js';
import CameraScanner from '../../Components/Common/CameraScanner.vue';
import { useScanAnywhere } from '../../Support/scanAnywhere.js';
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue';
import axios from 'axios';
import SalesApi from './SalesApi';
import { applyPackRate, isFixedPack, packFields, packName, smallUnit } from '../../Support/packRates.js';

// New / edit form of a proforma invoice. The server calculates the saved totals; the ones here are a live preview.
const props = defineProps({ record: { type: Object, required: true }, references: { type: Object, required: true } });
const emit = defineEmits(['close', 'saved']);

const number = (value) => Number(value || 0);
const round = (value) => Math.round((value + Number.EPSILON) * 100) / 100;
const money = (value) => number(value).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const isoDate = (date) => new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
const today = isoDate(new Date());
const inDays = (days) => isoDate(new Date(Date.now() + days * 86400000));

const record = props.record;
const isNew = !record.id;
let keySeed = 0;
const withKey = (item) => ({ ...item, key: ++keySeed });

const form = reactive({
    branch_id: record.branch_id || '',
    customer_id: record.customer_id || '',
    quotation_date: record.quotation_date || today,
    valid_until: record.id ? (record.valid_until || '') : inDays(15),
    tax_type: record.tax_type || '',
    discount_type: record.discount_type || 'amount',
    discount_value: record.discount_value || '',
    shipping_amount: record.shipping_amount || '',
    notes: record.notes || '',
    terms_conditions: record.terms_conditions || '',
    items: (record.items || []).map((item) => withKey({ ...item, description: item.description || '', discount_type: item.discount_type || 'percentage', discount_value: item.discount_value || '' })),
});

const customer = ref(record.customer || null);
const customerTerm = ref('');
const customerResults = ref([]);
const adding = reactive({ open: false, customer_name: '', mobile: '', gstin: '', gst_type: 'unregistered', saving: false });
watch(() => adding.gstin, (gstin) => { adding.gst_type = gstTypeForGstin(adding.gst_type, gstin); });
const productTerm = ref('');
const productResults = ref([]);
const cameraOpen = ref(false);
const scanning = ref(false);
closeSuggestions('.pf-results', () => { customerResults.value = []; productResults.value = []; });
const searched = ref(false);
const saving = ref(false);
const error = ref('');
const panel = ref(null);
const productInput = ref(null);
const dirty = ref(false);

const firstError = (e, fallback) => Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || fallback;

let customerTimer;
const searchCustomers = () => {
    clearTimeout(customerTimer);
    const term = customerTerm.value.trim();
    if (term.length < 2) { customerResults.value = []; return; }
    customerTimer = setTimeout(async () => {
        const found = await SalesApi.searchCustomers(term).catch(() => []);
        if (customerTerm.value.trim() === term) customerResults.value = (found || []).slice(0, 8);
    }, 250);
};
const chooseCustomer = (row) => {
    customer.value = row;
    form.customer_id = row.id;
    customerTerm.value = '';
    customerResults.value = [];
    adding.open = false;
    dirty.value = true;
};
const changeCustomer = () => { customer.value = null; form.customer_id = ''; };
const startAdding = () => {
    const term = customerTerm.value.trim();
    const isMobile = /^[0-9+ ]{6,}$/.test(term);
    Object.assign(adding, { open: true, customer_name: isMobile ? '' : term, mobile: isMobile ? term : '', gstin: '', gst_type: 'unregistered' });
    customerResults.value = [];
};
const saveCustomer = async () => {
    if (adding.saving) return;
    error.value = '';
    adding.saving = true;
    try {
        const response = await SalesApi.quickCreateCustomer({ customer_name: adding.customer_name, mobile: adding.mobile, gstin: adding.gstin.trim().toUpperCase() || null, gst_type: adding.gst_type });
        chooseCustomer(response.customer || response);
    } catch (e) {
        error.value = firstError(e, 'Could not add the customer.');
    } finally {
        adding.saving = false;
    }
};

const warehouseId = () => {
    const list = props.references.warehouses || [];
    return (list.find((w) => number(w.branch_id) === number(form.branch_id)) || list[0])?.id;
};
let productTimer;
const searchProducts = () => {
    clearTimeout(productTimer);
    searched.value = false;
    const term = productTerm.value.trim();
    if (term.length < 2) { productResults.value = []; return; }
    productTimer = setTimeout(async () => {
        const found = await SalesApi.searchProducts(term, { branch_id: form.branch_id || undefined, warehouse_id: warehouseId(), price_type: customer.value?.price_type || 'retail' }).catch(() => []);
        if (productTerm.value.trim() !== term) return;
        productResults.value = (found || []).slice(0, 10);
        searched.value = true;
    }, 250);
};
const addProduct = (product) => {
    form.items.push(withKey({
        product_id: product.id, product: product.name, sku: product.sku, variant_id: product.product_variant_id || null,
        unit_id: product.unit_id || null, unit: product.unit || 'PCS', description: '',
        quantity: 1, unit_price: number(product.selling_rate), discount_type: 'percentage', discount_value: '',
        gst_rate: number(product.gst_rate), cess_rate: number(product.cess_rate), tax_inclusive: Boolean(product.tax_inclusive),
        ...packFields(product, customer.value?.price_type || 'retail'),
    }));
    applyPackRate(form.items[form.items.length - 1], 'unit_price');
    productTerm.value = '';
    productResults.value = [];
    searched.value = false;
    error.value = '';
    dirty.value = true;
    nextTick(() => panel.value?.querySelector('.pf-item:last-of-type [data-qty]')?.select());
};
const scanProduct = async (code) => {
    const barcode = (typeof code === 'string' ? code : productTerm.value).trim();
    if (!barcode || scanning.value) return { ok: false, text: 'Please scan again.' };
    scanning.value = true;
    try {
        const product = await SalesApi.scanProduct(barcode, {
            branch_id: form.branch_id || undefined,
            warehouse_id: warehouseId(),
            price_type: customer.value?.price_type || 'retail',
        });
        addProduct(product);
        return { ok: true, text: `Added: ${product.name}` };
    } catch (e) {
        const message = firstError(e, 'Product not found');
        error.value = message;
        return { ok: false, text: message };
    } finally {
        scanning.value = false;
        productTerm.value = '';
        productResults.value = [];
        searched.value = false;
    }
};
useScanAnywhere(scanProduct, () => productInput.value);
const setPack = (item, quantity) => {
    item.quantity = quantity;
    item.rate_auto = true;
    applyPackRate(item, 'unit_price');
    dirty.value = true;
};
const customSmall = (item, event) => {
    const typed = number(event.target.value);
    if (typed <= 0) return;
    setPack(item, Math.round((typed / smallUnit(item.unit).per) * 1000) / 1000);
    event.target.value = '';
};
const addFirst = () => { if (productResults.value.length) addProduct(productResults.value[0]); };
const remove = (index) => { form.items.splice(index, 1); dirty.value = true; };

const discountOn = (amount, type, value) => {
    const given = number(value);
    if (given <= 0 || !type) return 0;
    return round(type === 'percentage' ? amount * Math.min(given, 100) / 100 : Math.min(amount, given));
};
const line = (item) => {
    const gross = round(number(item.quantity) * number(item.unit_price));
    const net = Math.max(0, gross - discountOn(gross, item.discount_type, item.discount_value));
    const rate = number(item.gst_rate) + number(item.cess_rate);
    const taxable = item.tax_inclusive && rate > 0 ? round(net * 100 / (100 + rate)) : net;
    const tax = item.tax_inclusive && rate > 0 ? round(net - taxable) : round(taxable * rate / 100);
    return { taxable, tax, total: round(taxable + tax) };
};
const totals = computed(() => {
    const lines = form.items.map(line);
    const taxable = lines.reduce((sum, l) => sum + l.taxable, 0);
    const tax = lines.reduce((sum, l) => sum + l.tax, 0);
    const discount = discountOn(taxable, form.discount_type, form.discount_value);
    const after = Math.max(0, round(taxable - discount));
    const taxAfter = taxable > 0 ? round(tax * after / taxable) : 0;
    const before = round(after + taxAfter + number(form.shipping_amount));
    const grand = Math.round(before);
    return { taxable: after, discount, tax: taxAfter, roundOff: round(grand - before), grand };
});

const close = () => {
    if (dirty.value && !window.confirm('Close without saving?')) return;
    emit('close');
};

const checkForm = () => {
    error.value = '';
    if (!form.customer_id) { error.value = 'Choose the customer.'; return false; }
    if (!form.items.length) { error.value = 'Add at least one item.'; return false; }
    if (form.items.some((item) => number(item.quantity) <= 0)) { error.value = 'Every item needs a quantity.'; return false; }
    if (form.valid_until && form.valid_until < form.quotation_date) { error.value = 'Valid till date is before the proforma date.'; return false; }
    return true;
};

const buildPayload = () => ({
    ...form,
    branch_id: form.branch_id || null,
    valid_until: form.valid_until || null,
    tax_type: form.tax_type || null,
    discount_type: number(form.discount_value) > 0 ? form.discount_type : null,
    discount_value: form.discount_value || 0,
    shipping_amount: form.shipping_amount || 0,
    status: record.status === 'accepted' ? 'accepted' : 'sent',
    items: form.items.map((item) => ({
        product_id: item.product_id, variant_id: item.variant_id || null, batch_id: item.batch_id || null, unit_id: item.unit_id || null,
        description: item.description || null, quantity: item.quantity, unit_price: item.unit_price || 0,
        discount_type: number(item.discount_value) > 0 ? item.discount_type : null, discount_value: item.discount_value || 0,
        gst_rate: item.gst_rate || 0, cess_rate: item.cess_rate || 0, tax_inclusive: Boolean(item.tax_inclusive),
    })),
});

const previewing = ref(false);
const preview = async () => {
    if (previewing.value || saving.value || !checkForm()) return;
    previewing.value = true;
    const tab = window.open('', '_blank');
    try {
        const base = '/app/sales/proforma/preview';
        const { data } = await axios.post(isNew ? base : `${base}/${record.id}`, buildPayload(), { responseType: 'text', transformResponse: (r) => r });
        const url = URL.createObjectURL(new Blob([data], { type: 'text/html' }));
        if (tab) tab.location.href = url; else window.location.href = url;
        setTimeout(() => URL.revokeObjectURL(url), 120000);
    } catch (e) {
        tab?.close();
        error.value = firstError(e, 'Could not make the preview. Please check the form.');
    } finally {
        previewing.value = false;
    }
};

const save = async (printAfter = false) => {
    if (saving.value) return;
    if (!checkForm()) return;
    saving.value = true;
    const tab = printAfter ? window.open('', '_blank') : null;
    try {
        const payload = buildPayload();
        const { data } = isNew
            ? await axios.post('/app/sales/proforma', payload)
            : await axios.put(`/app/sales/proforma/${record.id}`, payload);
        if (tab) tab.location.href = `${window.location.pathname.split('/sales')[0]}/sales/proforma/${data.proforma.id}/print`;
        emit('saved', { message: data.message, isNew });
    } catch (e) {
        tab?.close();
        error.value = firstError(e, 'Could not save. Please try again.');
    } finally {
        saving.value = false;
    }
};

onMounted(() => {
    if (!form.branch_id) form.branch_id = props.references.branches?.[0]?.id || '';
    panel.value?.querySelector('input[type="search"]')?.focus();
});
</script>

<template>
    <div class="pf-backdrop">
        <section ref="panel" class="pf-panel" role="dialog" aria-modal="true" :aria-label="isNew ? 'New proforma invoice' : 'Edit proforma invoice'" @input="dirty = true">
            <div class="pf-head">
                <div><span>PROFORMA INVOICE</span><h2>{{ isNew ? 'New Proforma Invoice' : record.number }}</h2></div>
                <button type="button" @click="close">Close</button>
            </div>

            <div class="pf-block">
                <h3>Customer</h3>
                <div v-if="customer" class="pf-chosen">
                    <div><strong>{{ customer.customer_name }}</strong><small>{{ [customer.mobile, customer.gstin].filter(Boolean).join(' · ') }}</small></div>
                    <button type="button" @click="changeCustomer">Change</button>
                </div>
                <template v-else>
                    <div class="pf-search">
                        <input v-model="customerTerm" type="search" placeholder="Type customer name or mobile" aria-label="Search customer" autocomplete="off" @input="searchCustomers" />
                        <button type="button" class="secondary" @click="startAdding">+ New customer</button>
                        <div v-if="customerResults.length" class="pf-results">
                            <button v-for="c in customerResults" :key="c.id" type="button" @click="chooseCustomer(c)">{{ c.customer_name }} <small>{{ c.mobile }}</small></button>
                        </div>
                    </div>
                    <div v-if="adding.open" class="pf-add">
                        <label>Name *<input v-model="adding.customer_name" /></label>
                        <label>Mobile *<input v-model="adding.mobile" inputmode="tel" /></label>
                        <label>GST Type<select v-model="adding.gst_type"><option v-for="type in gstTypes" :key="type.value" :value="type.value">{{ type.label }}</option></select></label>
                        <label>GSTIN<input v-model="adding.gstin" maxlength="15" /></label>
                        <button type="button" class="primary" :disabled="adding.saving" @click="saveCustomer">{{ adding.saving ? 'Adding…' : 'Add customer' }}</button>
                    </div>
                </template>
                <div class="pf-grid">
                    <label>Date<input v-model="form.quotation_date" type="date" /></label>
                    <label>Valid till<input v-model="form.valid_until" type="date" /></label>
                    <label v-if="references.branches?.length > 1">Branch<select v-model="form.branch_id"><option v-for="b in references.branches" :key="b.id" :value="b.id">{{ b.name }}</option></select></label>
                    <label>GST type<select v-model="form.tax_type"><option value="">By customer’s state</option><option value="intrastate">Same state (CGST + SGST)</option><option value="interstate">Other state (IGST)</option></select></label>
                </div>
            </div>

            <div class="pf-block">
                <h3>Items</h3>
                <article v-for="(item, index) in form.items" :key="item.key" class="pf-item">
                    <div class="pf-item-head">
                        <strong>{{ index + 1 }}. {{ item.product }}</strong>
                        <b>₹{{ money(line(item).total) }}</b>
                        <button type="button" class="danger" :aria-label="`Remove ${item.product}`" @click="remove(index)">×</button>
                    </div>
                    <label class="pf-detail">Item detail (size, packing) — printed under the item name
                        <input v-model="item.description" maxlength="1000" placeholder="Example: 8MM × 50 PC × 100 PKT = 1 carton" />
                    </label>
                    <div v-if="item.sale_packs?.length || smallUnit(item.unit)" class="pf-packs">
                        <button v-for="pack in (item.sale_packs || []).filter((option) => !isFixedPack(option))" :key="pack.quantity" type="button" :class="{ active: number(item.quantity) === number(pack.quantity) }" @click="setPack(item, number(pack.quantity))">{{ packName(pack, item.unit) }}</button>
                        <label v-if="smallUnit(item.unit)">Or in {{ smallUnit(item.unit).small }}<input type="number" min="0" step="any" @input.stop @change="customSmall(item, $event)" @keydown.enter.prevent="customSmall(item, $event)" /></label>
                    </div>
                    <div class="pf-numbers">
                        <label>Qty ({{ item.unit }})<input v-model="item.quantity" data-qty type="number" min="0" step="any" @input="applyPackRate(item, 'unit_price')" /></label>
                        <label>Rate<input v-model="item.unit_price" type="number" min="0" step="any" @input="item.rate_auto = false" /></label>
                        <label>Rate is<select v-model="item.tax_inclusive"><option :value="false">Without tax</option><option :value="true">With tax</option></select></label>
                        <label>Discount<span class="pf-pair"><input v-model="item.discount_value" type="number" min="0" step="any" aria-label="Item discount" /><select v-model="item.discount_type" aria-label="Item discount type"><option value="percentage">%</option><option value="amount">Rs</option></select></span></label>
                        <label>GST %<input v-model="item.gst_rate" type="number" min="0" max="100" step="any" /></label>
                    </div>
                </article>

                <div class="pf-search">
                    <div class="pf-product-search-row">
                        <input ref="productInput" v-model="productTerm" type="search" placeholder="Scan barcode or search product" aria-label="Add item" autocomplete="off" @input.stop="searchProducts" @keydown.enter.prevent="scanProduct" />
                        <button type="button" class="secondary" @click="cameraOpen = true">Scan with camera</button>
                    </div>
                    <div v-if="productResults.length" class="pf-results">
                        <button v-for="p in productResults" :key="`${p.id}-${p.product_variant_id || 0}`" type="button" @click="addProduct(p)">{{ p.name }} <small>Stock {{ p.available_stock ?? '-' }} · ₹{{ money(p.selling_rate) }}</small></button>
                    </div>
                    <p v-else-if="searched" class="pf-none">No product found. Add it in Product Master first.</p>
                </div>
                <CameraScanner v-if="cameraOpen" :on-code="scanProduct" @close="cameraOpen = false" />
            </div>

            <div class="pf-bottom">
                <div class="pf-extra">
                    <div class="pf-grid two">
                        <label>Bill discount<span class="pf-pair"><input v-model="form.discount_value" type="number" min="0" step="any" aria-label="Bill discount" /><select v-model="form.discount_type" aria-label="Bill discount type"><option value="amount">Rs</option><option value="percentage">%</option></select></span></label>
                        <label>Shipping / transport<input v-model="form.shipping_amount" type="number" min="0" step="any" /></label>
                    </div>
                    <label>Note for the customer<textarea v-model="form.notes" rows="2" placeholder="Delivery time, advance required…"></textarea></label>
                    <label>Terms (leave empty to print your usual invoice terms)<textarea v-model="form.terms_conditions" rows="2"></textarea></label>
                </div>
                <dl class="pf-total">
                    <template v-if="totals.discount"><dt>Bill discount</dt><dd>- {{ money(totals.discount) }}</dd></template>
                    <dt>Taxable</dt><dd>{{ money(totals.taxable) }}</dd>
                    <dt>GST</dt><dd>{{ money(totals.tax) }}</dd>
                    <template v-if="number(form.shipping_amount)"><dt>Shipping</dt><dd>{{ money(form.shipping_amount) }}</dd></template>
                    <dt>Round off</dt><dd>{{ money(totals.roundOff) }}</dd>
                    <dt class="grand">Total</dt><dd class="grand">₹{{ money(totals.grand) }}</dd>
                </dl>
            </div>

            <p class="pf-hint">A proforma does not change stock or accounts.</p>
            <p v-if="error" class="pf-error" role="alert">{{ error }}</p>
            <div class="pf-foot">
                <button type="button" class="secondary" :disabled="saving || previewing" @click="preview">{{ previewing ? 'Opening…' : 'Preview' }}</button>
                <button type="button" :disabled="saving" @click="save(true)">Save &amp; Print</button>
                <button type="button" class="primary" :disabled="saving" @click="save(false)">{{ saving ? 'Saving…' : 'Save' }}</button>
            </div>
        </section>
    </div>
</template>

<style scoped>
.pf-backdrop{position:fixed;z-index:1000;inset:0;display:flex;justify-content:flex-end;background:rgba(15,23,42,.42)}
.pf-panel{width:min(980px,100%);height:100%;overflow:auto;padding:18px;background:#fff;box-shadow:-24px 0 70px rgba(15,23,42,.2)}
.pf-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:14px}
.pf-head span{color:#2457d6;font-size:10px;font-weight:800;letter-spacing:1.2px}
.pf-head h2{margin:2px 0 0;color:#142139;font-size:20px}
input,select,textarea,button{min-height:38px;padding:7px 10px;color:#344159;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font-size:13px;font-family:inherit}
button{font-weight:750;cursor:pointer}
button:disabled{opacity:.55;cursor:not-allowed}
.primary{color:#fff;background:#2457d6;border-color:#2457d6}
.secondary{color:#2457d6;background:#edf4ff;border-color:#cfe0ff}
.danger{color:#d23f49;background:#fff3f4;border-color:#ffd6da}
label{display:grid;gap:5px;min-width:0;align-content:start;color:#667085;font-size:11px;font-weight:800}
label input,label select,label textarea{width:100%;min-width:0}
h3{margin:0 0 10px;color:#142139;font-size:14px}
small{color:#758197;font-size:11px;font-weight:500}
.pf-block{margin-bottom:14px;padding:14px;border:1px solid #e3e9f2;border-radius:12px}
.pf-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;margin-top:12px}
.pf-grid.two{margin-top:0}
.pf-chosen{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:10px 12px;background:#f8fafc;border:1px solid #e3e9f2;border-radius:10px}
.pf-chosen strong{display:block;color:#142139}
.pf-search{position:relative;display:flex;flex-wrap:wrap;gap:8px}
.pf-product-search-row{display:flex;flex:1 0 100%;gap:8px}.pf-product-search-row input{flex:1;min-width:0}.pf-product-search-row button{white-space:nowrap}
.pf-search input{flex:1;min-width:200px;min-height:44px}
.pf-results{position:absolute;z-index:5;top:calc(100% + 4px);left:0;right:0;display:grid;max-height:240px;overflow:auto;background:#fff;border:1px solid #dce4ef;border-radius:8px;box-shadow:0 12px 30px rgba(15,34,66,.12)}
.pf-results button{border:0;border-bottom:1px solid #eef2f6;border-radius:0;text-align:left}
.pf-none{width:100%;margin:0;color:#92400e;font-size:12px}
.pf-add{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;align-items:end;margin-top:10px;padding:12px;background:#f8fafc;border:1px solid #e3e9f2;border-radius:10px}
.pf-item{margin-bottom:10px;padding:12px;background:#f8fafc;border:1px solid #e3e9f2;border-radius:10px}
.pf-item-head{display:grid;grid-template-columns:minmax(0,1fr) auto auto;gap:12px;align-items:center;margin-bottom:8px;color:#142139;font-size:13px}
.pf-detail{margin-bottom:8px}
.pf-numbers{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:8px}
.pf-packs{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:8px}
.pf-packs button{min-height:34px;font-size:12px}
.pf-packs button.active{color:#1d4ed8;background:#eff6ff;border-color:#2457d6}
.pf-packs label{display:flex;align-items:center;gap:6px}
.pf-packs input{width:96px;min-height:34px}
.pf-pair{display:grid;grid-template-columns:minmax(0,1fr) 70px;gap:6px}
.pf-bottom{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(240px,.8fr);gap:16px;align-items:start}
.pf-extra{display:grid;gap:10px}
.pf-total{display:grid;grid-template-columns:1fr auto;gap:7px 16px;margin:0;padding:14px 16px;background:#f8fafc;border:1px solid #e3e9f2;border-radius:10px;font-size:13px}
.pf-total dd{margin:0;text-align:right;font-weight:700}
.pf-total .grand{padding-top:6px;border-top:1px solid #dfe6ef;color:#142139;font-size:17px;font-weight:800}
.pf-hint{margin:12px 0 0;color:#758197;font-size:12px}
.pf-error{margin:12px 0 0;padding:10px 12px;color:#96333a;background:#fff3f4;border:1px solid #ffd4d8;border-radius:8px;font-size:13px}
.pf-foot{position:sticky;bottom:-18px;display:flex;justify-content:flex-end;gap:10px;margin:14px -18px -18px;padding:12px 18px;background:#fff;border-top:1px solid #edf1f5}
.pf-foot button{min-width:130px;min-height:42px}
@media(max-width:700px){.pf-bottom{grid-template-columns:minmax(0,1fr)}.pf-numbers{grid-template-columns:repeat(2,minmax(0,1fr))}
.pf-panel{padding:12px}.pf-grid{grid-template-columns:repeat(2,minmax(0,1fr))}
.pf-product-search-row{flex-wrap:wrap}.pf-product-search-row input{flex:1 1 100%}.pf-product-search-row button{flex:1 1 100%}
.pf-foot{margin:14px -12px -12px;padding:10px 12px;gap:8px}.pf-foot button{flex:1 1 0;min-width:0;padding:6px 4px}}
</style>
