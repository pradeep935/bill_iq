<script setup>
import { computed, watch } from 'vue';

const props = defineProps({ item: { type: Object, required: true } });
const options = computed(() => {
    const variant = Number(props.item.product_variant_id || 0);
    const factor = Number(props.item.pack_snapshot?.factor || 0);
    let rules = (props.item.packing_options || []).filter(rule => !rule.variant_id || Number(rule.variant_id) === variant);
    if (variant && rules.some(rule => Number(rule.variant_id) === variant && (!rule.pack_factor || Number(rule.pack_factor) === factor))) {
        rules = rules.filter(rule => Number(rule.variant_id) === variant);
    }
    const exact = rules.filter(rule => factor && Number(rule.pack_factor) === factor);
    return (exact.length ? exact : rules.filter(rule => !rule.pack_factor)).filter(rule => rule.enabled && rule.capacity != null);
});

const selection = computed(() => props.item.packing_selection || []);
const count = (id) => selection.value.find(row => Number(row.material_id) === Number(id))?.count || '';
const covered = computed(() => options.value.reduce((sum, option) => sum + option.capacity * Number(count(option.material_id)), 0));
const required = computed(() => Number(props.item.quantity || 0) + Number(props.item.free_quantity || 0));
const complete = computed(() => Math.abs(covered.value - required.value) < 0.0005);
const format = (quantity) => Number(quantity.toFixed(3));

function setCount(id, raw) {
    const next = selection.value.filter(row => Number(row.material_id) !== Number(id));
    if (Number.isInteger(Number(raw)) && Number(raw) > 0) next.push({ material_id: id, count: Number(raw) });
    props.item.packing_selection = next;
}

watch(options, (rules) => {
    if (!props.item.packing_options) return;
    const current = selection.value;
    const valid = current.filter(row => rules.some(rule => Number(rule.material_id) === Number(row.material_id)));
    if (valid.length !== current.length) props.item.packing_selection = valid;
});
</script>

<template>
    <fieldset v-if="options.length" class="packing-choice">
        <legend>Choose packing sizes</legend>
        <div class="sizes">
            <label v-for="option in options" :key="option.material_id">
                <span>{{ option.name }} <small>{{ option.capacity }} {{ item.unit }} per pack<template v-if="!option.active"> · Unavailable</template></small></span>
                <input :value="count(option.material_id)" type="number" min="0" max="1000000" step="1" placeholder="0" @input="setCount(option.material_id, $event.target.value)" />
            </label>
        </div>
        <small :class="{ incomplete: !complete }" aria-live="polite">{{ format(covered) }} of {{ format(required) }} {{ item.unit }} packed</small>
    </fieldset>
</template>

<style scoped>
.packing-choice { min-width: 0; border: 1px solid #d7e1ef; border-radius: 8px; padding: 6px 9px; margin: 8px 0; color: #213651; }
legend { padding: 0 4px; font-weight: 650; font-size: .8rem; }
.sizes { display: flex; flex-wrap: wrap; gap: 8px 14px; }
label { display: flex; gap: 6px; align-items: center; font-size: .8rem; }
label small { display: block; }
input { width: 64px; min-height: 32px; border: 1px solid #bacadd; border-radius: 5px; background: #fff; padding: 4px; }
small { color: #4d607b; }
.incomplete { color: #8b3c0c; }
</style>
