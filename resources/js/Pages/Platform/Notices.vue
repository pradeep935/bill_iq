<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import Layout from '../Layout.vue';

const props = defineProps({
  page: { type: String, default: 'platform-notices' },
  title: { type: String, default: 'Government Notices' },
  ready: { type: Boolean, default: true },
  notices: { type: Array, default: () => [] },
  today: { type: String, default: '' },
});
const categories = { gst: 'GST', tax: 'Income tax', compliance: 'Compliance', general: 'General' };
const day = (v) => (v ? String(v).slice(0, 10) : '');
const blank = () => ({ id: null, title: '', body: '', category: 'gst', link: '', starts_on: props.today, ends_on: '', is_active: true });
const form = reactive(blank());
const formOpen = ref(false);
const onEsc = (e) => { if (e.key === 'Escape') formOpen.value = false; };
onMounted(() => window.addEventListener('keydown', onEsc));
onBeforeUnmount(() => window.removeEventListener('keydown', onEsc));
const saving = ref(false);
const errors = ref({});

const state = (n) => {
  if (!n.is_active) return { label: 'Hidden', cls: 'off' };
  if (n.ends_on && day(n.ends_on) < props.today) return { label: 'Ended', cls: 'off' };
  if (n.starts_on && day(n.starts_on) > props.today) return { label: 'Scheduled', cls: 'blue' };
  return { label: 'Showing now', cls: 'ok' };
};
const showing = computed(() => props.notices.filter((n) => state(n).label === 'Showing now').length);

const openForm = (n = null) => {
  Object.assign(form, blank(), n ? { ...n, starts_on: day(n.starts_on), ends_on: day(n.ends_on), link: n.link || '', body: n.body || '', is_active: !!n.is_active } : {});
  errors.value = {};
  formOpen.value = true;
};
const save = () => {
  saving.value = true;
  const payload = { ...form, link: form.link || null, starts_on: form.starts_on || null, ends_on: form.ends_on || null };
  const opts = { preserveScroll: true, onError: (e) => { errors.value = e; }, onSuccess: () => { formOpen.value = false; }, onFinish: () => { saving.value = false; } };
  if (form.id) router.put(`/app/platform/notices/${form.id}`, payload, opts);
  else router.post('/app/platform/notices', payload, opts);
};
const toggle = (n) => router.put(`/app/platform/notices/${n.id}`, { ...n, starts_on: day(n.starts_on) || null, ends_on: day(n.ends_on) || null, is_active: !n.is_active }, { preserveScroll: true });
const remove = (n) => { if (window.confirm('Remove this notice for everyone?')) router.delete(`/app/platform/notices/${n.id}`, { preserveScroll: true }); };
</script>

<template>
  <Layout :page="page" :title="title">
    <template #topbar-title>
      <div class="bill-page-title">
        <span>PLATFORM</span>
        <h1>Government Notices</h1>
        <p>Post a GST or tax announcement once. Every business sees it at the top of its Accounting pages.</p>
      </div>
    </template>

    <div class="dash">
      <p v-if="!ready" class="warn">The notices table is not created yet. Run the SQL from the chat on the server, then refresh.</p>

      <section class="panel">
        <div class="panel-head">
          <h2>Notices <small>{{ showing }} showing now</small></h2>
          <button v-if="ready" type="button" class="primary" @click="openForm()">+ Post notice</button>
        </div>

        <div v-if="formOpen" class="pf-backdrop" @click="formOpen = false"></div>
        <div v-if="formOpen" class="bq-entry open pf-modal" role="dialog" aria-modal="true">
          <div class="bq-entry-head"><strong>{{ form.id ? 'Edit notice' : 'New notice' }}</strong><button type="button" class="bq-entry-close" @click="formOpen = false">Close</button></div>
          <form class="pf-form" @submit.prevent="save">
            <label class="wide">Heading<input v-model="form.title" required maxlength="180" placeholder="e.g. GSTR-3B due date extended to 25 Dec"><small v-if="errors.title" class="bad">{{ errors.title }}</small></label>
            <label class="wide">Details (optional)<textarea v-model="form.body" rows="3" maxlength="2000" placeholder="What changed, who it applies to"></textarea></label>
            <label>Type<select v-model="form.category"><option v-for="(l, k) in categories" :key="k" :value="k">{{ l }}</option></select></label>
            <label>Official link (optional)<input v-model="form.link" type="url" placeholder="https://www.gst.gov.in/..."><small v-if="errors.link" class="bad">{{ errors.link }}</small></label>
            <label>Show from<input v-model="form.starts_on" type="date"></label>
            <label>Show until (optional)<input v-model="form.ends_on" type="date"><small v-if="errors.ends_on" class="bad">{{ errors.ends_on }}</small></label>
            <label>Status<select v-model="form.is_active"><option :value="true">Visible</option><option :value="false">Hidden</option></select></label>
            <div class="pf-form-actions"><button class="save" :disabled="saving">{{ saving ? 'Saving…' : 'Save notice' }}</button></div>
          </form>
        </div>

        <div class="list">
          <div v-for="n in notices" :key="n.id" class="row">
            <div class="main">
              <strong>{{ n.title }}</strong>
              <small>{{ categories[n.category] || n.category }} · from {{ day(n.starts_on) || 'now' }}{{ n.ends_on ? ' until ' + day(n.ends_on) : ', no end date' }}</small>
            </div>
            <div class="info"><small>{{ n.body || '—' }}</small></div>
            <div class="acts">
              <span :class="['tag', state(n).cls]">{{ state(n).label }}</span>
              <button type="button" class="mini" @click="openForm(n)">Edit</button>
              <button type="button" class="mini" @click="toggle(n)">{{ n.is_active ? 'Hide' : 'Show' }}</button>
              <button type="button" class="mini" @click="remove(n)">Delete</button>
            </div>
          </div>
          <p v-if="ready && !notices.length" class="empty">No notice yet. Click “Post notice” to tell every business about a new GST rule or date.</p>
        </div>
      </section>
    </div>
  </Layout>
