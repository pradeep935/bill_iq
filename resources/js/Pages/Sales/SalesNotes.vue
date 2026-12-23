<script setup>
import axios from 'axios';
import { computed, onMounted, reactive, ref } from 'vue';
import Layout from '../Layout.vue';
import { closeSuggestions } from '../../Support/closeSuggestions.js';
import { formatDate } from '../../Support/dateFormat.js';

// Credit and debit notes for an amount against a posted invoice: no goods move. Goods coming back use Sales Returns.
const props = defineProps({ page: { type: String, default: 'sales-notes' }, title: { type: String, default: 'Credit / Debit Notes' }, role_id: { type: [Number, String], default: 3 } });

const base = '/app/sales/notes';
const now = new Date();
const today = new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
const reasons = {
    credit: ['Rate difference (billed more)', 'Discount given after sale', 'Short supply', 'Quality claim', 'Scheme / incentive'],
    debit: ['Rate difference (billed less)', 'Freight / extra charge', 'Packing charge', 'Interest on late payment'],
};
const canWrite = computed(() => Number(props.role_id) !== 3);

const form = reactive({ type: 'credit', note_date: today, reason: '', remarks: '' });
const invoice = ref(null);
const lines = ref([]);
const search = ref('');
const results = ref([]);
const saving = ref(false);
const error = ref('');
const errors = ref({});
const saved = ref(null);
const notes = ref([]);
const listSearch = ref('');
const listType = ref('');
const loading = ref(false);
let timer;
closeSuggestions('.sn-results', () => { results.value = []; });

const number = (v) => Number(v || 0);
const money = (v) => number(v).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const round2 = (v) => Math.round(number(v) * 100) / 100;
const taxFree = computed(() => invoice.value && (invoice.value.invoice_type === 'bill_of_supply' || ['exempt', 'nil_rated'].includes(invoice.value.tax_type)));
const lineTax = (line) => (taxFree.value ? 0 : round2(number(line.amount) * (number(line.gst_rate) + number(line.cess_rate)) / 100));
const totals = computed(() => {
    const taxable = round2(lines.value.reduce((sum, line) => sum + number(line.amount), 0));
    const tax = round2(lines.value.reduce((sum, line) => sum + lineTax(line), 0));
    return { taxable, tax, total: Math.round(taxable + tax) };
});

const findInvoices = () => {
    clearTimeout(timer);
    const term = search.value.trim();
    if (term.length < 2) { results.value = []; return; }
    timer = setTimeout(async () => {
        const found = (await axios.get(`${base}/invoices/search`, { params: { q: term } }).catch(() => ({ data: [] }))).data;
        if (search.value.trim() === term) results.value = found;
    }, 250);
};
const chooseInvoice = async (row) => {
    results.value = [];
    error.value = '';
    saved.value = null;
    try {
        const data = (await axios.get(`${base}/invoices/${row.id}`)).data;
        invoice.value = data;
        search.value = data.invoice_number;
        lines.value = data.lines.map((line) => ({ ...line, amount: '', description: '' }));
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not open this invoice.';
    }
};
const clearInvoice = () => { invoice.value = null; lines.value = []; search.value = ''; errors.value = {}; };
const setType = (type) => { form.type = type; form.reason = ''; errors.value = {}; error.value = ''; saved.value = null; };

const save = async () => {
    if (saving.value || !invoice.value) return;
    error.value = '';
    errors.value = {};
    const filled = lines.value.map((line, index) => ({ line, index })).filter(({ line }) => number(line.amount) > 0);
    if (!filled.length) { error.value = 'Enter the amount (without GST) on at least one line.'; return; }
    if (!form.reason.trim()) { error.value = 'Write the reason for this note.'; return; }
    saving.value = true;
    try {
        const response = await axios.post(`${base}/${form.type}`, {
            sales_voucher_id: invoice.value.id, note_date: form.note_date, reason: form.reason.trim(), remarks: form.remarks.trim() || null,
            lines: filled.map(({ line }) => ({ sales_item_id: line.sales_item_id, amount: round2(line.amount), description: line.description || null })),
        });
        saved.value = response.data.note;
        clearInvoice();
        form.reason = '';
        form.remarks = '';
        await loadNotes();
    } catch (e) {
        const found = e.response?.data?.errors || {};
        // Server line numbers count only the filled lines; point them back at the table rows.
        errors.value = Object.fromEntries(Object.entries(found).map(([key, value]) => {
            const match = key.match(/^lines\.(\d+)\./);
            return [match ? `row.${filled[Number(match[1])]?.index}` : key, value];
        }));
        error.value = Object.values(found)[0]?.[0] || e.response?.data?.message || 'Could not save the note.';
    } finally {
        saving.value = false;
    }
};

