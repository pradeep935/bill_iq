<script setup>
// Keeps an entry form closed until it is wanted, so a screen opens on its list.
// It opens by itself when `editing` gets a value (a record opened for editing, or a form filled from elsewhere).
import { nextTick, ref, watch } from 'vue';

const props = defineProps({
    label: { type: String, required: true },
    editing: { type: [String, Number, Boolean], default: null },
});
const emit = defineEmits(['close']);

const root = ref(null);
const open = ref(new URLSearchParams(window.location.search).get('action') === 'create');

watch(() => props.editing, (value) => {
    if (!value) return;
    open.value = true;
    nextTick(() => root.value?.scrollIntoView({ block: 'nearest' }));
}, { immediate: true });

const show = () => { open.value = true; };
const hide = () => { open.value = false; emit('close'); };
</script>

<template>
    <div ref="root" class="bq-entry" :class="{ open }">
        <div class="bq-entry-head">
            <button v-if="!open" type="button" class="bq-entry-new" @click="show">+ {{ label }}</button>
            <template v-else>
                <strong>{{ label }}</strong>
                <button type="button" class="bq-entry-close" @click="hide">Close</button>
            </template>
        </div>
        <div v-show="open" class="bq-entry-body"><slot /></div>
    </div>
</template>
