<script setup>
import { onMounted, reactive, ref } from 'vue';
import DispatchDetailsFields from '../../Components/Billing/DispatchDetailsFields.vue';
import { dispatchFrom } from '../../Support/dispatchDetails.js';
import SalesApi from './SalesApi';

// Dispatch details and the e-Way Bill of a saved invoice. Saving here does not touch the invoice's amounts,
// stock or accounts. The e-Way Bill is made on the GST portal from the JSON file downloaded here.
const props = defineProps({ sale: { type: Object, required: true } });
const emit = defineEmits(['close', 'saved']);

const PORTAL = 'https://ewaybillgst.gov.in';
const toLocal = (value) => (value ? String(value).replace(' ', 'T').slice(0, 16) : '');

const form = reactive({ ...dispatchFrom(props.sale), eway_bill_no: '', eway_bill_date: '', eway_bill_valid_until: '' });
const invoice = ref(props.sale);
const loading = ref(true);
const busy = ref('');
const error = ref('');
const errors = ref({});
const notice = ref('');
const check = ref(null);
const posted = ref(['approved', 'confirmed'].includes(props.sale.status));

const fill = (sale) => {
    invoice.value = sale;
    posted.value = ['approved', 'confirmed'].includes(sale.status);
    Object.assign(form, dispatchFrom(sale), {
        eway_bill_no: sale.eway_bill_no || '',
        eway_bill_date: toLocal(sale.eway_bill_date),
        eway_bill_valid_until: toLocal(sale.eway_bill_valid_until),
    });
};

onMounted(async () => {
    try {
        fill(await SalesApi.getSale(props.sale.id));
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not open this invoice.';
    } finally {
        loading.value = false;
    }
});

const firstError = (e, fallback) => Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || fallback;

const persist = async () => {
    errors.value = {};
    const response = await SalesApi.updateDispatch(props.sale.id, { ...form });
    fill(response.sale);
    return response;
};

const save = async () => {
    if (busy.value) return;
    busy.value = 'save';
    error.value = '';
    notice.value = '';
    try {
        const response = await persist();
        emit('saved', response.message || 'Dispatch details saved.');
    } catch (e) {
        errors.value = e.response?.data?.errors || {};
        error.value = firstError(e, 'Could not save the dispatch details.');
    } finally {
        busy.value = '';
    }
};