const loadNotes = async () => {
    loading.value = true;
    try {
        notes.value = (await axios.get(`${base}/list`, { params: { search: listSearch.value || undefined, type: listType.value || undefined } })).data.notes || [];
    } finally {
        loading.value = false;
    }
};
const printUrl = (note) => `${base}/${note.type}/${note.id}/print`;
const reverse = async (note) => {
    const remarks = window.prompt(`Reverse ${note.number}? Its effect on the customer's account and GST is taken back.\n\nReason:`);
    if (!remarks) return;
    try {
        if (note.type === 'debit') await axios.post(`${base}/debit/${note.id}/reverse`, { remarks });
        else await axios.post(`/app/sales/returns/${note.id}/reverse`, { remarks });
        await loadNotes();
    } catch (e) {
        alert(Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'Could not reverse this note.');
    }
};

onMounted(loadNotes);
</script>

<template>
    <Layout :page="props.page" :title="props.title">
        <template #topbar-title>
            <div class="bill-page-title"><span>SALES MANAGEMENT</span><h1>Credit / Debit Notes</h1><p>Change the amount of a posted invoice without goods coming back: rate difference, later discount, extra charge.</p></div>
        </template>
        <div class="sn-page">
            <section v-if="canWrite" class="sn-card">
                <div class="sn-type" role="radiogroup" aria-label="Note type">
                    <button type="button" role="radio" :aria-checked="form.type === 'credit'" :class="{ active: form.type === 'credit' }" @click="setType('credit')">
                        <strong>Credit Note</strong><small>Customer pays less: rate difference, discount, short supply</small>
                    </button>
                    <button type="button" role="radio" :aria-checked="form.type === 'debit'" :class="{ active: form.type === 'debit' }" @click="setType('debit')">
                        <strong>Debit Note</strong><small>Customer pays more: billed less, freight or extra charge</small>
                    </button>
                </div>
                <p class="sn-hint">Goods coming back? Use <a href="/app/sales/returns">Sales Returns</a>, which also puts them back in stock.</p>

                <div class="sn-row">
                    <label class="sn-search">Original invoice
                        <input v-model="search" type="search" autocomplete="off" placeholder="Invoice number, customer, mobile or GSTIN" :disabled="Boolean(invoice)" @input="findInvoices" />
                        <div v-if="results.length" class="sn-results">
                            <button v-for="row in results" :key="row.id" type="button" @click="chooseInvoice(row)">
                                <strong>{{ row.invoice_number }}</strong> · {{ row.customer || 'Walk-in' }} <small>{{ formatDate(row.invoice_date) }} · ₹{{ money(row.grand_total) }}</small>
                            </button>
                        </div>
                    </label>
                    <label>Note date<input v-model="form.note_date" type="date" /></label>
                    <label>Reason
                        <input v-model="form.reason" list="sn-reasons" maxlength="500" placeholder="Why this note" />
                        <datalist id="sn-reasons"><option v-for="reason in reasons[form.type]" :key="reason" :value="reason" /></datalist>
                    </label>
                </div>

                <template v-if="invoice">
                    <div class="sn-invoice">
                        <div><strong>{{ invoice.invoice_number }}</strong> · {{ formatDate(invoice.invoice_date) }}</div>
                        <div>{{ invoice.customer }}<span v-if="invoice.customer_gstin"> · GSTIN {{ invoice.customer_gstin }}</span></div>
                        <div>Total ₹{{ money(invoice.grand_total) }} · Due ₹{{ money(invoice.balance_amount) }}</div>
                        <button type="button" @click="clearInvoice">Change invoice</button>
                    </div>
                    <div class="sn-table">
                        <table>
                            <thead><tr><th>Item</th><th>HSN</th><th class="num">Billed (without GST)</th><th class="num">{{ form.type === 'credit' ? 'Can still credit' : 'Credited / debited' }}</th><th>GST</th><th class="num">Amount (without GST)</th><th v-if="form.type === 'debit'">Description on note</th><th class="num">GST amount</th></tr></thead>
                            <tbody>
                                <tr v-for="(line, index) in lines" :key="line.sales_item_id">
                                    <td>{{ line.product }}<small>{{ line.quantity }} {{ line.unit || '' }}</small></td>
                                    <td>{{ line.hsn_code || '-' }}</td>
                                    <td class="num">{{ money(line.taxable_amount) }}</td>
                                    <td class="num">{{ form.type === 'credit' ? money(line.creditable) : `${money(line.credited)} / ${money(line.debited)}` }}</td>
                                    <td>{{ taxFree ? '0' : line.gst_rate }}%</td>
                                    <td class="num">
                                        <input v-model="line.amount" type="number" min="0" step="0.01" :max="form.type === 'credit' ? line.creditable : undefined" :aria-label="`Amount for ${line.product}`" :aria-invalid="Boolean(errors[`row.${index}`])" />
                                        <em v-if="errors[`row.${index}`]">{{ errors[`row.${index}`][0] }}</em>
                                    </td>
                                    <td v-if="form.type === 'debit'"><input v-model="line.description" maxlength="255" :placeholder="line.product" :aria-label="`Description for ${line.product}`" /></td>
                                    <td class="num">{{ money(lineTax(line)) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="sn-foot">
                        <label class="sn-remarks">Remarks (optional)<input v-model="form.remarks" maxlength="2000" /></label>
                        <dl>
                            <dt>Amount</dt><dd>₹{{ money(totals.taxable) }}</dd>
                            <dt>GST</dt><dd>₹{{ money(totals.tax) }}</dd>
                            <dt class="grand">{{ form.type === 'credit' ? 'Credit total' : 'Debit total' }}</dt><dd class="grand">₹{{ money(totals.total) }}</dd>
                        </dl>
                    </div>
                    <p class="sn-muted">{{ form.type === 'credit' ? 'The credit first reduces what is still due on this invoice; anything more stays as the customer\'s credit.' : 'The customer will owe this amount more. It shows in their ledger and in GSTR-1 as a debit note.' }}</p>
                    <button type="button" class="sn-save" :disabled="saving" @click="save">{{ saving ? 'Saving…' : (form.type === 'credit' ? 'Save Credit Note' : 'Save Debit Note') }}</button>
                </template>
                <p v-if="error" class="sn-error" role="alert">{{ error }}</p>
                <p v-if="saved" class="sn-ok" role="status">{{ saved.type === 'credit' ? 'Credit' : 'Debit' }} note {{ saved.number }} saved for ₹{{ money(saved.grand_total) }}. <a :href="printUrl(saved)" target="_blank" rel="noopener">Print</a></p>
            </section>

            <section class="sn-card">
                <form class="sn-list-head" role="search" @submit.prevent="loadNotes">
                    <input v-model="listSearch" type="search" placeholder="Note number, invoice number or customer" aria-label="Search notes" />
                    <select v-model="listType" aria-label="Note type" @change="loadNotes"><option value="">All notes</option><option value="credit">Credit notes</option><option value="debit">Debit notes</option></select>
                    <button type="submit">Search</button>
                </form>
                <div class="sn-table">
                    <table>
                        <thead><tr><th>Note</th><th>Date</th><th>Invoice</th><th>Customer</th><th>Reason</th><th class="num">Amount</th><th class="num">GST</th><th class="num">Total</th><th></th></tr></thead>
                        <tbody>
                            <tr v-for="note in notes" :key="`${note.type}-${note.id}`" :class="{ off: note.status === 'reversed' }">
                                <td><span class="sn-badge" :class="note.type">{{ note.type === 'credit' ? 'CN' : 'DN' }}</span> {{ note.number }}<small v-if="note.status === 'reversed'">Reversed</small></td>
                                <td>{{ formatDate(note.note_date) }}</td>
                                <td>{{ note.invoice_number }}</td>
                                <td>{{ note.customer }}</td>
                                <td>{{ note.reason }}</td>
                                <td class="num">{{ money(note.taxable_amount) }}</td>
                                <td class="num">{{ money(note.tax_amount) }}</td>
                                <td class="num"><strong>{{ money(note.grand_total) }}</strong></td>
                                <td class="sn-actions">
                                    <a :href="printUrl(note)" target="_blank" rel="noopener">Print</a>
                                    <button v-if="canWrite && note.status !== 'reversed'" type="button" class="danger" @click="reverse(note)">Reverse</button>
                                </td>
                            </tr>
                            <tr v-if="!notes.length"><td colspan="9" class="sn-muted">{{ loading ? 'Loading…' : 'No credit or debit notes yet.' }}</td></tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </Layout>
</template>

<style scoped>
.sn-page{display:grid;gap:14px}
.sn-card{display:grid;gap:12px;padding:16px;background:#fff;border:1px solid #e3e9f2;border-radius:12px}
.sn-type{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
.sn-type button{display:grid;gap:3px;padding:12px 14px;text-align:left;background:#f8fafc;border:1px solid #d8e0eb;border-radius:10px;cursor:pointer}
.sn-type button strong{color:#142139;font-size:14px}.sn-type button small{color:#667085;font-size:12px}
.sn-type button.active{background:#edf4ff;border-color:#2457d6;box-shadow:inset 0 0 0 1px #2457d6}
.sn-hint,.sn-muted{margin:0;color:#667085;font-size:12px}.sn-hint a{color:#2457d6;font-weight:700}
.sn-row{display:grid;grid-template-columns:minmax(0,2fr) minmax(140px,.7fr) minmax(0,1.3fr);gap:10px}
label{display:grid;gap:5px;color:#667085;font-size:11px;font-weight:800}
input,select,button{min-height:36px;min-width:0;padding:7px 10px;color:#142139;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font-size:13px}
input:disabled{background:#f1f4f8}
button{font-weight:750;cursor:pointer}button:disabled{opacity:.55;cursor:not-allowed}
input[aria-invalid="true"]{border-color:#d23f49}
.sn-search{position:relative}
.sn-results{position:absolute;z-index:5;top:100%;left:0;right:0;display:grid;max-height:260px;overflow:auto;background:#fff;border:1px solid #dce4ef;border-radius:8px;box-shadow:0 12px 30px rgba(15,34,66,.12)}
.sn-results button{border:0;border-bottom:1px solid #eef2f6;border-radius:0;text-align:left;font-weight:500}.sn-results small{color:#758197}
.sn-invoice{display:flex;flex-wrap:wrap;align-items:center;gap:6px 18px;padding:10px 12px;background:#f8fafc;border:1px solid #e3e9f2;border-radius:10px;font-size:13px}
.sn-invoice button{margin-left:auto;color:#2457d6;background:#edf4ff;border-color:#cfe0ff}
.sn-table{overflow-x:auto;border:1px solid #e3e9f2;border-radius:10px}
table{width:100%;border-collapse:collapse}
th{padding:9px 8px;color:#69758a;background:#f8fafc;border-bottom:1px solid #e7ecf2;font-size:10px;text-align:left;text-transform:uppercase;white-space:nowrap}
td{padding:8px;color:#27344c;border-bottom:1px solid #edf1f5;font-size:13px;vertical-align:top}
td small{display:block;color:#758197;font-size:11px}td em{display:block;color:#b42318;font-size:11px;font-style:normal}
td input{width:130px}
.num{text-align:right;white-space:nowrap}
tr.off td{color:#98a2b3;text-decoration:line-through}tr.off td.sn-actions{text-decoration:none}
.sn-foot{display:grid;grid-template-columns:minmax(0,1fr) 260px;gap:16px;align-items:start}
.sn-foot dl{display:grid;grid-template-columns:1fr auto;gap:6px 14px;margin:0;padding:12px 14px;background:#f8fafc;border:1px solid #e3e9f2;border-radius:10px;font-size:13px}
.sn-foot dd{margin:0;text-align:right;font-weight:700}.sn-foot .grand{padding-top:6px;border-top:1px solid #dfe6ef;font-size:16px;font-weight:800;color:#142139}
.sn-save{justify-self:end;color:#fff;background:#2457d6;border-color:#2457d6;padding:8px 18px}
.sn-error,.sn-ok{margin:0;padding:10px 12px;border-radius:8px;font-size:13px}
.sn-error{color:#96333a;background:#fff3f4;border:1px solid #ffd4d8}
.sn-ok{color:#05603a;background:#ecfdf3;border:1px solid #abefc6}.sn-ok a{color:#05603a;font-weight:800}
.sn-list-head{display:flex;gap:8px}.sn-list-head input{flex:1}
.sn-badge{display:inline-block;padding:1px 6px;border-radius:999px;font-size:10px;font-weight:800}
.sn-badge.credit{color:#05603a;background:#ecfdf3}.sn-badge.debit{color:#b54708;background:#fffaeb}
.sn-actions{display:flex;gap:6px;white-space:nowrap}.sn-actions a{align-self:center;color:#2457d6;font-weight:700;font-size:12px}
.sn-actions button{min-height:30px;padding:4px 10px;font-size:12px}
.danger{color:#d23f49;background:#fff3f4;border-color:#ffd6da}
@media(max-width:820px){.sn-row,.sn-type,.sn-foot{grid-template-columns:minmax(0,1fr)}}
</style>
