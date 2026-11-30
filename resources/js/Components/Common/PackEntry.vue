<script setup>
import { computed } from 'vue';
import { usePacks } from '../../Support/packs.js';

// "2 Bag" typed on a line fills the quantity in the product's own unit, and the rate per unit when asked for.
const props = defineProps({
    item: { type: Object, required: true },
    qtyKey: { type: String, required: true },
    rateKey: { type: String, default: '' },
});

const packs = usePacks();
const pack = computed(() => packs[props.item.product_id] || null);
const total = computed(() => Math.round(Number(props.item.pack_qty || 0) * Number(pack.value?.size || 0) * 1000) / 1000);
const money = (value) => Number(value || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
// The rate per unit has two decimals, so the amount can be a few paise off the pack rate.
const gap = computed(() => (props.rateKey && Number(props.item.pack_qty) > 0 && Number(props.item.pack_rate) > 0
    ? Math.round((total.value * Number(props.item[props.rateKey] || 0) - Number(props.item.pack_qty) * Number(props.item.pack_rate)) * 100) / 100
    : 0));

const apply = () => {
    const item = props.item;
    if (!(Number(item.pack_qty) > 0)) return;
    item[props.qtyKey] = total.value;
    if (props.rateKey && Number(item.pack_rate) > 0) item[props.rateKey] = Math.round((Number(item.pack_rate) / pack.value.size) * 100) / 100;
    if (!item.remarks || item.remarks === item.pack_note) {
        item.remarks = item.pack_note = `${item.pack_qty} ${pack.value.name} × ${pack.value.size} ${pack.value.unit}${props.rateKey && Number(item.pack_rate) > 0 ? ` @ Rs ${item.pack_rate} per ${pack.value.name}` : ''}`;
    }
};
</script>

<template>
    <div v-if="pack" class="pack-entry">
        <input v-model="item.pack_qty" type="number" min="0" step="any" :aria-label="`Number of ${pack.name}`" placeholder="0" @input="apply" />
        <span>{{ pack.name }} × {{ pack.size }} {{ pack.unit }}<template v-if="rateKey">, Rs</template></span>
        <input v-if="rateKey" v-model="item.pack_rate" type="number" min="0" step="any" :aria-label="`Rate per ${pack.name}`" :placeholder="`per ${pack.name}`" @input="apply" />
        <small v-if="Number(item.pack_qty) > 0">= {{ total }} {{ pack.unit }}<template v-if="rateKey && Number(item.pack_rate) > 0"> at {{ money(item[rateKey]) }}</template></small>
        <small v-if="Math.abs(gap) >= 0.01" class="gap">Amount is Rs {{ money(Math.abs(gap)) }} {{ gap > 0 ? 'more' : 'less' }} than the {{ pack.name }} rate (rounding).</small>
    </div>
</template>

<style scoped>
.pack-entry{display:flex;flex-wrap:wrap;align-items:center;gap:4px 6px;min-width:200px;margin-top:5px;padding:6px;color:#475467;background:#f3f7ff;border:1px solid #d9e5ff;border-radius:7px;font-size:11px;white-space:normal}
.pack-entry input{width:68px!important;min-width:0!important;min-height:30px;padding:4px 6px;border:1px solid #d8e0eb;border-radius:6px;font-size:12px}
.pack-entry small{flex-basis:100%;color:#2457d6;font-weight:800}.pack-entry .gap{color:#b45309;font-weight:600}
</style>