</template>

<style scoped>
.pf-backdrop{position:fixed;inset:0;z-index:999;background:rgba(15,23,42,.45);animation:pf-fade .2s ease-out}
.pf-modal{position:fixed!important;z-index:1000;top:0;right:0;bottom:0;left:auto;transform:none;width:min(480px,100vw);height:100vh;max-height:none;overflow:auto;margin:0!important;border-radius:0;border:0;background:#fff;padding:0 20px 20px!important;box-shadow:-12px 0 40px rgba(15,23,42,.25);animation:pf-in .22s ease-out}
.pf-modal .bq-entry-head{position:sticky;top:0;z-index:2;background:#fff;margin:0 -20px 14px;padding:16px 20px;border-bottom:1px solid #e6ebf3}
.pf-modal .pf-form{grid-template-columns:1fr}
.pf-modal .pf-form-actions{position:sticky;bottom:-20px;z-index:2;background:#fff;margin:8px -20px -20px;padding:12px 20px;border-top:1px solid #e6ebf3}
.pf-modal .pf-form-actions .save{width:100%}
@keyframes pf-in{from{transform:translateX(36px);opacity:0}to{transform:none;opacity:1}}
@keyframes pf-fade{from{opacity:0}to{opacity:1}}

.dash{display:grid;gap:16px;color:#17233b}
.panel{min-width:0;padding:18px;background:#fff;border:1px solid #e3e9f2;border-radius:14px}
.panel h2{margin:0;font-size:16px;font-weight:800}.panel h2 small{margin-left:8px;color:#758197;font-size:12px;font-weight:600}
.panel-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px}
.primary{min-height:36px;padding:6px 16px;color:#fff;background:#2457d6;border:1px solid #2457d6;border-radius:8px;font-size:13px;font-weight:800;cursor:pointer}
.warn{margin:0;padding:10px 14px;color:#b45309;background:#fff7e6;border:1px solid #f5d9a8;border-radius:10px;font-size:13px;font-weight:700}
.list{display:grid}
.row{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.4fr) auto;align-items:center;gap:14px;padding:14px 0;border-bottom:1px solid #eef2f7}
.row:last-child{border-bottom:0}
.main,.info{display:grid;gap:3px;min-width:0}.main strong{font-size:14px}
.row small{color:#758197;font-size:12px}.bad{color:#dc2626;font-weight:700}
.acts{display:flex;align-items:center;gap:8px;justify-content:flex-end;flex-wrap:wrap}
.tag{display:inline-block;padding:2px 10px;border-radius:999px;font-size:11px;font-weight:800;color:#475569;background:#eef2f7}
.tag.ok{color:#168757;background:#eaf8f1}.tag.blue{color:#2457d6;background:#eaf1ff}.tag.off{color:#b91c1c;background:#fee2e2}
.mini{min-height:32px;padding:5px 12px;color:#344159;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font-size:12px;font-weight:750;cursor:pointer}
.mini:hover{border-color:#2457d6;color:#2457d6}
.empty{margin:0;padding:18px 0;color:#758197;font-size:13px;text-align:center}
.pf-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;align-items:end}
.pf-form .wide{grid-column:1/-1}
.pf-form label{display:grid;gap:4px;color:#5f6d82;font-size:12px;font-weight:800}
.pf-form input,.pf-form select,.pf-form textarea{padding:8px 12px;color:#344159;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font:500 14px inherit}
.pf-form input,.pf-form select{min-height:38px}
.pf-form-actions .save{min-height:38px;padding:8px 20px;color:#fff;background:#2457d6;border:1px solid #2457d6;border-radius:8px;font-weight:800;cursor:pointer}
@media (max-width:900px){.row{grid-template-columns:minmax(0,1fr)}.acts{justify-content:flex-start}}
</style>
