<template>
  <section class="dispatch-summary-section">
    <div class="dispatch-summary">
      <button v-for="card in cards" :key="card.label" type="button" :title="card.label" @click="$emit('select', card)">
        <span>{{ card.label }}</span>
        <strong>{{ card.value }}</strong>
      </button>
    </div>
  </section>
</template>

<script setup>
defineProps({ cards: { type: Array, default: () => [] } });
defineEmits(['select']);
</script>

<style scoped>
.dispatch-summary-section{margin-bottom:14px}.dispatch-summary{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px}.dispatch-summary button{min-height:78px;padding:12px 13px;border:1px solid #dfe6ef;border-left:4px solid #2457d6;border-radius:8px;background:#fff;box-shadow:0 8px 22px rgba(25,50,84,.035);text-align:left;cursor:pointer}.dispatch-summary button span{display:block;color:#7f8da4;font-size:11px;font-weight:850}.dispatch-summary strong{display:block;margin-top:8px;color:#142139;font-size:21px;font-weight:900;line-height:1}
</style>
