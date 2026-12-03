<script setup>
import { computed } from 'vue';
import SearchSelect from './SearchSelect.vue';

// A product box where the name, SKU or barcode can be typed to find one.
const props = defineProps({
    modelValue: { type: [String, Number, null], default: '' },
    products: { type: Array, default: () => [] },
    label: { type: String, default: 'Product' },
    emptyLabel: { type: String, default: '' },
    hideLabel: Boolean,
    disabled: Boolean,
});
const emit = defineEmits(['update:modelValue', 'selected']);

const options = computed(() => {
    const list = props.products.map((product) => ({
        id: product.id,
        name: product.name,
        detail: [product.sku, product.primary_barcode || product.barcode].filter(Boolean).join(' · '),
    }));
    return props.emptyLabel ? [{ id: '', name: props.emptyLabel, detail: '' }, ...list] : list;
});
</script>

<template>
    <SearchSelect :class="{ 'no-label': hideLabel }" :model-value="modelValue ?? ''" :label="label" :options="options" option-subtext-key="detail" placeholder="Type product name or SKU" :select-placeholder="emptyLabel || 'Select product'" :disabled="disabled" @update:model-value="(value) => emit('update:modelValue', value)" @selected="emit('selected')" />
</template>

<style scoped>
.no-label :deep(.search-select-label) { display: none; }
:deep(.search-select-menu) { min-width: min(340px, 84vw); }
</style>
