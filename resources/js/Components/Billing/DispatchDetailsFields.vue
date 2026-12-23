<script setup>
import { ref } from 'vue';
import { DISPATCH_MODES, hasDispatch } from '../../Support/dispatchDetails.js';

// Tally's "Dispatch Details" box for a B2B invoice. The fields are written straight onto the form passed in.
const props = defineProps({
    form: { type: Object, required: true },
    collapsible: { type: Boolean, default: true },
    errors: { type: Object, default: () => ({}) },
});

const open = ref(!props.collapsible || hasDispatch(props.form));
const uid = `dispatch-${Math.random().toString(36).slice(2, 8)}`;
const errorOf = (field) => props.errors?.[field]?.[0] || '';
</script>

<template>
    <section class="dd" :class="{ 'is-open': open }">
        <button v-if="collapsible" type="button" class="dd-toggle" :aria-expanded="open" :aria-controls="uid" @click="open = !open">
            <span>Dispatch Details</span>
            <small>{{ open ? 'Hide' : (hasDispatch(form) ? 'Filled · show' : 'Vehicle no., transport, destination') }}</small>
        </button>
        <div v-show="open" :id="uid" class="dd-grid">
            <label>Delivery Note No(s)<input v-model="form.delivery_note_no" maxlength="100" placeholder="Delivery challan no." /></label>
            <label>Dispatch Doc No.<input v-model="form.dispatch_doc_no" maxlength="100" /></label>
            <label>Dispatched through
                <input v-model="form.dispatched_through" maxlength="60" :list="`${uid}-modes`" placeholder="Road" />
                <datalist :id="`${uid}-modes`"><option v-for="mode in DISPATCH_MODES" :key="mode" :value="mode" /></datalist>
            </label>
            <label>Destination<input v-model="form.destination" maxlength="120" placeholder="City / town" /></label>
            <label>Carrier Name / Agent<input v-model="form.carrier_name" maxlength="120" placeholder="Transporter name" /></label>
            <label>Transporter ID (GSTIN)
                <input v-model.trim="form.transporter_id" maxlength="15" placeholder="For e-Way Bill" :aria-invalid="Boolean(errorOf('transporter_id'))" />
                <em v-if="errorOf('transporter_id')">{{ errorOf('transporter_id') }}</em>
            </label>
            <label>Bill of Lading / LR-RR No.<input v-model="form.lr_rr_no" maxlength="60" /></label>
            <label>LR-RR Date<input v-model="form.lr_rr_date" type="date" /></label>
            <label>Motor Vehicle No.<input v-model="form.vehicle_no" maxlength="20" placeholder="UK07AB1234" @blur="form.vehicle_no = String(form.vehicle_no || '').toUpperCase()" /></label>
            <label>Distance (km)
                <input v-model="form.transport_distance_km" type="number" min="0" max="4000" step="1" placeholder="Blank: portal works it out" />
            </label>
        </div>
    </section>
</template>

<style scoped>
.dd{display:grid;gap:8px;padding:10px 12px;background:#f8fafc;border:1px solid #e3e9f2;border-radius:10px}
.dd-toggle{display:flex;align-items:center;justify-content:space-between;gap:10px;width:100%;min-height:32px;padding:0;color:#142139;background:none;border:0;font-size:13px;font-weight:800;text-align:left;cursor:pointer}
.dd-toggle small{color:#2457d6;font-size:11px;font-weight:700}
.dd-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:8px 10px}
.dd-grid label{display:grid;gap:4px;color:#667085;font-size:11px;font-weight:800}
.dd-grid input{width:100%;min-width:0;min-height:34px;padding:6px 8px;color:#344159;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font-size:13px}
.dd-grid input[aria-invalid="true"]{border-color:#d23f49}
.dd-grid em{color:#b42318;font-size:11px;font-style:normal;font-weight:600}
</style>
