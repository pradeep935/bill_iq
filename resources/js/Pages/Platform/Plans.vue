<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import Layout from '../Layout.vue';

const props = defineProps({
  page: { type: String, default: 'platform-plans' },
  title: { type: String, default: 'Plans' },
  plans: { type: Array, default: () => [] },
  subscriptions: { type: Array, default: () => [] },
  stats: { type: Object, default: () => ({}) },
});
const money = (v) => new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', maximumFractionDigits: 0 }).format(Number(v || 0));
const day = (v) => (v ? String(v).slice(0, 10) : '—');
const left = (r) => (r.days_left === null ? '' : r.days_left < 0 ? `expired ${-r.days_left}d ago` : `${r.days_left} days left`);

const filter = ref('all');
const chips = computed(() => [
  { value: 'all', label: `All ${props.subscriptions.length}` },
  { value: 'active', label: `Active ${props.stats.active || 0}` },
  { value: 'trial', label: `Trial ${props.stats.trials || 0}` },
  { value: 'expiring', label: `Expiring ${props.stats.expiring || 0}` },
]);
const rows = computed(() => props.subscriptions.filter((r) => {
  if (filter.value === 'all') return true;
  if (filter.value === 'expiring') return r.days_left !== null && r.days_left <= 30;
  return r.status === filter.value;
}).sort((a, b) => (a.days_left ?? 99999) - (b.days_left ?? 99999)));

const kpis = computed(() => [
  { tone: 'sale', icon: 'cloud', label: 'Plans', value: props.stats.plans, note: 'active plans you sell' },
  { tone: 'in', icon: 'check', label: 'Paying', value: props.stats.active, note: 'companies on an active plan' },
  { tone: 'buy', icon: 'spark', label: 'On trial', value: props.stats.trials, note: 'free trial running' },
  { tone: 'out', icon: 'clock', label: 'Expiring', value: props.stats.expiring, note: 'within 30 days or expired' },
]);
const paths = {
  cloud: '<path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/>',
  check: '<circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>',
  spark: '<path d="M12 3v4M12 17v4M3 12h4M17 12h4M6 6l2.5 2.5M15.5 15.5 18 18M18 6l-2.5 2.5M8.5 15.5 6 18"/>',
  clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
};
const icon = (n) => `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${paths[n]}</svg>`;

const blank = { id: null, quarterly: false, quarterly_price: '', name: '', monthly_price: '', yearly_price: '', trial_days: 14, user_limit: 5, branch_limit: 1, warehouse_limit: 1, invoice_limit: 0, status: 'active' };
const form = reactive({ ...blank });
const formOpen = ref(false);
const onEsc = (e) => { if (e.key === 'Escape') formOpen.value = false; };
onMounted(() => window.addEventListener('keydown', onEsc));
onBeforeUnmount(() => window.removeEventListener('keydown', onEsc));
const openForm = (p) => {
  Object.assign(form, p ? { id: p.id, quarterly: !!featureOf(p)?.months, quarterly_price: featureOf(p)?.price ?? '', name: p.name, monthly_price: p.monthly_price, yearly_price: p.yearly_price, trial_days: p.trial_days, user_limit: p.user_limit, branch_limit: p.branch_limit, warehouse_limit: p.warehouse_limit, invoice_limit: p.invoice_limit, status: p.status } : blank);
  formOpen.value = true;
};
const save = () => {
  const { id, quarterly, ...body } = form;
  if (!quarterly) delete body.quarterly_price;
  const opts = { preserveScroll: true, onSuccess: () => { formOpen.value = false; } };
  if (id) router.put(`/app/platform/plans/${id}`, body, opts);
  else router.post('/app/platform/plans', body, opts);
};
const featureOf = (p) => (typeof p.feature_limits === 'string' ? JSON.parse(p.feature_limits || 'null') : p.feature_limits);
const priceLine = (p) => {
  const f = featureOf(p);
  if (f && f.months) return `${money(f.price)} / ${f.months} months`;
  if (!Number(p.monthly_price) && !Number(p.yearly_price)) return 'Free';
  return [Number(p.monthly_price) ? `${money(p.monthly_price)} / month` : '', Number(p.yearly_price) ? `${money(p.yearly_price)} / year` : ''].filter(Boolean).join(' · ');
};
const limit = (n) => (Number(n) === 0 ? 'Unlimited' : n);
</script>

