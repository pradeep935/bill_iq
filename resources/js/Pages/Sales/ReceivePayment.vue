<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import axios from 'axios';

// Money received against one unpaid bill. It saves an ordinary receipt voucher, so the bill itself is not changed.
const props = defineProps({ sale: { type: Object, required: true } });
const emit = defineEmits(['close', 'saved']);

const modes = [['cash', 'Cash'], ['upi', 'UPI'], ['bank_transfer', 'Bank transfer'], ['card', 'Card'], ['cheque', 'Cheque']];
const due = Number(props.sale.balance_amount || 0);
const now = new Date();
const today = new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10);

const accounts = ref([]);
const form = reactive({ amount: due.toFixed(2), receipt_date: today, receipt_mode: 'cash', cash_bank_account_id: '', reference_number: '' });
const loading = ref(true);
const saving = ref(false);
const error = ref('');

// Cash goes to a cash account; everything else to a bank account.
const choices = computed(() => {
    const wanted = form.receipt_mode === 'cash' ? 'cash' : 'bank';
    const matching = accounts.value.filter((account) => account.account_type === wanted);
    return matching.length ? matching : accounts.value;
});
watch([choices, () => form.receipt_mode], () => {
    if (!choices.value.some((account) => account.id === form.cash_bank_account_id)) form.cash_bank_account_id = choices.value[0]?.id || '';
});
const left = computed(() => Math.max(0, due - Number(form.amount || 0)));
const money = (value) => Number(value || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

onMounted(async () => {
    try {
        accounts.value = (await axios.get('/app/sales/invoices/payment-accounts')).data.accounts || [];
        if (!accounts.value.length) error.value = 'No cash or bank account is set up. Ask the admin to add one in Accounting > Chart of Accounts.';
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the cash and bank accounts.';
    } finally {
        loading.value = false;
    }
});

const save = async () => {
    if (saving.value) return;
    error.value = '';
    const amount = Math.round(Number(form.amount || 0) * 100) / 100;
    if (amount <= 0) { error.value = 'Enter the amount received.'; return; }
    if (amount > due) { error.value = `Only Rs. ${money(due)} is pending on this bill.`; return; }
    if (!form.cash_bank_account_id) { error.value = 'Choose where the money went.'; return; }
    saving.value = true;
    try {
        const response = await axios.post(`/app/sales/invoices/${props.sale.id}/receive-payment`, { ...form, amount });
        const number = response.data.receipt?.voucher_number || '';
        emit('saved', `Rs. ${money(amount)} received for ${props.sale.invoice_number}${number ? ` (receipt ${number})` : ''}.`);
    } catch (e) {
        error.value = Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'Could not save the payment. Please try again.';
    } finally {
        saving.value = false;
    }
};
</script>

<template>
    <div class="rp-backdrop" @click.self="emit('close')" @keydown.esc="emit('close')">
        <form class="rp-box" novalidate role="dialog" aria-modal="true" aria-label="Receive payment" @submit.prevent="save">
            <div class="rp-head">
                <div><span>RECEIVE PAYMENT</span><h2>{{ sale.invoice_number }}</h2><p>{{ sale.customer }}</p></div>
                <button type="button" @click="emit('close')">Close</button>
            </div>
            <div class="rp-due"><span>Pending on this bill</span><strong>Rs. {{ money(due) }}</strong></div>
            <label>Amount received<input v-model="form.amount" type="number" min="0.01" step="0.01" :max="due" inputmode="decimal" autofocus /></label>
            <small v-if="left > 0.004" class="rp-left">Rs. {{ money(left) }} will stay pending (part payment).</small>
            <div class="rp-modes" role="radiogroup" aria-label="Paid by">
                <button v-for="[value, label] in modes" :key="value" type="button" role="radio" :aria-checked="form.receipt_mode === value" :class="{ active: form.receipt_mode === value }" @click="form.receipt_mode = value">{{ label }}</button>
            </div>
            <div class="rp-pair">
                <label>Money went to<select v-model="form.cash_bank_account_id" :disabled="loading"><option v-for="account in choices" :key="account.id" :value="account.id">{{ account.account_name }}</option></select></label>
                <label>Date<input v-model="form.receipt_date" type="date" required /></label>
            </div>
            <label>Reference (optional)<input v-model="form.reference_number" maxlength="255" placeholder="UPI / cheque / transaction number" /></label>
            <p v-if="error" class="rp-error" role="alert">{{ error }}</p>
            <button type="submit" class="rp-save" :disabled="saving || loading">{{ saving ? 'Saving…' : 'Save Payment' }}</button>
        </form>
    </div>
</template>

<style scoped>
.rp-backdrop{position:fixed;inset:0;z-index:1250;display:flex;align-items:center;justify-content:center;padding:12px;background:rgba(15,23,42,.5)}
.rp-box{display:grid;gap:12px;width:min(480px,100%);max-height:94dvh;overflow:auto;padding:18px;background:#fff;border-radius:14px;box-shadow:0 24px 60px rgba(15,23,42,.28)}
.rp-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px}.rp-head span{color:#2457d6;font-size:10px;font-weight:800;letter-spacing:1px}.rp-head h2{margin:2px 0 0;color:#142139;font-size:18px}.rp-head p{margin:2px 0 0;color:#69758a;font-size:13px}
.rp-due{display:flex;justify-content:space-between;align-items:center;padding:10px 14px;background:#fdecee;border-radius:10px;color:#b02a34;font-size:13px}.rp-due strong{font-size:20px}
label{display:grid;gap:5px;color:#667085;font-size:12px;font-weight:800}
input,select,button{min-height:42px;min-width:0;padding:8px 10px;color:#142139;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font-size:14px}
button{font-weight:750;cursor:pointer}
.rp-left{color:#b45309;font-size:12px}
.rp-modes{display:flex;flex-wrap:wrap;gap:8px}.rp-modes button{min-height:36px;padding:6px 14px;border-radius:999px;font-size:12px}.rp-modes button.active{color:#fff;background:#142139;border-color:#142139}
.rp-pair{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
.rp-error{margin:0;padding:10px;color:#96333a;background:#fff3f4;border:1px solid #ffd4d8;border-radius:8px;font-size:13px}
.rp-save{color:#fff;background:#2457d6;border-color:#2457d6}.rp-save:disabled{opacity:.6;cursor:default}
@media(max-width:520px){.rp-pair{grid-template-columns:minmax(0,1fr)}}
</style>
