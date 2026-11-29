<script setup>
// Puts the less used filters behind one "Filters" button; the number shows how many are in use.
import { computed, ref } from 'vue';

const props = defineProps({
    values: { type: Object, default: () => ({}) },
    ignore: { type: Array, default: () => [] },
});

const ALWAYS_IGNORED = ['search', 'product', 'per_page', 'page', 'tab', 'sort', 'direction', 'view_mode'];
const used = computed(() => Object.entries(props.values)
    .filter(([key, value]) => value !== '' && value !== null && value !== undefined && value !== false && value !== 'all' && ![...ALWAYS_IGNORED, ...props.ignore].includes(key)).length);
// A screen opened with filters already applied shows them.
const open = ref(used.value > 0);
</script>

<template>
    <button type="button" class="bq-fold-button" :aria-expanded="open" @click="open = !open">{{ open ? 'Hide filters' : 'Filters' }}<b v-if="used">{{ used }}</b></button>
    <div v-show="open" class="bq-fold"><slot /></div>
</template>
