<template>
  <!-- The one loading mark used on every screen. -->
  <div class="app-loading-state" :class="{ 'is-overlay': overlay }" role="status">
    <span class="app-loading-pill"><i></i>Loading…</span>
  </div>
</template>

<script setup>
// Older screens still pass a title or description; they are not shown, so that loading looks the same everywhere.
defineOptions({ inheritAttrs: false });
defineProps({ overlay: { type: Boolean, default: false } });
</script>

<style scoped>
.app-loading-state{display:flex;align-items:center;justify-content:center;min-height:90px;padding:18px;text-align:center}
.app-loading-state.is-overlay{position:absolute;inset:0;z-index:8;background:rgba(241,246,252,.6)}
.app-loading-pill{display:inline-flex;align-items:center;gap:8px;padding:8px 16px;color:#2457d6;background:#fff;border:1px solid #cfe0ff;border-radius:999px;box-shadow:0 10px 28px rgba(36,87,214,.18);font-size:12px;font-weight:800;white-space:nowrap}
.app-loading-pill i{width:14px;height:14px;border:2px solid #cfe0ff;border-top-color:#2457d6;border-radius:50%;animation:app-loading-spin .7s linear infinite}
@keyframes app-loading-spin{to{transform:rotate(360deg)}}
</style>