<template>
  <Layout :page="page" :title="title">
    <template #topbar-title>
      <div class="bill-page-title">
        <span>PLATFORM</span>
        <h1>Plans & Subscriptions</h1>
        <p>The plans you sell and which company is on which plan. To give or renew a plan, use the company in Companies & Users.</p>
      </div>
    </template>

    <div class="dash">
      <section class="kpis">
        <div v-for="k in kpis" :key="k.label" :class="['kpi', k.tone]">
          <span class="kpi-icon" v-html="icon(k.icon)"></span>
          <span class="kpi-label">{{ k.label }}</span>
          <strong>{{ k.value ?? 0 }}</strong>
          <small>{{ k.note }}</small>
        </div>
      </section>

      <div v-if="formOpen" class="pf-backdrop" @click="formOpen = false"></div>
      <div v-if="formOpen" class="bq-entry open pf-modal" role="dialog" aria-modal="true">
        <div class="bq-entry-head"><strong>{{ form.id ? 'Edit plan' : 'New plan' }}</strong><button type="button" class="bq-entry-close" @click="formOpen = false">Close</button></div>
        <form class="pf-form" @submit.prevent="save">
          <label>Plan name<input v-model="form.name" required placeholder="e.g. Starter"></label>
          <label v-if="form.quarterly">Price for 3 months (Rs)<input v-model="form.quarterly_price" type="number" min="0" step="0.01"></label>
          <template v-else>
            <label>Monthly price (Rs)<input v-model="form.monthly_price" type="number" min="0" step="0.01"></label>
            <label>Yearly price (Rs)<input v-model="form.yearly_price" type="number" min="0" step="0.01"></label>
          </template>
          <label>Free trial days<input v-model="form.trial_days" type="number" min="0"></label>
          <label>Users (0 = unlimited)<input v-model="form.user_limit" type="number" min="0"></label>
          <label>Branches (0 = unlimited)<input v-model="form.branch_limit" type="number" min="0"></label>
          <label>Warehouses (0 = unlimited)<input v-model="form.warehouse_limit" type="number" min="0"></label>
          <label>Invoices (0 = unlimited)<input v-model="form.invoice_limit" type="number" min="0"></label>
          <label>Status<select v-model="form.status"><option value="active">Active</option><option value="inactive">Inactive</option></select></label>
          <div class="pf-form-actions"><button type="submit" class="save">Save plan</button></div>
        </form>
      </div>

      <section class="panel">
        <p class="note">Monthly, Quarterly and Yearly prices and the free trial days here are what billiq.co.in shows. Change a price and the website follows within a few minutes. Make a plan Inactive to hide it on the website.</p>
        <div class="panel-head"><h2>Plans</h2><button type="button" class="mini" @click="openForm(null)">+ New plan</button></div>
        <div class="list">
          <div v-for="p in plans" :key="p.id" :class="['row', { off: p.status !== 'active' }]">
            <div class="main"><strong>{{ p.name }}</strong><small>{{ p.companies }} compan{{ p.companies === 1 ? 'y' : 'ies' }} on this plan</small></div>
            <div class="info">
              <small>{{ priceLine(p) }}</small>
              <small>Users {{ limit(p.user_limit) }} · Branches {{ limit(p.branch_limit) }} · Warehouses {{ limit(p.warehouse_limit) }} · Invoices {{ limit(p.invoice_limit) }}</small>
            </div>
            <div class="acts"><span :class="['tag', p.status === 'active' ? 'ok' : 'off']">{{ p.status }}</span><button type="button" class="mini" @click="openForm(p)">Edit</button></div>
          </div>
          <p v-if="!plans.length" class="empty">No plan yet. Add your first plan, e.g. Starter or Business.</p>
        </div>
      </section>

      <section class="panel">
        <div class="panel-head"><h2>Company subscriptions</h2><a href="/app/platform">Give or renew a plan</a></div>
        <div class="chip-row"><button v-for="c in chips" :key="c.value" type="button" :class="{ active: filter === c.value }" @click="filter = c.value">{{ c.label }}</button></div>
        <div class="list">
          <div v-for="r in rows" :key="r.id" class="row">
            <div class="main"><strong>{{ r.company }}</strong><small>{{ r.plan || '—' }} · {{ r.cycle }}</small></div>
            <div class="info">
              <small>{{ day(r.starts_at) }} to {{ day(r.ends_at) }}</small>
              <small v-if="r.days_left !== null" :class="{ bad: r.days_left <= 7 }">{{ left(r) }}</small>
            </div>
            <div class="acts"><span :class="['tag', r.status === 'active' ? 'ok' : r.status === 'trial' ? 'blue' : 'off']">{{ r.status }}</span><strong class="amt">{{ money(r.amount) }}</strong></div>
          </div>
          <p v-if="!rows.length" class="empty">No subscriptions yet. Open Companies & Users and use “Give plan”.</p>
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
.dash a{color:inherit;text-decoration:none}
.panel{min-width:0;padding:18px;background:#fff;border:1px solid #e3e9f2;border-radius:14px}
.panel h2{margin:0;font-size:16px;font-weight:800}
.panel-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px}
.panel-head>a{color:#2457d6;font-size:13px;font-weight:700}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px}
.kpi{display:grid;grid-template-columns:40px minmax(0,1fr);column-gap:12px;align-items:center;padding:18px;background:#fff;border:1px solid #e3e9f2;border-radius:14px}
.kpi-icon{grid-row:span 2;display:grid;place-items:center;width:40px;height:40px;border-radius:12px}
.kpi-icon :deep(svg){width:20px;height:20px}
.kpi-label{color:#667085;font-size:13px;font-weight:700}
.kpi strong{font-size:23px;font-weight:800;line-height:1.25}
.kpi small{grid-column:1/-1;margin-top:10px;color:#758197;font-size:12px}
.kpi.in .kpi-icon{color:#168757;background:#e7f7ef}.kpi.out .kpi-icon{color:#c4323d;background:#fdecee}.kpi.sale .kpi-icon{color:#2457d6;background:#eaf1ff}.kpi.buy .kpi-icon{color:#b45309;background:#fff3e0}
.note{margin:0 0 12px;padding:9px 12px;color:#1d4ed8;background:#eef4ff;border-radius:8px;font-size:13px}
.list{display:grid}
.row{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.4fr) auto;align-items:center;gap:14px;padding:14px 0;border-bottom:1px solid #eef2f7}
.row:last-child{border-bottom:0}
.row.off{opacity:.6}
.main,.info{display:grid;gap:3px;min-width:0}
.main strong{font-size:14px}
.row small{color:#758197;font-size:12px}
.row small.bad{color:#dc2626;font-weight:800}
.acts{display:flex;align-items:center;gap:10px;justify-content:flex-end}
.amt{font-size:13px}
.tag{display:inline-block;padding:2px 10px;border-radius:999px;font-size:11px;font-weight:800;text-transform:capitalize;color:#475569;background:#eef2f7}
.tag.ok{color:#168757;background:#eaf8f1}.tag.blue{color:#2457d6;background:#eaf1ff}.tag.off{color:#b91c1c;background:#fee2e2}
.mini{min-height:32px;padding:5px 12px;color:#344159;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font-size:12px;font-weight:750;cursor:pointer}
.mini:hover{border-color:#2457d6;color:#2457d6}
.chip-row{display:flex;gap:8px;margin-bottom:8px;overflow-x:auto}
.chip-row button{flex:0 0 auto;min-height:34px;padding:6px 14px;color:#344159;background:#fff;border:1px solid #d8e0eb;border-radius:999px;font-size:12px;font-weight:750;cursor:pointer}
.chip-row button.active{color:#fff;background:#142139;border-color:#142139}
.empty{margin:0;padding:18px 0;color:#758197;font-size:13px;text-align:center}
.pf-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;align-items:end}
.pf-form label{display:grid;gap:4px;color:#5f6d82;font-size:12px;font-weight:800}
.pf-form input,.pf-form select{min-height:38px;padding:8px 12px;color:#344159;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font-size:14px;font-weight:500}
.pf-form-actions{display:flex;align-items:end}
.pf-form-actions .save{min-height:38px;padding:8px 20px;color:#fff;background:#2457d6;border:1px solid #2457d6;border-radius:8px;font-weight:800;cursor:pointer}
@media (max-width:900px){.row{grid-template-columns:minmax(0,1fr)}.acts{justify-content:flex-start}}
@media (max-width:600px){.kpis{grid-template-columns:1fr}}
</style>
