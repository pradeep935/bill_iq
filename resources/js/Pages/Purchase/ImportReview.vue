<script setup>
import axios from 'axios'
import { computed, onUnmounted, ref, watch } from 'vue'
import PurchaseApi from './PurchaseApi'
const props = defineProps({ record: Object, info: Object, references: Object })
const emit = defineEmits(['back', 'submitted'])
const { bill, files, same } = props.record
const path = '/app/purchase/imports/' + bill.id
const can = (key) => props.info.permissions.includes(key)
const opts = props.info.options
const pages = files.flatMap((file, i) =>
    Array.from({ length: file.pages }, (_, j) => ({
        ...file,
        number: j + 1,
        url: (axios.defaults.baseURL || '') + path + '/files/' + i,
        image: ['jpg', 'jpeg', 'png', 'webp'].includes(file.ext),
    })),
)
const current = ref(0),
    source = computed(() => pages[current.value])
const pageData = computed(() => bill.extraction?.pages?.[current.value] || {})
const fields = bill.review || bill.extraction?.fields || {}
const suggested = bill.review ? {} : bill.extraction?.suggested || {}
function item(raw = {}, index) {
    return { ...suggested.items?.[index], ...raw, new_product: raw.new_product || {}, name: raw.name || '' }
}
const form = ref({ supplier_id:suggested.supplier_id, ...fields, reviewed: false, items: fields.items?.length ? fields.items.map(item) : [item()] })
watch(() => JSON.stringify({ ...form.value, reviewed: undefined }), () => {
    form.value.reviewed = false
})
const matches = ref({ items: [], suppliers: [], duplicates: [] }),
    totals = ref(null),
    error = ref(''),
    status = ref(''),
    busy = ref(false)
const money = (n) => (n == null || n === '' ? '—' : Number(n).toFixed(2))
const labels = {
    taxable_amount: 'Taxable',
    cgst_amount: 'CGST',
    sgst_amount: 'SGST',
    igst_amount: 'IGST',
    round_off: 'Round-off',
    grand_total: 'Grand total',
}
const headers = {
    supplier_name: 'Supplier name',
    gstin: 'GSTIN',
    mobile: 'Mobile',
    billing_address: 'Address',
    city: 'City',
    invoice_number: 'Invoice number',
}
const lineLabels = {
    name: 'Description',
    hsn_code: 'HSN',
    packing: 'Pack size',
    unit: 'Invoice unit',
    quantity: 'Invoice quantity',
    rate: 'Invoice rate',
    discount_value: 'Discount ₹',
    gst_rate: 'GST %',
    line_total: 'Line total (incl. tax)',
}
const numbers = ['quantity', 'rate', 'discount_value', 'gst_rate', 'line_total']
const wrong = (key) =>
    !totals.value ||
    form.value[key] == null ||
    form.value[key] === '' ||
    Math.abs(form.value[key] - totals.value[key]) >= 0.005
const mismatch = computed(() => Object.keys(labels).some(wrong))
const mode = ref('normal'),
    selected = ref([]),
    approve = ref(false)
const estimate = computed(() => selected.value.length * props.info.pricing[mode.value])
const available = computed(() => (props.info.wallet ? props.info.wallet.balance - props.info.wallet.reserved : 0))
const duplicate = computed(() => same.some((s) => s.voucher_id) || matches.value.duplicates.length)
const eligible = (i) =>
    !['xls', 'xlsx', 'csv'].includes(pages[i].ext) && !bill.extraction?.pages?.[i]?.charged_attempt
const describe = (e) =>
    Object.values(e.response?.data?.errors || {})
        .flat()
        .join(' ') ||
    e.response?.data?.message ||
    'Could not complete the request.'
const rate = (row) => (row.factor && row.rate !== '' && row.rate != null ? row.rate / row.factor : null)
const diff = (row, i) => rate(row) - Number(matches.value.items[i]?.previous)
const pct = (row, i) =>
    matches.value.items[i]?.previous > 0 ? (diff(row, i) * 100) / matches.value.items[i].previous : null
let matchId = 0,
    matchTimer,
    totalId = 0,
    totalTimer