const download = (payload, filename) => {
    const url = URL.createObjectURL(new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' }));
    const link = Object.assign(document.createElement('a'), { href: url, download: filename });
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
};

// Saves what was typed, checks the invoice against the portal's rules, then downloads the file when it passes.
const makeJson = async () => {
    if (busy.value) return;
    busy.value = 'json';
    error.value = '';
    notice.value = '';
    check.value = null;
    try {
        await persist();
        const result = await SalesApi.ewayBill(props.sale.id);
        check.value = result;
        if (result.ready) {
            download(result.payload, result.filename);
            notice.value = `${result.filename} downloaded. Upload it on the portal, then enter the e-Way Bill number below.`;
        }
    } catch (e) {
        errors.value = e.response?.data?.errors || {};
        error.value = firstError(e, 'Could not prepare the e-Way Bill.');
    } finally {
        busy.value = '';
    }
};
</script>

<template>
    <div class="ew-backdrop" @click.self="emit('close')" @keydown.esc="emit('close')">
        <form class="ew-box" novalidate role="dialog" aria-modal="true" aria-label="Dispatch details and e-Way Bill" @submit.prevent="save">
            <div class="ew-head">
                <div><span>DISPATCH &amp; E-WAY BILL</span><h2>{{ sale.invoice_number }}</h2><p>{{ invoice.customer || sale.customer }} · ₹{{ Number(invoice.grand_total || 0).toLocaleString('en-IN', { minimumFractionDigits: 2 }) }}</p></div>
                <button type="button" @click="emit('close')">Close</button>
            </div>
            <p v-if="loading" class="ew-muted">Loading…</p>
            <template v-else>
                <DispatchDetailsFields :form="form" :collapsible="false" :errors="errors" />

                <section class="ew-section">
                    <h3>e-Way Bill</h3>
                    <ol class="ew-steps">
                        <li>Fill the vehicle no. (or LR-RR no. for rail, air, ship) above, then press <b>Make e-Way Bill JSON</b>.</li>
                        <li>On <a :href="PORTAL" target="_blank" rel="noopener">ewaybillgst.gov.in</a> open <b>e-Waybill → Generate Bulk</b>, choose the downloaded file and upload it.</li>
                        <li>Enter the e-Way Bill number and validity the portal shows, and press <b>Save</b>. It prints on the invoice.</li>
                    </ol>
                    <button type="button" class="ew-json" :disabled="Boolean(busy) || !posted" @click="makeJson">{{ busy === 'json' ? 'Checking…' : 'Make e-Way Bill JSON' }}</button>
                    <small v-if="!posted" class="ew-muted">Post the invoice first; an e-Way Bill is made only for a posted invoice.</small>
                    <div v-if="check && check.errors.length" class="ew-problems" role="alert">
                        <strong>Correct these first:</strong>
                        <ul><li v-for="(item, index) in check.errors" :key="index">{{ item }}</li></ul>
                    </div>
                    <div v-if="check && check.warnings.length" class="ew-warnings">
                        <ul><li v-for="(item, index) in check.warnings" :key="index">{{ item }}</li></ul>
                    </div>
                    <p v-if="notice" class="ew-notice" role="status">{{ notice }}</p>

                    <div class="ew-record">
                        <label>e-Way Bill No.
                            <input v-model.trim="form.eway_bill_no" inputmode="numeric" maxlength="14" placeholder="12 digits" :aria-invalid="Boolean(errors.eway_bill_no)" />
                        </label>
                        <label>Made on<input v-model="form.eway_bill_date" type="datetime-local" /></label>
                        <label>Valid until<input v-model="form.eway_bill_valid_until" type="datetime-local" /></label>
                    </div>
                </section>

                <p v-if="error" class="ew-error" role="alert">{{ error }}</p>
                <div class="ew-foot">
                    <button type="button" @click="emit('close')">Cancel</button>
                    <button type="submit" class="ew-save" :disabled="Boolean(busy)">{{ busy === 'save' ? 'Saving…' : 'Save' }}</button>
                </div>
            </template>
        </form>
    </div>
</template>

<style scoped>
.ew-backdrop{position:fixed;inset:0;z-index:1250;display:flex;align-items:center;justify-content:center;padding:12px;background:rgba(15,23,42,.5)}
.ew-box{display:grid;gap:12px;width:min(820px,100%);max-height:94dvh;overflow:auto;padding:18px;background:#fff;border-radius:14px;box-shadow:0 24px 60px rgba(15,23,42,.28)}
.ew-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px}.ew-head span{color:#2457d6;font-size:10px;font-weight:800;letter-spacing:1px}.ew-head h2{margin:2px 0 0;color:#142139;font-size:18px}.ew-head p{margin:2px 0 0;color:#69758a;font-size:13px}
.ew-section{display:grid;gap:10px;padding:12px;border:1px solid #e3e9f2;border-radius:10px}
.ew-section h3{margin:0;color:#142139;font-size:14px}
.ew-steps{margin:0;padding-left:18px;color:#475467;font-size:12.5px;line-height:1.5}.ew-steps a{color:#2457d6;font-weight:700}
label{display:grid;gap:5px;color:#667085;font-size:11px;font-weight:800}
input,button{min-height:38px;min-width:0;padding:7px 10px;color:#142139;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font-size:13px}
input[aria-invalid="true"]{border-color:#d23f49}
button{font-weight:750;cursor:pointer}button:disabled{opacity:.55;cursor:not-allowed}
.ew-json{justify-self:start;color:#2457d6;background:#edf4ff;border-color:#cfe0ff}
.ew-record{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}
.ew-problems,.ew-warnings,.ew-notice,.ew-error{margin:0;padding:10px 12px;border-radius:8px;font-size:12.5px}
.ew-problems{color:#96333a;background:#fff3f4;border:1px solid #ffd4d8}.ew-problems ul,.ew-warnings ul{margin:4px 0 0;padding-left:18px}
.ew-warnings{color:#92400e;background:#fffbeb;border:1px solid #fde68a}.ew-warnings ul{margin:0}
.ew-notice{color:#05603a;background:#ecfdf3;border:1px solid #abefc6}
.ew-error{color:#96333a;background:#fff3f4;border:1px solid #ffd4d8}
.ew-muted{margin:0;color:#69758a;font-size:12px}
.ew-foot{display:flex;justify-content:flex-end;gap:10px}
.ew-save{color:#fff;background:#2457d6;border-color:#2457d6}
@media(max-width:620px){.ew-record{grid-template-columns:minmax(0,1fr)}}
</style>
