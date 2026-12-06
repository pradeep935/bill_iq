<script setup>
// Government / GST announcements posted by the Super Admin. Hidden when there is nothing to say;
// a business can close one and it stays closed on that browser.
import { onMounted, ref } from 'vue';

const notices = ref([]);
const closed = () => { try { return JSON.parse(localStorage.getItem('bq-notices-closed') || '[]'); } catch { return []; } };
const label = { gst: 'GST', tax: 'Income tax', compliance: 'Compliance', general: 'Notice' };

onMounted(async () => {
  try {
    const res = await fetch('/app/notices/active', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (!res.ok) return;
    const gone = closed();
    notices.value = ((await res.json()).notices || []).filter((n) => !gone.includes(n.id));
  } catch { /* the banner is optional */ }
});
const close = (n) => {
  localStorage.setItem('bq-notices-closed', JSON.stringify([...closed(), n.id]));
  notices.value = notices.value.filter((x) => x.id !== n.id);
};
</script>

<template>
  <div v-if="notices.length" class="gn-wrap" role="region" aria-label="Government notices">
    <div v-for="n in notices" :key="n.id" class="gn">
      <span class="gn-tag">{{ label[n.category] || 'Notice' }}</span>
      <div class="gn-text">
        <strong>{{ n.title }}</strong>
        <span v-if="n.body">{{ n.body }}</span>
        <a v-if="n.link" :href="n.link" target="_blank" rel="noopener">Read official notice</a>
      </div>
      <button type="button" class="gn-x" aria-label="Close notice" @click="close(n)">×</button>
    </div>
  </div>
</template>

<style scoped>
.gn-wrap{display:grid;gap:8px;margin:0 0 14px}
.gn{display:flex;align-items:flex-start;gap:12px;padding:10px 14px;background:#fff8e6;border:1px solid #f5d9a8;border-left:4px solid #e29a1a;border-radius:10px}
.gn-tag{flex:0 0 auto;padding:2px 10px;color:#92400e;background:#fde9bf;border-radius:999px;font-size:11px;font-weight:800}
.gn-text{display:flex;flex-wrap:wrap;gap:4px 10px;min-width:0;flex:1;color:#5b4515;font-size:13px}
.gn-text strong{color:#3b2a05}.gn-text a{color:#1d4ed8;font-weight:700}
.gn-x{flex:0 0 auto;width:26px;height:26px;color:#92400e;background:transparent;border:0;border-radius:6px;font-size:20px;line-height:1;cursor:pointer}
.gn-x:hover{background:#fde9bf}
</style>