async function match() {
    const seq = ++matchId
    try {
        const { data } = await axios.post(path + '/preview', form.value)
        if (seq !== matchId) return
        matches.value = data
        if (!form.value.create_supplier && !form.value.supplier_id && data.supplier_id)
            form.value.supplier_id = data.supplier_id
        data.items.forEach((m, i) => {
            const row = form.value.items[i]
            if (!row) return
            if (!row.create_product && !row.product_id && m.product_id) row.product_id = m.product_id
            if (!row.create_product && m.factor != null) row.factor = m.factor
            if (!row.product_variant_id && m.variant) row.product_variant_id = m.variant
            if (m.new && row.name && row.create_product == null && can('product')) {
                row.create_product = true
                row.confirm_new = false
            }
        })
    } catch (e) {
        if (seq === matchId) error.value = describe(e)
    }
}
function clearMapping(row) {
    row.product_id = null
    resetConversion(row)
    row.confirm_new = false
}
function resetConversion(row) {
    row.product_variant_id = null
    row.factor = null
    row.confirm_factor = false
}
watch(() => form.value.supplier_id, (next, prior) => {
    if (prior && next !== prior) {
        form.value.items.forEach((row,i) => {
            if (matches.value.items[i]?.learned) clearMapping(row)
        })
    }
})
watch(
    () =>
        JSON.stringify([
            form.value.supplier_name,
            form.value.supplier_id,
            form.value.gstin,
            form.value.mobile,
            form.value.invoice_number,
            form.value.invoice_date,
            form.value.grand_total,
            form.value.items.map((r) => [
                r.name,
                r.unit,
                r.packing,
                r.product_id,
                r.product_variant_id,
                r.create_product,
            ]),
        ]),
    () => {
        clearTimeout(matchTimer)
        matchId++
        if (!bill.voucher_id) matchTimer = setTimeout(match, 300)
    },
    { immediate: true },
)
watch(
    () => JSON.stringify([form.value.tax_type, form.value.items]),
    () => {
        clearTimeout(totalTimer)
        const seq = ++totalId
        totals.value = null
        if (!form.value.tax_type || !form.value.items.length) return
        totalTimer = setTimeout(async () => {
            const items = form.value.items.map((r) => ({
                quantity: Number(r.quantity || 0),
                purchase_rate: Number(r.rate || 0),
                gst_rate: Number(r.gst_rate || 0),
                discount_type: 'amount',
                discount_value: Number(r.discount_value || 0),
                tax_inclusive: !!r.tax_inclusive,
            }))
            try {
                const result = await PurchaseApi.previewTotals({ tax_type: form.value.tax_type, items })
                if (seq === totalId) totals.value = result
            } catch (e) {
                if (seq === totalId) error.value = describe(e)
            }
        }, 250)
    },
    { immediate: true },
)
watch([mode, selected], () => (approve.value = false), { deep: true })
onUnmounted(() => {
    clearTimeout(matchTimer)
    clearTimeout(totalTimer)
    matchId++
    totalId++
})
async function act(action) {
    if (busy.value) return
    busy.value = true
    error.value = status.value = ''
    try {
        if (action === 'local' || action === 'cloud') {
            const paid = action === 'cloud'
            await axios.post(path + '/retry', {
                attempt: bill.attempt,
                mode: paid ? mode.value : 'local',
                pages: selected.value,
                approved: approve.value,
                estimate: estimate.value,
            })
            emit('back', 'Processing queued. Check progress in history.')
        } else if (action === 'draft') {
            await axios.post(path + '/preview', { ...form.value, draft: true })
            status.value = 'Draft saved. No stock changes.'
        } else {
            const { data } = await axios.post(path + '/submit', form.value)
            emit('submitted', data.voucher_id)
        }
    } catch (e) {
        error.value = describe(e)
    } finally {
        busy.value = false
    }
}

