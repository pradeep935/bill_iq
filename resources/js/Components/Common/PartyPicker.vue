<script setup>
import { computed, ref } from 'vue';
import SearchSelect from './SearchSelect.vue';

// A customer or supplier box where the name, mobile number or GSTIN can be typed to find one.
const props = defineProps({
    modelValue: { type: [String, Number, null], default: '' },
    parties: { type: Array, default: () => [] },
    label: { type: String, default: 'Customer' },
    // Text for "no one chosen", such as Walk-in Customer. Left out of the list when empty.
    emptyLabel: { type: String, default: '' },
    disabled: Boolean,
    hideLabel: Boolean,
});
const emit = defineEmits(['update:modelValue', 'selected']);

const box = ref(null);
const options = computed(() => {
    const list = props.parties.map((party) => ({
        id: party.id,
        name: party.customer_name || party.supplier_name || party.name || '',
        detail: [party.mobile || party.phone, party.gstin].filter(Boolean).join(' · '),
    }));
    // A walk-in customer already in the list stands for "no one chosen".
    return props.emptyLabel && !(props.emptyLabel.startsWith('Walk-in') && props.parties.some((party) => party.customer_type === 'walk_in'))
        ? [{ id: '', name: props.emptyLabel, detail: '' }, ...list]
        : list;
});

defineExpose({ focus: () => box.value?.focus() });
</script>

<template>
    <SearchSelect ref="box" :class="{ 'no-label': hideLabel }" :model-value="modelValue ?? ''" :label="label" :options="options" option-subtext-key="detail" :placeholder="`Type ${label.toLowerCase()} name or mobile`" :select-placeholder="emptyLabel || `Select ${label}`" :disabled="disabled" @update:model-value="(value) => emit('update:modelValue', value)" @selected="emit('selected')" />
</template>

<style scoped>
/* Names are long; the list may be wider than a narrow box. */
:deep(.search-select-menu) { min-width: min(340px, 84vw); }
:deep(.search-select-label) { font-weight: 800; }
.no-label :deep(.search-select-label) { display: none; }
</style>
