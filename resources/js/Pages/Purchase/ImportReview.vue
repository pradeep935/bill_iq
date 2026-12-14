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
</script>
<template>
    <main>
        <div class="bill-layout">
            <aside class="card original">
                <h3>Original · {{ source.name }}</h3>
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
                        {{ i + 1 }}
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
                    :class="
                        pageData.confidence == null || pageData.confidence < opts.confidence || pageData.failed
                            ? 'warn'
                            : 'ok'
                    "
                >
                    {{ pageData.failed ? 'Page failed · ' : '' }}Confidence
                    {{ pageData.confidence == null ? 'unavailable' : pageData.confidence + '%' }} · Verify against
                    original
                </p>
                <pre v-if="pageData.raw">{{ pageData.raw }}</pre>
                <p v-if="bill.failure" class="warn">{{ bill.failure }}</p>
                <section v-if="!bill.review && !status && bill.attempt < 5 && !bill.voucher_id">
                    <small>Reprocessing replaces unsaved edits.</small>
                    <button v-if="can('retry')" :disabled="busy" @click="act('local')">
                        Retry local extraction
                    </button>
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
                <div v-if="bill.voucher_id" class="ok">Submitted · Purchase #{{ bill.voucher_id }}</div>
                <div v-if="bill.extraction?.fields?.conflict" class="warn">
                    Conflicting details found. Upload independent bills separately.
                    <label
                        ><input type="checkbox" v-model="form.confirm_single" :disabled="!!bill.voucher_id" />I
                        verified that every page belongs to one invoice.</label
                    >
                </div>
                <fieldset :disabled="!!bill.voucher_id || busy" class="card">
                    <h3>Supplier and invoice</h3>
                    <div class="fields">
                        <label
                            >Supplier<select v-model="form.supplier_id" :disabled="form.create_supplier">
                                <option :value="null">Select existing</option>
                                <option v-for="s in references.suppliers" :key="s.id" :value="s.id">
                                    {{ s.supplier_name }} {{ s.gstin }}
                                </option>
                            </select></label
                        >
                        <label v-if="can('supplier')"
                            ><input
                                type="checkbox"
                                v-model="form.create_supplier"
                                @change="form.supplier_id = null"
                            />Create supplier on submit</label
                        >
                        <label v-for="(title, key) in headers" :key="key"
                            >{{ title
                            }}<input
                                v-model.trim="form[key]"
                                @input="
                                    ['supplier_name', 'gstin', 'mobile'].includes(key) && (form.supplier_id = null)
                                "
                        /></label>
                        <label>Invoice date<input type="date" v-model="form.invoice_date" /></label>
                        <label
                            >Payment<select v-model="form.purchase_type">
                                <option value="credit">Credit</option>
                                <option value="cash">Cash</option>
                            </select></label
                        >
                        <label
                            >Tax type<select v-model="form.tax_type">
                                <option>intrastate</option>
                                <option>interstate</option>
                                <option>exempt</option>
                            </select></label
                        >
                        <label
                            >Branch<select v-model="form.branch_id" @change="form.warehouse_id = null">
                                <option v-for="b in references.branches" :key="b.id" :value="b.id">
                                    {{ b.name }}
                                </option>
                            </select></label
                        >
                        <label
                            >Warehouse<select v-model="form.warehouse_id">
                                <option
                                    v-for="w in references.warehouses?.filter(
                                        (w) => w.branch_id == form.branch_id,
                                    )"
                                    :key="w.id"
                                    :value="w.id"
                                >
                                    {{ w.name }}
                                </option>
                            </select></label
                        >
                    </div>
                    <small v-if="form.create_supplier"
                        >Enter supplier name, mobile number and city. Existing supplier records stay
                        unchanged.</small
                    >
                    <div v-if="!form.supplier_id && !form.create_supplier" class="flow">
                        <button v-for="s in matches.suppliers" :key="s.id" @click="form.supplier_id = s.id">
                            {{ s.supplier_name }}
                        </button>
                    </div>
                    <div v-if="same.length || duplicate" class="warn">
                        <strong>Possible duplicate</strong>
                        <p v-for="s in same" :key="s.id">
                            Same files · #{{ s.id }} · {{ s.invoice_number }} · ₹{{ s.amount }} · {{ s.status }}
                        </p>
                        <p v-for="s in matches.duplicates" :key="s.id">
                            {{ s.voucher_number }} · {{ s.supplier_invoice_number }} ·
                            {{ s.supplier_invoice_date?.slice(0, 10) }} · ₹{{ s.grand_total }}
                        </p>
                        <label v-if="duplicate"
                            >To post another bill, explain why after verification<input
                                v-model="form.duplicate_reason"
                        /></label>
                    </div>
                </fieldset>
                <fieldset
                    class="card"
                    v-for="(row, i) in form.items"
                    :key="i"
                    :disabled="!!bill.voucher_id || busy"
                >
                    <div class="flow">
                        <h3>{{ i + 1 }} · {{ row.name || 'Invoice item' }}</h3>
                        <button @click="form.items.splice(i, 1)">Remove</button>
                        <small v-if="row.ditto">Repeated description · verify</small>
                    </div>
                    <div class="fields">
                        <label v-for="(title, key) in lineLabels" :key="key"
                            >{{ title }}
                            <input
                                v-model="row[key]"
                                :type="numbers.includes(key) ? 'number' : 'text'"
                                step="any"
                                @input="['name', 'unit', 'packing'].includes(key) && clearMapping(row)"
                            />
                        </label>
                        <label><input type="checkbox" v-model="row.tax_inclusive" />Rate includes GST</label>
                        <label>Batch number<input v-model="row.batch_number" /></label>
                        <label>Expiry date<input type="date" v-model="row.expiry_date" /></label>
                    </div>
                    <div class="fields">
                        <label v-if="!row.create_product"
                            >Product match
                            <select
                                v-model="row.product_id"
                                @change="resetConversion(row)"
                            >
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
                        <label v-if="can('product')"
                            ><input type="checkbox" v-model="row.create_product" @change="clearMapping(row)" />New
                            product</label
                        >
                        <label
                            >Stock units per invoice unit<input
                                type="number"
                                step="any"
                                v-model="row.factor"
                                :readonly="!row.create_product && matches.items[i]?.factor != null"
                        /></label>
                    </div>
                    <small v-if="matches.items[i]?.learned"
                        >Approved supplier mapping found · Prior factor
                        {{ matches.items[i]?.previous_factor }}</small
                    >
                    <p
                        v-if="
                            matches.items[i]?.conflict ||
                            (row.create_product && matches.items[i]?.suggestions.length)
                        "
                        class="warn"
                    >
                        Check for a conflicting mapping or existing product before creating a new one.
                    </p>
                    <p v-if="!row.product_id && !row.create_product && !bill.voucher_id" class="warn">
                        {{
                            matches.items[i]?.new
                                ? 'New product candidate. Confirm its details below.'
                                : 'Choose a match or edit the description to search.'
                        }}
                    </p>
                    <div v-if="row.create_product" class="fields">
                        <label>SKU required<input v-model="row.new_product.sku" /></label>
                        <label>Stock unit required<input v-model="row.new_product.unit" /></label>
                        <label
                            >Selling price required<input type="number" v-model="row.new_product.selling_price"
                        /></label>
                        <label
                            >Taxability<select v-model="row.new_product.taxability">
                                <option>taxable</option>
                                <option>exempt</option>
                                <option>nil_rated</option>
                                <option>non_gst</option>
                            </select></label
                        >
                        <label><input type="checkbox" v-model="row.confirm_new" />Confirm new stock product</label>
                    </div>
                    <label v-if="!matches.items[i]?.factor && !bill.voucher_id" class="warn"
                        ><input type="checkbox" v-model="row.confirm_factor" />No verified pack match. I checked
                        this conversion.</label
                    >
                    <p v-if="row.factor && row.quantity">
                        {{ row.quantity }} {{ row.unit }} → {{ Number((row.quantity * row.factor).toFixed(3)) }}
                        {{ row.create_product ? row.new_product.unit : matches.items[i]?.unit || row.stock_unit }} · ₹{{ money(rate(row)) }} per stock
                        unit · Line total ₹{{ money(totals?.items[i]?.line_total) }}
                    </p>
                    <p
                        v-if="matches.items[i]?.previous != null && rate(row) != null"
                        :class="{ warn: Math.abs(pct(row, i)) >= opts.rate_change }"
                    >
                        Previous ₹{{ money(matches.items[i].previous) }} · Difference ₹{{
                            money(diff(row, i))
                        }}
                        ({{ money(pct(row, i)) }}%)
                    </p>
                    <div class="flow" v-if="can('settings')">
                        <label
                            ><input type="checkbox" v-model="row.learn" />Learn this supplier mapping on
                            approval</label
                        >
                        <label v-if="row.learn && matches.items[i]?.learned"
                            ><input type="checkbox" v-model="row.replace_alias" />Replace previous mapping</label
                        >
                    </div>
                </fieldset>
                <fieldset class="card" :disabled="!!bill.voucher_id || busy">
                    <button @click="form.items.push(item())">+ Add item</button>
                    <label
                        >Conversion evidence for manually confirmed units<input
                            v-model="form.conversion_note"
                            placeholder="Pack label or verified supplier specification"
                    /></label>
                    <h3>Compare invoice amounts</h3>
                    <small
                        >Enter printed values, including zero where applicable. Discounts are amounts in
                        rupees.</small
                    >
                    <div class="fields">
                        <label v-for="(label, key) in labels" :key="key" :class="wrong(key) ? 'warn' : 'ok'"
                            >{{ label }} ₹
                            <input type="number" step="0.01" v-model="form[key]" />
                            <small>Calculated ₹{{ money(totals?.[key]) }}</small>
                        </label>
                    </div>
                    <label v-if="!bill.voucher_id"
                        ><input type="checkbox" v-model="form.reviewed" />I verified every page, product, pack
                        conversion and total. Post this invoice and update stock.</label
                    >
                </fieldset>
                <div class="sticky-actions" v-if="!bill.voucher_id">
                    <div v-if="error" class="warn" role="alert">{{ error }}</div>
                    <div v-if="status" class="ok">{{ status }}</div>
                    <div class="flow">
                        <button :disabled="busy" @click="emit('back')">Cancel</button>
                        <button :disabled="busy" @click="act('draft')">Save review</button>
                        <button
                            v-if="can('submit')"
                            class="main"
                            :disabled="busy || !form.reviewed || mismatch || (duplicate && !form.duplicate_reason)"
                            @click="act('submit')"
                        >
                            {{ busy ? 'Working…' : 'Submit purchase' }}
                        </button>
                        <small v-if="mismatch">Complete the tax type and match all totals.</small>
                    </div>
                </div>
            </div>
        </div>
    </main>
</template>