// Sensible starting values so the person only has to check, not fill in.
if (!form.value.purchase_type) form.value.purchase_type = 'credit'
if (!form.value.tax_type) {
    if (Number(form.value.igst_amount) > 0) form.value.tax_type = 'interstate'
    else if (Number(form.value.cgst_amount) > 0 || Number(form.value.sgst_amount) > 0) form.value.tax_type = 'intrastate'
}
const warehousesOf = computed(() => (props.references.warehouses || []).filter((w) => w.branch_id == form.value.branch_id))
if (!form.value.branch_id && props.references.branches?.length) form.value.branch_id = props.references.branches[0].id
if (!form.value.warehouse_id && warehousesOf.value.length) form.value.warehouse_id = warehousesOf.value[0].id
watch(warehousesOf, (list) => {
    if (list.length && !list.some((w) => w.id == form.value.warehouse_id)) form.value.warehouse_id = list[0].id
})
function useCalculated() {
    Object.keys(labels).forEach((key) => (form.value[key] = totals.value?.[key] ?? form.value[key]))
}
const needsNote = computed(() => form.value.items.some((r) => r.confirm_factor))
const wrongKeys = computed(() => Object.keys(labels).filter(wrong).map((key) => labels[key]))
// Plain list of what still needs attention. It only explains; the buttons keep their own rules.
const issues = computed(() => {
    if (bill.voucher_id) return []
    const list = []
    const f = form.value
    if (!f.supplier_id && !f.create_supplier) list.push('Choose the supplier, or tick "New supplier"')
    if (!f.invoice_number) list.push('Enter the invoice number')
    if (!f.tax_type) list.push('Choose the tax type')
    if (props.references.branches?.length && !f.warehouse_id) list.push('Choose the warehouse')
    f.items.forEach((row, i) => {
        const n = 'Item ' + (i + 1) + ': '
        if (!row.product_id && !row.create_product) list.push(n + 'choose the product')
        else if (row.create_product && !row.confirm_new) list.push(n + 'confirm the new product')
        else if (!matches.value.items[i]?.factor && !row.confirm_factor && !row.create_product) list.push(n + 'check the pack conversion')
    })
    if (needsNote.value && !f.conversion_note) list.push('Write a short note about the unit conversion (below the items)')
    if (f.tax_type && mismatch.value) list.push('Invoice totals must match: ' + wrongKeys.value.join(', '))
    if (duplicate.value && !f.duplicate_reason) list.push('Write why this bill is not a duplicate')
    if (!f.reviewed) list.push('Tick the final check box')
    return list
})
const itemState = (row, i) =>
    row.create_product ? 'New product' : row.product_id ? 'Matched' : 'Choose a product'
