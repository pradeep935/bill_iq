<script setup>
import { computed, ref } from 'vue';
import { offlinePrintFormats } from '../../Support/offlineBillPrint.js';

const props = defineProps({
    bills: { type: Array, required: true },
    formatMoney: { type: Function, required: true },
    syncRunning: Boolean,
    online: Boolean,
    message: { type: String, default: '' },
});
defineEmits(['sync', 'print']);
const selectedUuid = ref(null);
const selected = computed(() => props.bills.find((bill) => bill.transaction_uuid === selectedUuid.value));
const pendingCount = computed(() => props.bills.filter((bill) => bill.status !== 'synced').length);
const labels = {
    pending: 'Pending Sync', syncing: 'Syncing', synced: 'Synced', conflict: 'Conflict',
    failed: 'Failed', pending_verification: 'Verification Required', verification_required: 'Verification Required',
};
</script>

<template>
    <details v-if="bills.length" class="pos-pending-bills">
        <summary>{{ pendingCount ? `Pending bills (${pendingCount})` : 'Synced bills' }}</summary>
        <button v-if="pendingCount" type="button" :disabled="!online || syncRunning" @click="$emit('sync')">
            {{ syncRunning ? 'Syncing…' : 'Sync bills' }}
        </button>
        <p v-if="message" role="status">{{ message }}</p>
        <ul>
            <li v-for="bill in bills" :key="bill.transaction_uuid">
                <button type="button" @click="selectedUuid = bill.transaction_uuid">{{ bill.temporary_reference || bill.transaction_uuid }}</button>
                <span>{{ new Date(bill.created_at).toLocaleString() }} · {{ bill.customer?.customer_name || '—' }} · {{ formatMoney(bill.totals.grand_total) }} · {{ bill.payment_method || '—' }}</span>
                <strong>{{ bill.recovery_already_synchronized ? 'Already synchronized' : labels[bill.status] }}</strong>
                <span v-if="bill.server_invoice_number">Invoice {{ bill.server_invoice_number }}</span>
                <span v-if="bill.sync_error">{{ bill.sync_error }}</span>
            </li>
        </ul>
        <section v-if="selected" aria-label="Saved bill details">
            <h3>{{ selected.temporary_reference || selected.transaction_uuid }}</h3>
            <p>{{ selected.recovery_already_synchronized ? 'Already synchronized' : labels[selected.status] }}<template v-if="selected.last_verified_at"> · Last verified {{ new Date(selected.last_verified_at).toLocaleString() }}</template></p>
            <p v-if="selected.server_invoice_number">Invoice {{ selected.server_invoice_number }}</p>
            <p v-if="selected.temporary_reference">Transaction UUID {{ selected.transaction_uuid }}</p>
            <p v-if="selected.recorded_payments">Server payments {{ formatMoney(selected.recorded_payments.reduce((total, payment) => total + Number(payment.amount), 0)) }}</p>
            <p v-if="selected.expected_payments?.length">Expected payments {{ formatMoney(selected.expected_payments.reduce((total, payment) => total + Number(payment.amount), 0)) }}</p>
            <ul v-if="selected.checkout_snapshot?.items?.length">
                <li v-for="(item, index) in selected.checkout_snapshot.items" :key="index">
                    {{ item.product || item.product_id }} × {{ Number(item.quantity) + Number(item.free_quantity || 0) }}
                </li>
            </ul>
            <p v-if="selected.sync_error">{{ selected.sync_error }}</p>
            <p v-if="selected.sync_reason === 'stock_conflict' && selected.sync_details?.product_id">
                {{ selected.sync_details.product }}<template v-if="selected.sync_details.product_variant_id">
                    · Variant {{ selected.sync_details.variant_sku || selected.sync_details.product_variant_id }}</template>
                · Requested {{ selected.sync_details.requested_quantity }} · Available at server verification {{ selected.sync_details.available_quantity }}
            </p>
            <template v-if="selected.temporary_reference">
                <p>{{ selected.business?.name }} · {{ selected.branch?.name }} · {{ selected.warehouse?.name }}</p>
                <p>Device {{ selected.device_uuid }}</p>
                <p>{{ selected.customer?.customer_name }} · {{ selected.payment_method }} · {{ formatMoney(selected.totals.grand_total) }}</p>
                <ul>
                    <li v-for="(item, index) in selected.totals.items" :key="index">
                        {{ item.product }}<template v-if="item.product_variant_id"> · Variant {{ item.sku || item.product_variant_id }}</template>
                        × {{ Number(item.quantity) + Number(item.free_quantity || 0) }} · {{ formatMoney(item.line_total) }}
                    </li>
                </ul>
                <p>Taxable {{ formatMoney(selected.totals.taxable_amount) }} · GST and cess {{ formatMoney(selected.totals.cgst_amount + selected.totals.sgst_amount + selected.totals.igst_amount + selected.totals.cess_amount) }} · Discount {{ formatMoney(selected.totals.item_discount_amount + selected.totals.voucher_discount_amount) }}</p>
                <div class="print-actions" aria-label="Offline print formats">
                    <button v-for="format in offlinePrintFormats" :key="format.value" type="button"
                        @click="$emit('print', selected.transaction_uuid, format.value)">{{ format.label }}</button>
                </div>
            </template>
            <p v-else-if="selected.status !== 'synced'">The server may have completed this checkout. Keep this reference for verification before retrying the sale.</p>
            <p v-if="selected.sync_reason === 'stock_conflict'">Review stock for the original counter. Retry this bill after the inventory issue is resolved.</p>
            <button v-if="['conflict', 'failed', 'verification_required', 'pending_verification'].includes(selected.status)"
                type="button" :disabled="!online || syncRunning" @click="$emit('sync', selected.transaction_uuid)">
                {{ selected.status === 'pending_verification' || (selected.status === 'verification_required' && selected.reconciliation !== 'not_found')
                    ? 'Verify checkout'
                    : selected.status === 'verification_required' ? 'Retry original after reconciling' : 'Retry this bill' }}
            </button>
            <button type="button" @click="selectedUuid = null">Close bill details</button>
        </section>
    </details>
</template>

<style scoped>
.pos-pending-bills { padding: .8rem; margin: .5rem 0; background: #eef3f8; border-radius: .5rem; overflow-wrap: anywhere; }
summary { cursor: pointer; font-weight: 700; }
li { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: .4rem; }
button { color: #1749b9; text-decoration: underline; }
section { margin-top: .6rem; padding: .7rem; background: white; border-radius: .4rem; }
.print-actions { display: flex; flex-wrap: wrap; gap: .7rem; margin: .5rem 0; }
</style>