</script>
<template>
    <main>
        <div class="bill-layout">
            <aside class="card original">
                <h3>Original invoice</h3>
                <div class="flow">
                    <button
                        v-for="(page, i) in pages"
                        :key="i"
                        :class="{ main: current === i }"
                        @click="current = i"
                    >
                        <img
                            v-if="page.image"
                            :src="page.url"
                            alt=""
                            style="width: 40px; height: 46px; object-fit: contain"
                        />
                        Page {{ i + 1 }}
                    </button>
                    <a :href="source.url" target="_blank" rel="noopener">Open file</a>
                </div>
                <img v-if="source.image" :src="source.url" alt="Invoice" />
                <iframe
                    v-if="source.ext === 'pdf'"
                    :key="current"
                    :src="source.url + '#page=' + source.number"
                    title="Original invoice"
                />
                <p
                    v-if="!['csv', 'xls', 'xlsx'].includes(source.ext)"
                    :class="
                        pageData.confidence == null || pageData.confidence < opts.confidence || pageData.failed
                            ? 'warn'
                            : 'ok'
                    "
                >
                    {{ pageData.failed ? 'This page could not be read. ' : '' }}Reading accuracy:
                    {{ pageData.confidence == null ? 'not known' : pageData.confidence + '%' }}. Please compare with
                    the original.
                </p>
                <details v-if="pageData.raw">
                    <summary>Text read from the file</summary>
                    <pre>{{ pageData.raw }}</pre>
                </details>
                <p v-if="bill.failure" class="warn">{{ bill.failure }}</p>
                <section v-if="!bill.review && !status && bill.attempt < 5 && !bill.voucher_id">
                    <button v-if="can('retry')" :disabled="busy" @click="act('local')">Read the file again</button>
                    <small>Reading again replaces changes you have not saved.</small>
                    <details v-if="can('cloud') && can('wallet') && info.cloud">
                        <summary>Paid OCR for unclear pages</summary>
                        <label
                            >Mode<select v-model="mode">
                                <option>normal</option>
                                <option>advanced</option>
                            </select></label
                        >
                        <label v-for="(page, i) in pages" :key="i"
                            ><input type="checkbox" v-model="selected" :value="i" :disabled="!eligible(i)" />Page
                            {{ i + 1 }}</label
                        >
                        <p>
                            {{ available }} available · Up to {{ estimate }} credits ·
                            {{ available - estimate }} remaining
                        </p>
                        <label
                            ><input type="checkbox" v-model="approve" />Send selected pages to the cloud provider
                            and reserve {{ estimate }} credits</label
                        >
                        <button
                            :disabled="busy || !approve || !estimate || estimate > available"
                            @click="act('cloud')"
                        >
                            Process selected pages
                        </button>
                    </details>
                </section>
            </aside>
            <div class="review">
                <div v-if="bill.voucher_id" class="ok">Added to purchases · Purchase #{{ bill.voucher_id }}</div>
                <div v-else class="intro">
                    <strong>Check the details below, then press “Add to purchases”.</strong>
                    <span>Stock is added only after you press it. Items marked in orange need your attention.</span>
                </div>
                <div v-if="bill.extraction?.fields?.conflict" class="warn">
                    These pages show different invoice details. Upload separate invoices separately.
                    <label
                        ><input type="checkbox" v-model="form.confirm_single" :disabled="!!bill.voucher_id" />All
                        pages belong to one invoice.</label
                    >
                </div>
                <fieldset :disabled="!!bill.voucher_id || busy" class="card">
                    <h3><span class="step">1</span>Supplier and invoice</h3>
                    <div class="fields">
                        <label class="wide"
                            >Supplier<select v-model="form.supplier_id" :disabled="form.create_supplier">
                                <option :value="null">Select supplier</option>
                                <option v-for="s in references.suppliers" :key="s.id" :value="s.id">
                                    {{ s.supplier_name }} {{ s.gstin }}
                                </option>
                            </select></label
                        >
                        <label v-if="can('supplier')" class="check"
                            ><input
                                type="checkbox"
                                v-model="form.create_supplier"
                                @change="form.supplier_id = null"
                            />New supplier: add “{{ form.supplier_name || 'this supplier' }}”</label
                        >
                        <label
                            >Invoice number<input v-model.trim="form.invoice_number"
                        /></label>
                        <label>Invoice date<input type="date" v-model="form.invoice_date" /></label>
                        <label
                            >Payment<select v-model="form.purchase_type">
                                <option value="credit">Credit (pay later)</option>
                                <option value="cash">Cash (paid now)</option>
                            </select></label
                        >
                        <label
                            >Tax type<select v-model="form.tax_type">
                                <option :value="undefined" disabled>Choose</option>
                                <option value="intrastate">Same state</option>
                                <option value="interstate">Other state</option>
                                <option value="exempt">No tax</option>
                            </select></label
                        >
                        <label v-if="(references.branches || []).length > 1"
                            >Branch<select v-model="form.branch_id" @change="form.warehouse_id = null">
                                <option v-for="b in references.branches" :key="b.id" :value="b.id">
                                    {{ b.name }}
                                </option>
                            </select></label
                        >
                        <label v-if="warehousesOf.length > 1"
                            >Warehouse<select v-model="form.warehouse_id">
                                <option v-for="w in warehousesOf" :key="w.id" :value="w.id">
                                    {{ w.name }}
                                </option>
                            </select></label
                        >
                    </div>
                    <details :open="form.create_supplier">
                        <summary>More supplier details (name, GSTIN, mobile, address)</summary>
                        <div class="fields">
                            <label v-for="(title, key) in headers" :key="key"
                                >{{ title
                                }}<input
                                    v-model.trim="form[key]"
                                    @input="
                                        ['supplier_name', 'gstin', 'mobile'].includes(key) && (form.supplier_id = null)
                                    "
                            /></label>
                        </div>
                        <small v-if="form.create_supplier"
                            >For a new supplier, enter name, mobile number and city. Existing suppliers are not
                            changed.</small
                        >
                    </details>
                    <div v-if="!form.supplier_id && !form.create_supplier && matches.suppliers.length" class="flow">
                        <small>Did you mean:</small>
                        <button v-for="s in matches.suppliers" :key="s.id" @click="form.supplier_id = s.id">
                            {{ s.supplier_name }}
                        </button>
                    </div>
                    <div v-if="same.length || duplicate" class="warn">
                        <strong>This looks like a bill you already have</strong>
                        <p v-for="s in same" :key="s.id">
                            Same file · #{{ s.id }} · {{ s.invoice_number }} · ₹{{ s.amount }} · {{ s.status }}
                        </p>
                        <p v-for="s in matches.duplicates" :key="s.id">
                            {{ s.voucher_number }} · {{ s.supplier_invoice_number }} ·
                            {{ s.supplier_invoice_date?.slice(0, 10) }} · ₹{{ s.grand_total }}
                        </p>
                        <label v-if="duplicate"
                            >To add it anyway, write the reason<input v-model="form.duplicate_reason"
                        /></label>
                    </div>
                </fieldset>
                <fieldset
                    class="card"
                    v-for="(row, i) in form.items"
                    :key="i"
                    :disabled="!!bill.voucher_id || busy"
                >
                    <div class="flow head">
                        <h3>
                            <span class="step">{{ i === 0 ? 2 : '' }}</span
                            >{{ row.name || 'Item ' + (i + 1) }}
                        </h3>
                        <span class="pill" :class="row.product_id || row.create_product ? 'good' : 'bad'">{{
                            itemState(row, i)
                        }}</span>
                        <button v-if="form.items.length > 1" class="quiet" @click="form.items.splice(i, 1)">
                            Remove item
                        </button>
                        <small v-if="row.ditto">Repeated description · please check</small>
                    </div>
                    <div class="fields">
                        <label class="wide"
                            >Item name on invoice<input
                                v-model="row.name"
                                @input="clearMapping(row)"
                        /></label>
                        <label
                            >Quantity<input type="number" step="any" v-model="row.quantity"
                        /></label>
                        <label
                            >Unit<input v-model="row.unit" @input="clearMapping(row)"
                        /></label>
                        <label>Rate ₹<input type="number" step="any" v-model="row.rate" /></label>
                        <label>GST %<input type="number" step="any" v-model="row.gst_rate" /></label>
                        <label
                            >Discount ₹<input type="number" step="any" v-model="row.discount_value"
                        /></label>
                    </div>
                    <details>
                        <summary>More item details (HSN, pack size, batch, expiry)</summary>
                        <div class="fields">
                            <label
                                >HSN<input v-model="row.hsn_code"
                            /></label>
                            <label
                                >Pack size<input v-model="row.packing" @input="clearMapping(row)"
                            /></label>
                            <label
                                >Line total (with tax)<input type="number" step="any" v-model="row.line_total"
                            /></label>
                            <label>Batch number<input v-model="row.batch_number" /></label>
                            <label>Expiry date<input type="date" v-model="row.expiry_date" /></label>
                            <label class="check"
                                ><input type="checkbox" v-model="row.tax_inclusive" />Rate already includes GST</label
                            >
                        </div>
                    </details>
                    <div class="fields match">
                        <label v-if="!row.create_product" class="wide"
                            >Product in your stock
                            <select v-model="row.product_id" @change="resetConversion(row)">
                                <option :value="null">Choose product</option>
                                <option v-for="s in matches.items[i]?.suggestions" :key="s.id" :value="s.id">
                                    {{ s.name }} · {{ s.sku }}
                                </option>
                            </select>
                        </label>
                        <label v-if="matches.items[i]?.variants.length"
                            >Variant<select v-model="row.product_variant_id">
                                <option v-for="v in matches.items[i].variants" :key="v.id" :value="v.id">
                                    {{ v.sku || v.barcode || v.id }}
                                </option>
                            </select></label
                        >
                        <label v-if="can('product')" class="check"
                            ><input type="checkbox" v-model="row.create_product" @change="clearMapping(row)" />This is
                            a new product</label
                        >
                        <label
                            >1 {{ row.unit || 'invoice unit' }} = how many stock units?<input
                                type="number"
                                step="any"
                                v-model="row.factor"
                                placeholder="e.g. 1"
                                :readonly="!row.create_product && matches.items[i]?.factor != null"
                        /></label>
                    </div>
                    <small v-if="matches.items[i]?.learned"
                        >Matched from an earlier bill of this supplier (before: {{ matches.items[i]?.previous_factor }})</small
                    >
                    <p
                        v-if="
                            matches.items[i]?.conflict ||
                            (row.create_product && matches.items[i]?.suggestions.length)
                        "
                        class="warn"
                    >
                        A similar product may already exist. Check before creating a new one.
                    </p>
                    <p v-if="!row.product_id && !row.create_product && !bill.voucher_id" class="warn">
                        {{
                            matches.items[i]?.new
                                ? 'No matching product found. Tick “This is a new product” and fill its details.'
                                : 'Choose a product from the list, or change the item name to search again.'
                        }}
                    </p>
                    <div v-if="row.create_product" class="fields">
                        <label>SKU (required)<input v-model="row.new_product.sku" /></label>
                        <label>Stock unit (required)<input v-model="row.new_product.unit" /></label>
                        <label
                            >Selling price (required)<input type="number" v-model="row.new_product.selling_price"
                        /></label>
                        <label
                            >Taxability<select v-model="row.new_product.taxability">
                                <option>taxable</option>
                                <option>exempt</option>
                                <option>nil_rated</option>
                                <option>non_gst</option>
                            </select></label
                        >
                        <label class="check"><input type="checkbox" v-model="row.confirm_new" />Yes, create this product</label>
                    </div>
                    <label v-if="!matches.items[i]?.factor && !bill.voucher_id" class="warn check"
                        ><input type="checkbox" v-model="row.confirm_factor" />I checked: 1 {{ row.unit || 'unit' }} =
                        {{ row.factor || '?' }} stock units</label
                    >
                    <p v-if="row.factor && row.quantity" class="calc">
                        {{ row.quantity }} {{ row.unit }} →
                        <b>{{ Number((row.quantity * row.factor).toFixed(3)) }}
                        {{ row.create_product ? row.new_product.unit : matches.items[i]?.unit || row.stock_unit }}</b>
                        in stock · ₹{{ money(rate(row)) }} per stock unit · Line total ₹{{
                            money(totals?.items[i]?.line_total)
                        }}
                    </p>
                    <p
                        v-if="matches.items[i]?.previous != null && rate(row) != null"
                        :class="Math.abs(pct(row, i)) >= opts.rate_change ? 'warn' : 'calc'"
                    >
                        Last rate ₹{{ money(matches.items[i].previous) }} · now {{ diff(row, i) >= 0 ? 'up' : 'down' }} ₹{{
                            money(Math.abs(diff(row, i)))
                        }}
                        ({{ money(Math.abs(pct(row, i))) }}%)
                    </p>
                    <div class="flow" v-if="can('settings')">
                        <label class="check"
                            ><input type="checkbox" v-model="row.learn" />Remember this match for next time</label
                        >
                        <label v-if="row.learn && matches.items[i]?.learned" class="check"
                            ><input type="checkbox" v-model="row.replace_alias" />Replace the old match</label
                        >
                    </div>
                </fieldset>
                <fieldset class="card" :disabled="!!bill.voucher_id || busy">
                    <button class="quiet" @click="form.items.push(item())">+ Add another item</button>
                    <label :class="{ warn: needsNote && !form.conversion_note }"
                        >Note about unit conversion{{ needsNote ? ' (needed because you confirmed a conversion)' : ' (optional)' }}<input
                            v-model="form.conversion_note"
                            placeholder="e.g. 1 box = 12 pieces, as printed on the pack label"
                    /></label>
                </fieldset>
                <fieldset class="card" :disabled="!!bill.voucher_id || busy">
                    <h3><span class="step">3</span>Invoice totals</h3>
                    <small
                        >Type the totals printed on the invoice. BillIQ calculates them from the items above, and they
                        must match.</small
                    >
                    <table class="tt">
                        <thead>
                            <tr>
                                <th></th>
                                <th>On invoice ₹</th>
                                <th>BillIQ ₹</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(label, key) in labels" :key="key" :class="totals ? (wrong(key) ? 'bad' : 'good') : ''">
                                <td>{{ label }}</td>
                                <td><input type="number" step="0.01" v-model="form[key]" /></td>
                                <td>{{ money(totals?.[key]) }}</td>
                                <td>{{ totals ? (wrong(key) ? 'Differs' : 'OK') : '' }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <div class="flow">
                        <button v-if="totals && mismatch" class="quiet" @click="useCalculated">
                            Use BillIQ’s amounts (the invoice shows the same)
                        </button>
                        <small v-if="!totals">Choose the tax type to see the calculated amounts.</small>
                    </div>
                    <label v-if="!bill.voucher_id" class="check final"
                        ><input type="checkbox" v-model="form.reviewed" />I checked the items, units and totals
                        against the original invoice. Add it to purchases and update stock.</label
                    >
                </fieldset>
                <div class="sticky-actions" v-if="!bill.voucher_id">
                    <div v-if="error" class="warn" role="alert">{{ error }}</div>
                    <div v-if="status" class="ok">{{ status }}</div>
                    <ul v-if="issues.length" class="todo">
                        <li v-for="t in issues.slice(0, 4)" :key="t">{{ t }}</li>
                        <li v-if="issues.length > 4">and {{ issues.length - 4 }} more</li>
                    </ul>
                    <div class="flow">
                        <button :disabled="busy" @click="emit('back')">Cancel</button>
                        <button :disabled="busy" @click="act('draft')">Save for later</button>
                        <button
                            v-if="can('submit')"
                            class="main"
                            :disabled="busy || !form.reviewed || mismatch || (duplicate && !form.duplicate_reason)"
                            @click="act('submit')"
                        >
                            {{ busy ? 'Working…' : 'Add to purchases' }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </main>
</template>
