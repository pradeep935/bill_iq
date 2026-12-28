<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { BarElement, CategoryScale, Chart as ChartJS, LinearScale, Tooltip } from 'chart.js';
import { Bar } from 'vue-chartjs';
import Layout from '../Layout.vue';

ChartJS.register(CategoryScale, LinearScale, BarElement, Tooltip);

const props = defineProps({
  page: { type: String, default: 'platform' },
  title: { type: String, default: 'Platform' },
  view: { type: String, default: 'companies' },
  stats: { type: Object, default: () => ({}) },
  companies: { type: Array, default: () => [] },
  followups_ready: { type: Boolean, default: true },
  plan_names: { type: Array, default: () => [] },
  chart: { type: Object, default: () => ({ labels: [], signups: [] }) },
});
const q = ref('');
const filter = ref('all');
const isCrm = computed(() => props.view === 'crm');
const todayStr = new Date().toISOString().slice(0, 10);
const due = computed(() => props.companies.filter((c) => c.next_follow_up && String(c.next_follow_up).slice(0, 10) <= todayStr && !['converted', 'lost'].includes(c.stage)));
const stageCount = (s) => props.companies.filter((c) => c.stage === s).length;
const stages = ['new', 'contacted', 'interested', 'demo', 'converted', 'lost'];
const chips = computed(() => isCrm.value
  ? [{ value: 'all', label: `All ${props.companies.length}` }, { value: 'due', label: `Due ${due.value.length}` }, ...stages.map((s) => ({ value: s, label: `${s[0].toUpperCase()}${s.slice(1)} ${stageCount(s)}` }))]
  : [{ value: 'all', label: 'All' }, { value: 'expiring', label: `Plan expiring ${expiring.value.length}` }, { value: 'noplan', label: 'No plan' }, { value: 'suspended', label: 'Suspended' }]);
const day = (v) => (v ? String(v).slice(0, 10) : '-');
const digits = (v) => String(v || '').replace(/\D+/g, '');

const expiring = computed(() => props.companies.filter((c) => c.days_left !== null && c.days_left <= 30));
const rows = computed(() => {
  const t = q.value.trim().toLowerCase();
  let list = props.companies.filter((c) => !t || [c.name, c.gstin, c.email, c.phone, c.owner?.email, c.owner?.name].some((v) => String(v || '').toLowerCase().includes(t)));
  if (filter.value === 'expiring') list = list.filter((c) => c.days_left !== null && c.days_left <= 30);
  else if (filter.value === 'noplan') list = list.filter((c) => c.days_left === null);
  else if (filter.value === 'suspended') list = list.filter((c) => c.suspended);
  else if (stages.includes(filter.value)) list = list.filter((c) => c.stage === filter.value);
  if (filter.value === 'expiring') list = [...list].sort((a, b) => a.days_left - b.days_left);
  if (filter.value === 'due') list = list.filter((c) => due.value.includes(c));
  if (isCrm.value) list = [...list].sort((a, b) => String(a.next_follow_up || '9999').localeCompare(String(b.next_follow_up || '9999')));
  return list;
});
const tiles = computed(() => isCrm.value ? [
  ['Total leads', props.companies.length],
  ['New (not contacted)', stageCount('new')],
  ['Interested / demo', stageCount('interested') + stageCount('demo')],
  ['Follow-up due', due.value.length],
  ['Converted', stageCount('converted')],
] : [
  ['Companies', props.stats.companies],
  ['Total users', props.stats.users],
  ['Active users', props.stats.active_users],
  ['New this month', props.stats.new_companies_month],
  ['Plan expiring (30 days)', expiring.value.length],
]);
const left = (c) => (c.days_left === null ? '' : c.days_left < 0 ? `expired ${-c.days_left}d ago` : `${c.days_left} days left`);

// Add / edit company
const form = reactive({ id: null, name: '', gstin: '', phone: '', email: '' });
const formOpen = ref(false);
const exOpen = ref(false);
// Users of one company: the super admin decides who may log in from a plain browser tab.
const usOpen = ref(false);
const usId = ref(null);
const usCompany = computed(() => props.companies.find((c) => c.id === usId.value) || null);
const openUsers = (c) => { closePanels(); usId.value = c.id; usOpen.value = true; scrollTop(); };
const setBrowserLogin = (u, allowed) => {
  router.post(`/app/platform/users/${u.id}/browser-login`, { allowed }, { preserveScroll: true });
};
const ex = reactive({ company: null, days: 7 });
// Online store of one company: given, taken back and limited here only.
const osOpen = ref(false);
const storeThemes = { fresh: 'Fresh', classic: 'Classic', style: 'Style', living: 'Home & Living', beauty: 'Beauty' };
const os = reactive({ company: null, enabled: true, expires_on: '', products: '', themes: [], domain: '' });
const openStore = (c) => {
  closePanels();
  const saved = c.online_store || {};
  Object.assign(os, { company: c, enabled: Boolean(saved.enabled), expires_on: saved.expires_on || '', products: saved.products || '', themes: [...(saved.themes || Object.keys(storeThemes))], domain: saved.domain || '' });
  osOpen.value = true;
  scrollTop();
};
const saveStore = () => router.put(`/app/platform/companies/${os.company.id}/online-store`, { enabled: os.enabled, expires_on: os.expires_on || null, products: os.products || null, themes: os.themes, domain: os.domain || null }, {
  preserveScroll: true, onSuccess: () => { osOpen.value = false; }, onError: (e) => window.alert(Object.values(e)[0]),
});
const closePanels = () => { osOpen.value = false; usOpen.value = false; exOpen.value = false; formOpen.value = false; plOpen.value = false; fuOpen.value = false; };
const scrollTop = () => {};
const anyOpen = () => osOpen.value || usOpen.value || exOpen.value || formOpen.value || plOpen.value || fuOpen.value;
const onEsc = (e) => { if (e.key === 'Escape' && anyOpen()) closePanels(); };
onMounted(() => window.addEventListener('keydown', onEsc));
onBeforeUnmount(() => window.removeEventListener('keydown', onEsc));
const openForm = (c) => {
  Object.assign(form, c ? { id: c.id, name: c.name, gstin: c.gstin || '', phone: c.phone || '', email: c.email || '' } : { id: null, name: '', gstin: '', phone: '', email: '' });
  closePanels();
  formOpen.value = true;
  scrollTop();
};
const saveForm = () => {
  const body = { name: form.name, gstin: form.gstin, phone: form.phone, email: form.email };
  const opts = { preserveScroll: true, onSuccess: () => { formOpen.value = false; } };
  if (form.id) router.put(`/app/platform/companies/${form.id}`, body, opts);
  else router.post('/app/platform/companies', body, opts);
};
const toggle = (c) => {
  const action = c.suspended ? 'activate' : 'suspend';
  if (!window.confirm(`${action === 'suspend' ? 'Suspend' : 'Activate'} ${c.name}? ${action === 'suspend' ? 'Their users will not be able to log in.' : ''}`)) return;
  router.post(`/app/platform/companies/${c.id}/status`, { action }, { preserveScroll: true });
};

// Plan
const pl = reactive({ company: null, name: '', billing_cycle: 'yearly', starts_at: '', ends_at: '', amount: '' });
const plOpen = ref(false);
const iso = (d) => d.toISOString().slice(0, 10);
const addDays = (start, cycle) => {
  const d = new Date(start || Date.now());
  if (cycle === 'trial') d.setDate(d.getDate() + 14);
  else if (cycle === 'monthly') d.setMonth(d.getMonth() + 1);
  else d.setFullYear(d.getFullYear() + 1);
  return iso(d);
};
const openPlan = (c) => {
  // Renewing starts from the old end date when it is still ahead.
  const base = c.plan_ends && c.days_left > 0 ? String(c.plan_ends).slice(0, 10) : iso(new Date());
  Object.assign(pl, { company: c, name: c.plan || '', billing_cycle: c.plan ? 'yearly' : 'trial', starts_at: base, ends_at: addDays(base, c.plan ? 'yearly' : 'trial'), amount: '' });
  closePanels();
  plOpen.value = true;
  scrollTop();
};
const planCycle = () => { pl.ends_at = addDays(pl.starts_at, pl.billing_cycle); };
const savePlan = () => {
  router.post(`/app/platform/companies/${pl.company.id}/plan`, { name: pl.name, billing_cycle: pl.billing_cycle, starts_at: pl.starts_at, ends_at: pl.ends_at, amount: pl.amount || 0 }, { preserveScroll: true, onSuccess: () => { plOpen.value = false; } });
};

const openExtend = (c) => { closePanels(); Object.assign(ex, { company: c, days: 7 }); exOpen.value = true; scrollTop(); };
const saveExtend = () => {
  router.post(`/app/platform/companies/${ex.company.id}/extend`, { days: Number(ex.days) }, { preserveScroll: true, onSuccess: () => { exOpen.value = false; } });
};

// Follow-up
const fu = reactive({ company: null, channel: 'note', stage: 'contacted', note: '', next_follow_up_at: '' });
const history = ref([]);
const fuOpen = ref(false);
const openFollow = async (c, channel = 'note') => {
  Object.assign(fu, { company: c, channel, stage: c.stage === 'new' ? 'contacted' : c.stage, note: '', next_follow_up_at: '' });
  closePanels();
  fuOpen.value = true;
  scrollTop();
  history.value = [];
  try {
    const r = await fetch(`/app/platform/companies/${c.id}/followups`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    history.value = (await r.json()).rows || [];
  } catch (e) { /* history is optional */ }
};
const saveFollow = () => {
  router.post(`/app/platform/companies/${fu.company.id}/followups`, { channel: fu.channel, stage: fu.stage, note: fu.note, next_follow_up_at: fu.next_follow_up_at || null }, { preserveScroll: true, onSuccess: () => { fuOpen.value = false; } });
};
const message = (c) => `Hello ${c.owner?.name || c.name}, this is BillIQ. Thank you for trying BillIQ. How is it going? Can we help you set up your billing and stock?`;
const whatsapp = (c) => {
  const n = digits(c.phone);
  if (!n) return;
  window.open(`https://wa.me/${n.length === 10 ? '91' + n : n}?text=${encodeURIComponent(message(c))}`, '_blank');
  openFollow(c, 'whatsapp');
};
const mail = (c) => {
  const to = c.owner?.email || c.email;
  if (!to) return;
  window.location.href = `mailto:${to}?subject=${encodeURIComponent('BillIQ - how can we help?')}&body=${encodeURIComponent(message(c))}`;
  openFollow(c, 'email');
};

const menu = ref(null);
const run = (fn) => { menu.value = null; fn(); };
const closeMenu = () => { menu.value = null; };
onMounted(() => document.addEventListener('click', closeMenu));
onBeforeUnmount(() => document.removeEventListener('click', closeMenu));
const noPlan = computed(() => props.companies.filter((c) => c.days_left === null));
const suspended = computed(() => props.companies.filter((c) => c.suspended));
const kpis = computed(() => isCrm.value ? [
  { tone: 'sale', icon: 'building', label: 'Total leads', value: props.companies.length, note: 'all website signups' },
  { tone: 'buy', icon: 'spark', label: 'Not contacted', value: stageCount('new'), note: 'still at stage New' },
  { tone: 'in', icon: 'bell', label: 'Follow-up due', value: due.value.length, note: 'today or overdue' },
  { tone: 'in', icon: 'check', label: 'Converted', value: stageCount('converted'), note: 'became customers' },
] : [
  { tone: 'sale', icon: 'building', label: 'Companies', value: props.stats.companies, note: `${props.stats.new_companies_month || 0} new this month` },
  { tone: 'in', icon: 'users', label: 'Total users', value: props.stats.users, note: `${props.stats.active_users || 0} active` },
  { tone: 'buy', icon: 'clock', label: 'Plan expiring', value: expiring.value.length, note: 'within 30 days or expired' },
  { tone: 'out', icon: 'ban', label: 'No plan', value: noPlan.value.length, note: `${suspended.value.length} suspended` },
]);
const pending = computed(() => [
  { key: 'due', count: due.value.length, label: 'Follow-ups due', hint: 'Call or message these leads today', f: 'due' },
  { key: 'exp', count: expiring.value.length, label: 'Plans expiring or expired', hint: 'Renew before they stop', f: 'expiring' },
  { key: 'np', count: noPlan.value.length, label: 'Companies without a plan', hint: 'Give a trial or a plan', f: 'noplan' },
  { key: 'new', count: stageCount('new'), label: 'Leads not contacted yet', hint: 'Start with a WhatsApp', f: 'new' },
]);
const pendingShown = computed(() => pending.value.filter((p) => (isCrm.value ? ['due', 'new'] : ['due', 'exp', 'np']).includes(p.key)));
const recent = computed(() => [...props.companies].sort((a, b) => String(b.created_at || '').localeCompare(String(a.created_at || ''))).slice(0, 6));
const barData = computed(() => ({ labels: props.chart.labels || [], datasets: [{ label: 'New companies', data: props.chart.signups || [], backgroundColor: '#2457d6', borderRadius: 4, maxBarThickness: 28 }] }));
const hasChart = computed(() => (props.chart.signups || []).some((v) => Number(v) > 0));
const barOptions = { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, ticks: { precision: 0 } }, x: { grid: { display: false } } } };
const paths = {
  building: '<path d="M6 22V4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v18"/><path d="M6 12H4a2 2 0 0 0-2 2v8h20v-8a2 2 0 0 0-2-2h-2"/><path d="M10 6h4M10 10h4M10 14h4"/>',
  users: '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
  clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
  ban: '<circle cx="12" cy="12" r="9"/><path d="m5.6 5.6 12.8 12.8"/>',
  spark: '<path d="M12 3v4M12 17v4M3 12h4M17 12h4M6 6l2.5 2.5M15.5 15.5 18 18M18 6l-2.5 2.5M8.5 15.5 6 18"/>',
  bell: '<path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/><path d="M18 8a6 6 0 0 0-12 0c0 7-3 8-3 8h18s-3-1-3-8"/>',
  check: '<circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>',
  cloud: '<path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/>',
};
const icon = (n) => `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${paths[n] || paths.building}</svg>`;
const pick = (f) => { filter.value = f; document.getElementById('pf-list')?.scrollIntoView({ behavior: 'smooth' }); };
</script>
<template>
  <Layout :page="page" :title="title">
    <template #topbar-title>
      <div class="bill-page-title">
        <span>{{ isCrm ? 'CRM' : 'PLATFORM' }}</span>
        <h1>{{ isCrm ? 'Leads & Follow-ups' : 'Companies & Users' }}</h1>
        <p>{{ isCrm ? 'Every website signup is a lead. Contact them on WhatsApp or email and track the stage.' : 'All companies on Bill IQ with their users and plans. Customer business data is not shown here.' }}</p>
      </div>
    </template>

    <div class="dash">
      <section class="kpis" aria-label="Platform summary">
        <div v-for="k in kpis" :key="k.label" :class="['kpi', k.tone]">
          <span class="kpi-icon" v-html="icon(k.icon)"></span>
          <span class="kpi-label">{{ k.label }}</span>
          <strong>{{ k.value ?? 0 }}</strong>
          <small>{{ k.note }}</small>
        </div>
      </section>

      <p v-if="!followups_ready" class="warn">Follow-up table is not created yet, so follow-ups cannot be saved. Run the SQL once.</p>


      <div v-if="anyOpen()" class="pf-backdrop" @click="closePanels"></div>
      <div v-if="formOpen" class="bq-entry open pf-modal" role="dialog" aria-modal="true">
        <div class="bq-entry-head"><strong>{{ form.id ? 'Edit company' : (isCrm ? 'Add lead' : 'Add company') }}</strong><button type="button" class="bq-entry-close" @click="formOpen = false">Close</button></div>
        <form class="pf-form" @submit.prevent="saveForm">
          <label>Company name<input v-model="form.name" required></label>
          <label>GSTIN<input v-model="form.gstin"></label>
          <label>Phone<input v-model="form.phone"></label>
          <label>Email<input v-model="form.email" type="email"></label>
          <div class="pf-form-actions"><button type="submit" class="save">Save</button></div>
        </form>
      </div>

      <div v-if="plOpen" class="bq-entry open pf-modal" role="dialog" aria-modal="true">
        <div class="bq-entry-head"><strong>{{ pl.company?.plan ? 'Renew plan' : 'Give plan' }}: {{ pl.company?.name }}</strong><button type="button" class="bq-entry-close" @click="plOpen = false">Close</button></div>
        <form class="pf-form" @submit.prevent="savePlan">
          <label>Plan name<input v-model="pl.name" list="pf-plans" required placeholder="e.g. Starter"></label>
          <datalist id="pf-plans"><option v-for="n in plan_names" :key="n" :value="n" /></datalist>
          <label>Type
            <select v-model="pl.billing_cycle" @change="planCycle"><option value="trial">Free trial (14 days)</option><option value="monthly">Monthly</option><option value="yearly">Yearly</option></select>
          </label>
          <label>Starts<input v-model="pl.starts_at" type="date" required @change="planCycle"></label>
          <label>Ends<input v-model="pl.ends_at" type="date" required></label>
          <label>Amount (Rs)<input v-model="pl.amount" type="number" min="0" step="0.01"></label>
          <div class="pf-form-actions"><button type="submit" class="save">Save plan</button></div>
        </form>
      </div>

      <div v-if="osOpen && os.company" class="bq-entry open pf-modal" role="dialog" aria-modal="true">
        <div class="bq-entry-head"><strong>Online store: {{ os.company.name }}</strong><button type="button" class="bq-entry-close" @click="osOpen = false">Close</button></div>
        <p class="ex-note">Turning it off closes the public store and hides it from the company's menu. Its settings and orders are kept. <a v-if="os.company.online_store?.link" :href="os.company.online_store.link" target="_blank" rel="noopener">Open the store</a></p>
        <form class="pf-form" @submit.prevent="saveStore">
          <label>Store<select v-model="os.enabled"><option :value="true">On</option><option :value="false">Off</option></select></label>
          <label>Valid until (empty: no end date)<input v-model="os.expires_on" type="date"></label>
          <label>Products allowed online (empty: no limit)<input v-model="os.products" type="number" min="1" step="1"></label>
          <div class="pf-themes" role="group" aria-label="Themes allowed"><span>Themes allowed</span><label v-for="(label, key) in storeThemes" :key="key"><input v-model="os.themes" type="checkbox" :value="key"> {{ label }}</label></div>
          <label class="wide">Own web address (optional)<input v-model.trim="os.domain" type="text" inputmode="url" placeholder="www.theirshop.com" autocomplete="off"></label>
          <details class="os-guide">
            <summary>How to give this shop its own web address</summary>
            <ol>
              <li>Ask the client for the domain they own, for example www.theirshop.com.</li>
              <li>In the hosting panel (Hostinger hPanel) add that domain to the same site as Bill IQ and switch its SSL (https) on.</li>
              <li>The client points the domain to Bill IQ's server at their domain company (the DNS record your hosting panel shows).</li>
              <li>Wait until the domain opens. This can take a few hours.</li>
              <li>Only then type the address above and press Save. Open it and place a test order.</li>
            </ol>
            <p>If it does not open, clear the box and Save. The normal link (<b>/store/their-name</b>) keeps working all the time. The address cannot be one that Bill IQ or another company already uses.</p>
          </details>
          <div class="pf-form-actions"><button type="submit" class="save" :disabled="!os.themes.length">Save online store</button></div>
        </form>
      </div>

      <div v-if="usOpen && usCompany" class="bq-entry open pf-modal" role="dialog" aria-modal="true">
        <div class="bq-entry-head"><strong>Browser login: {{ usCompany.name }}</strong><button type="button" class="bq-entry-close" @click="usOpen = false">Close</button></div>
        <p class="ex-note">By default users must log in inside the installed Bill IQ app. Switch on "Allow browser" only for a user who may log in from a normal browser tab.</p>
        <p v-if="!usCompany.browser_login_ready" class="warn">Run the browser_login_allowed SQL on the database first.</p>
        <p v-if="!usCompany.team.length" class="ex-note">No users in this company.</p>
        <label v-for="u in usCompany.team" :key="u.id" class="us-row">
          <span><b>{{ u.name }}</b> <small>{{ u.email }}</small></span>
          <span class="us-switch">
            <input type="checkbox" :checked="u.browser_login" :disabled="!usCompany.browser_login_ready" @change="setBrowserLogin(u, $event.target.checked)">
            Allow browser
          </span>
        </label>
      </div>

      <div v-if="exOpen" class="bq-entry open pf-modal" role="dialog" aria-modal="true">
        <div class="bq-entry-head"><strong>Add days: {{ ex.company?.name }}</strong><button type="button" class="bq-entry-close" @click="exOpen = false">Close</button></div>
        <p class="ex-note">Now: {{ ex.company?.plan ? `${ex.company.plan} till ${day(ex.company.plan_ends)}` : 'no plan yet' }}. The days are added to the end date, or from today if it has already ended.</p>
        <form class="pf-form" @submit.prevent="saveExtend">
          <div class="chip-row">
            <button v-for="d in [7, 14, 30, 90]" :key="d" type="button" :class="{ active: Number(ex.days) === d }" @click="ex.days = d">+{{ d }} days</button>
          </div>
          <label>Or type days<input v-model="ex.days" type="number" min="1" max="3650" required></label>
          <div class="pf-form-actions"><button type="submit" class="save">Add days</button></div>
        </form>
      </div>

      <div v-if="fuOpen" class="bq-entry open pf-modal" role="dialog" aria-modal="true">
        <div class="bq-entry-head"><strong>Follow-up: {{ fu.company?.name }}</strong><button type="button" class="bq-entry-close" @click="fuOpen = false">Close</button></div>
        <form class="pf-form" @submit.prevent="saveFollow">
          <label>Contacted by
            <select v-model="fu.channel"><option value="whatsapp">WhatsApp</option><option value="email">Email</option><option value="call">Call</option><option value="note">Note only</option></select>
          </label>
          <label>Lead stage
            <select v-model="fu.stage"><option v-for="s in stages" :key="s" :value="s">{{ s }}</option></select>
          </label>
          <label>Next follow-up date<input v-model="fu.next_follow_up_at" type="date"></label>
          <label class="wide">Note<textarea v-model="fu.note" rows="2" placeholder="What did they say?"></textarea></label>
          <div class="pf-form-actions"><button type="submit" class="save">Save follow-up</button></div>
        </form>
        <div v-if="history.length" class="hist">
          <b>History</b>
          <p v-for="h in history" :key="h.id"><span>{{ day(h.created_at) }} · {{ h.channel }} · {{ h.stage }}</span>{{ h.note }}</p>
        </div>
      </div>

      <section id="pf-list" class="panel">
        <div class="panel-head"><h2>{{ isCrm ? 'All leads' : 'All companies' }}</h2><button type="button" class="add-main" @click="openForm(null)">{{ isCrm ? '+ Add lead' : '+ Add company' }}</button></div>
        <input v-model="q" type="search" class="search" placeholder="Search company, owner, phone or GSTIN" aria-label="Search">
        <div class="chip-row">
          <button v-for="chip in chips" :key="chip.value" type="button" :class="{ active: filter === chip.value }" @click="filter = chip.value">{{ chip.label }}</button>
        </div>

        <div class="co-list" :class="{ crm: isCrm }">
          <div class="co co-head" aria-hidden="true">
            <span>{{ isCrm ? 'Lead' : 'Company' }}</span><span>Contact</span>
            <span>{{ isCrm ? 'Last contact' : 'Plan' }}</span><span>{{ isCrm ? 'Stage' : 'Usage' }}</span><span></span>
          </div>
          <div v-for="c in rows" :key="c.id" :class="['co', { off: c.suspended }]">
            <div class="co-name">
              <span class="avatar">{{ (c.name || '?').trim().charAt(0).toUpperCase() }}</span>
              <span class="co-name-text">
                <strong>{{ c.name }}</strong>
                <small>{{ c.gstin ? 'GSTIN ' + c.gstin : 'Joined ' + day(c.created_at) }}</small>
                <span v-if="c.suspended" class="tag off">Suspended</span>
                <span v-if="!isCrm && c.online_store?.live" class="tag store-on">Online store on</span>
              </span>
            </div>
            <div class="co-cell">
              <b>{{ c.owner?.name || '—' }}</b>
              <small v-if="c.owner?.email || c.email">{{ c.owner?.email || c.email }}</small>
              <small v-if="c.phone">{{ c.phone }}</small>
            </div>
            <div v-if="!isCrm" class="co-cell">
              <span :class="['plan-badge', c.plan_status === 'trial' ? 'trial' : c.plan ? 'paid' : 'none']">{{ c.plan_status === 'trial' ? 'Trial' : c.plan ? 'Active' : 'No plan' }}</span>
              <b v-if="c.plan">{{ c.plan }}</b>
              <small v-if="c.plan_ends">till {{ day(c.plan_ends) }}<template v-if="c.days_left !== null"> · <em :class="{ bad: c.days_left <= 7 }">{{ left(c) }}</em></template></small>
              <small v-else>Give a trial or plan</small>
            </div>
            <div v-else class="co-cell">
              <b>{{ c.last_contact ? day(c.last_contact) : 'Not contacted' }}</b>
              <small v-if="c.last_channel">via {{ c.last_channel }}</small>
              <small v-if="c.next_follow_up" :class="{ bad: String(c.next_follow_up).slice(0, 10) <= todayStr }">Next: {{ day(c.next_follow_up) }}</small>
            </div>
            <div v-if="!isCrm" class="co-cell">
              <b>{{ c.users }} user{{ c.users === 1 ? '' : 's' }}</b>
              <small>{{ c.invoices }} bills</small>
              <small v-if="c.last_invoice_at">last {{ day(c.last_invoice_at) }}</small>
            </div>
            <div v-else class="co-cell"><span :class="['tag', 'st-' + c.stage]">{{ c.stage }}</span></div>
            <div class="co-actions">
              <button type="button" class="mini wa" :disabled="!c.phone" :title="c.phone ? 'Message on WhatsApp' : 'No mobile number'" @click="whatsapp(c)">WhatsApp</button>
              <div class="menu-wrap">
                <button type="button" class="mini menu-btn" :aria-expanded="menu === c.id" @click.stop="menu = menu === c.id ? null : c.id">Actions <span aria-hidden="true">▾</span></button>
                <div v-if="menu === c.id" class="menu" @click.stop>
                  <button type="button" :disabled="!(c.owner?.email || c.email)" @click="run(() => mail(c))">Send email</button>
                  <button type="button" @click="run(() => openFollow(c))">Follow-up / note</button>
                  <hr>
                  <button type="button" @click="run(() => openUsers(c))">Users &amp; browser login</button>
                  <button type="button" @click="run(() => openStore(c))">Online store: {{ c.online_store?.live ? 'On' : 'Off' }}</button>
                  <button type="button" @click="run(() => openExtend(c))">Extend days</button>
                  <button type="button" @click="run(() => openPlan(c))">{{ c.plan ? 'Renew plan' : 'Give plan' }}</button>
                  <hr>
                  <button type="button" @click="run(() => openForm(c))">Edit details</button>
                  <button type="button" :class="c.suspended ? 'ok' : 'danger'" @click="run(() => toggle(c))">{{ c.suspended ? 'Activate company' : 'Suspend company' }}</button>
                </div>
              </div>
            </div>
          </div>
          <p v-if="!rows.length" class="empty">No companies found.</p>
        </div>
      </section>

      <h2 class="ov-title">Overview</h2>
      <div class="columns">
        <section class="panel">
          <div class="panel-head">
            <h2>Needs attention</h2>
            <em :class="{ clear: !pendingShown.some((p) => p.count) }">{{ pendingShown.some((p) => p.count) ? 'Action needed' : 'All clear' }}</em>
          </div>
          <div class="pending-list">
            <button v-for="p in pendingShown" :key="p.key" type="button" :class="['pending-row', { done: !p.count }]" @click="pick(p.f)">
              <b>{{ p.count }}</b>
              <span><strong>{{ p.label }}</strong><small>{{ p.count ? p.hint : 'Nothing pending' }}</small></span>
              <i aria-hidden="true">›</i>
            </button>
          </div>
        </section>

        <section class="panel">
          <div class="panel-head"><h2>Latest signups</h2><a href="/app/platform?view=crm">All leads</a></div>
          <ul v-if="recent.length" class="sales-list">
            <li v-for="c in recent" :key="c.id">
              <span class="sale-main"><strong>{{ c.name }}</strong><small>{{ c.owner?.name || '—' }} · {{ day(c.created_at) }}</small></span>
              <span class="sale-money"><span :class="['tag', 'st-' + c.stage]">{{ c.stage }}</span></span>
              <button type="button" class="mini wa" :disabled="!c.phone" @click="whatsapp(c)">WhatsApp</button>
            </li>
          </ul>
          <p v-else class="empty">No companies yet.</p>
        </section>
      </div>

      <section v-if="!isCrm" class="panel">
        <div class="panel-head"><h2>New companies</h2><span class="legend"><i class="sales"></i>Signups · last 6 months</span></div>
        <div v-if="hasChart" class="chart"><Bar :data="barData" :options="barOptions" /></div>
        <p v-else class="empty">No new companies in the last 6 months.</p>
      </section>

    </div>
  </Layout>
</template>

<style scoped>
.ov-title{margin:6px 2px 0;font-size:13px;letter-spacing:.08em;text-transform:uppercase;color:#5f6d82}
.add-main{border:0;border-radius:8px;background:#2457d6;color:#fff;font-weight:800;font-size:13px;padding:9px 14px;cursor:pointer}
.add-main:hover{background:#1d49b8}
.tag.store-on{background:#e3f6ec;color:#0f7a4a}

.pf-backdrop{position:fixed;inset:0;z-index:999;background:rgba(15,23,42,.45);animation:pf-fade .2s ease-out}
.pf-modal{position:fixed!important;z-index:1000;top:0;right:0;bottom:0;left:auto;transform:none;width:min(480px,100vw);height:100vh;max-height:none;overflow:auto;margin:0!important;border-radius:0;border:0;background:#fff;padding:0 20px 20px!important;box-shadow:-12px 0 40px rgba(15,23,42,.25);animation:pf-in .22s ease-out}
.pf-modal .bq-entry-head{position:sticky;top:0;z-index:2;background:#fff;margin:0 -20px 14px;padding:16px 20px;border-bottom:1px solid #e6ebf3}
.pf-modal .pf-form{grid-template-columns:1fr}
.pf-modal .pf-form-actions{position:sticky;bottom:-20px;z-index:2;background:#fff;margin:8px -20px -20px;padding:12px 20px;border-top:1px solid #e6ebf3}
.pf-modal .pf-form-actions .save{width:100%}
@keyframes pf-in{from{transform:translateX(36px);opacity:0}to{transform:none;opacity:1}}
@keyframes pf-fade{from{opacity:0}to{opacity:1}}

.dash{display:grid;gap:16px;padding-bottom:150px;color:#17233b}
.dash a{color:inherit;text-decoration:none}
.panel{min-width:0;padding:18px;background:#fff;border:1px solid #e3e9f2;border-radius:14px}
.panel h2{margin:0;font-size:16px;font-weight:800}
.panel>h2{margin-bottom:14px}
.panel-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px}
.panel-head>a{color:#2457d6;font-size:13px;font-weight:700}
.panel-head em{padding:3px 10px;color:#b54708;background:#fff4e5;border-radius:999px;font-size:12px;font-style:normal;font-weight:700}
.panel-head em.clear{color:#168757;background:#eaf8f1}
.warn{margin:0;padding:9px 12px;color:#b91c1c;background:#fef2f2;border-radius:8px;font-size:13px}

.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px}
.kpi{display:grid;grid-template-columns:40px minmax(0,1fr);column-gap:12px;align-items:center;padding:18px;background:#fff;border:1px solid #e3e9f2;border-radius:14px}
.kpi-icon{grid-row:span 2;display:grid;place-items:center;width:40px;height:40px;border-radius:12px}
.kpi-icon :deep(svg){width:20px;height:20px}
.kpi-label{color:#667085;font-size:13px;font-weight:700}
.kpi strong{font-size:23px;font-weight:800;line-height:1.25}
.kpi small{grid-column:1/-1;margin-top:10px;color:#758197;font-size:12px}
.kpi.in .kpi-icon{color:#168757;background:#e7f7ef}
.kpi.out .kpi-icon{color:#c4323d;background:#fdecee}
.kpi.sale .kpi-icon{color:#2457d6;background:#eaf1ff}
.kpi.buy .kpi-icon{color:#b45309;background:#fff3e0}

.actions-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:10px}
.action{display:grid;justify-items:center;gap:8px;padding:14px 8px;background:#fff;border:1px solid #e3e9f2;border-radius:12px;font-size:13px;font-weight:700;text-align:center;cursor:pointer;transition:border-color .15s,background .15s}
.action:hover{border-color:#2457d6;background:#f5f8ff}
.action span{display:grid;place-items:center;width:42px;height:42px;color:#2457d6;background:#eaf1ff;border-radius:50%}
.action span :deep(svg){width:21px;height:21px}
.action.active{border-color:#2457d6;background:#eaf1ff;box-shadow:0 0 0 2px rgba(36,87,214,.18);color:#1d49b8}
.action.active span{color:#fff;background:#2457d6}
.action.sale{color:#fff;background:#2457d6;border-color:#2457d6}.action.sale:hover{background:#1d49b8}.action.sale span{color:#2457d6;background:#fff}

.columns{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;align-items:stretch}
.pending-list{display:grid;gap:8px}
.pending-row{display:grid;grid-template-columns:52px minmax(0,1fr) 12px;align-items:center;gap:10px;padding:10px 12px;background:#fff;border:1px solid #e8edf5;border-radius:10px;text-align:left;cursor:pointer}
.pending-row:hover{border-color:#2457d6;background:#f5f8ff}
.pending-row b{color:#b54708;font-size:17px;font-weight:800;text-align:center}
.pending-row span{display:grid}
.pending-row strong{font-size:13px}
.pending-row small{color:#758197;font-size:11px}
.pending-row i{color:#98a2b3;font-size:18px;font-style:normal}
.pending-row.done b{color:#168757}

.sales-list{margin:0;padding:0;list-style:none}
.sales-list li{display:grid;grid-template-columns:minmax(0,1fr) auto auto;align-items:center;gap:12px;padding:11px 0;border-bottom:1px solid #eef2f7}
.sales-list li:last-child{border-bottom:0}
.sale-main{display:grid;min-width:0}
.sale-main strong{overflow:hidden;font-size:13px;text-overflow:ellipsis;white-space:nowrap}
.sale-main small{color:#758197;font-size:11px}
.sale-money{display:grid;justify-items:end;gap:3px;font-size:13px}
.tag{display:inline-block;padding:2px 8px;color:#475569;background:#eef2f7;border-radius:999px;font-size:10px;font-weight:800;text-transform:capitalize}
.tag.st-converted{color:#168757;background:#eaf8f1}.tag.st-interested,.tag.st-demo{color:#2457d6;background:#eaf1ff}.tag.st-contacted{color:#b54708;background:#fff4e5}.tag.st-lost,.tag.off{color:#b91c1c;background:#fee2e2}

.chart{height:240px}
.legend{display:flex;align-items:center;gap:6px;color:#667085;font-size:12px}
.legend i{width:10px;height:10px;border-radius:3px}.legend i.sales{background:#2457d6}

.search{width:100%;min-height:42px;margin-bottom:10px;padding:8px 12px;color:#344159;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font-size:14px}
.chip-row{display:flex;gap:8px;margin-bottom:8px;padding-bottom:2px;overflow-x:auto}
.chip-row button{flex:0 0 auto;min-height:34px;padding:6px 14px;color:#344159;background:#fff;border:1px solid #d8e0eb;border-radius:999px;font-size:12px;font-weight:750;cursor:pointer}
.chip-row button.active{color:#fff;background:#142139;border-color:#142139}

.co-list{display:grid}
.co{display:grid;grid-template-columns:minmax(0,1.3fr) minmax(0,1.8fr) minmax(0,1.1fr) minmax(0,.8fr) 215px;align-items:center;gap:16px;padding:16px 8px;border-bottom:1px solid #eef2f7}
.co-list.crm .co{grid-template-columns:minmax(0,1.3fr) minmax(0,1.8fr) minmax(0,1.1fr) minmax(0,.7fr) 215px}
.co:not(.co-head):hover{background:#f8fbff}
.co:last-child{border-bottom:0}
.co.off{opacity:.65}
.co-head{padding:6px 8px 8px;color:#8592ad;font-size:11px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;border-bottom:1px solid #e3e9f2}
.co-name{display:flex;align-items:center;gap:12px;min-width:0}
.avatar{display:grid;place-items:center;flex:0 0 40px;width:40px;height:40px;color:#2457d6;background:#eaf1ff;border-radius:12px;font-size:16px;font-weight:800}
.co-name-text{display:grid;gap:2px;min-width:0}
.co-name-text strong{font-size:14px;overflow-wrap:anywhere}
.co-cell{display:grid;gap:3px;justify-items:start;min-width:0}
.co-cell b{font-size:13px;font-weight:700;overflow-wrap:anywhere}
.co small{color:#758197;font-size:12px;overflow-wrap:anywhere}
.co small.bad,.co small em.bad{color:#dc2626;font-weight:800}
.co small em{font-style:normal}
.plan-badge{display:inline-block;padding:3px 10px;border-radius:999px;font-size:11px;font-weight:800}
.plan-badge.trial{color:#b45309;background:#fff3e0}.plan-badge.paid{color:#168757;background:#eaf8f1}.plan-badge.none{color:#64748b;background:#eef2f7}

.co-actions{display:flex;align-items:center;gap:8px;justify-content:flex-end}
.mini{min-height:32px;padding:5px 12px;color:#344159;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font-size:12px;font-weight:750;cursor:pointer}
.mini:hover{border-color:#2457d6;color:#2457d6}
.mini:disabled{opacity:.45;cursor:not-allowed}
.mini.wa{color:#fff;background:#16a34a;border-color:#16a34a}.mini.wa:disabled{background:#cbd5e1;border-color:#cbd5e1}
.menu-wrap{position:relative}
.menu-btn span{margin-left:4px;font-size:10px}
.menu{position:absolute;right:0;top:calc(100% + 6px);z-index:30;display:grid;min-width:190px;padding:6px;background:#fff;border:1px solid #dfe6ef;border-radius:10px;box-shadow:0 12px 30px rgba(15,34,66,.16)}
.menu button{padding:9px 12px;color:#344159;background:none;border:0;border-radius:7px;font-size:13px;font-weight:700;text-align:left;cursor:pointer}
.menu button:hover:not(:disabled){background:#f2f6ff;color:#2457d6}
.menu button:disabled{opacity:.4;cursor:not-allowed}
.menu button.danger{color:#dc2626}.menu button.ok{color:#16a34a}
.menu hr{width:100%;margin:4px 0;border:0;border-top:1px solid #eef2f7}
.mini.danger{color:#dc2626;border-color:#fca5a5}.mini.ok{color:#16a34a;border-color:#86efac}
.empty{margin:0;padding:18px 0;color:#758197;font-size:13px;text-align:center}

.pf-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;align-items:end}
.pf-form label{display:grid;gap:4px;color:#5f6d82;font-size:12px;font-weight:800}
.pf-form label.wide{grid-column:1/-1}.pf-form .os-guide{grid-column:1/-1;padding:10px 12px;border:1px solid #e0e6ef;border-radius:8px;background:#f8fafd;font-size:13px;color:#344159}.os-guide summary{cursor:pointer;font-weight:800}.os-guide ol{margin:8px 0 0 18px;padding:0}.os-guide li{margin:3px 0}.os-guide p{margin:8px 0 0}
.pf-form input,.pf-form select,.pf-form textarea{min-height:38px;padding:8px 12px;color:#344159;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font-size:14px;font-weight:500}
.pf-themes{display:flex;grid-column:1/-1;flex-wrap:wrap;gap:8px 20px;align-items:center}.pf-themes span{color:#5f6d82;font-size:12px;font-weight:800}.pf-themes label{display:flex;gap:7px;align-items:center;color:#344159;font-size:14px}.pf-themes input{width:18px;height:18px;min-height:0;margin:0}
.pf-form-actions{display:flex;align-items:end}
.pf-form-actions .save{min-height:38px;padding:8px 20px;color:#fff;background:#2457d6;border:1px solid #2457d6;border-radius:8px;font-weight:800;cursor:pointer}
.us-row{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:10px 0;border-top:1px solid #e8edf5;font-size:14px}
.us-row small{color:#758197;margin-left:6px}
.us-switch{display:flex;align-items:center;gap:8px;font-weight:700;white-space:nowrap}
.ex-note{margin:0 0 10px;color:#5f6d82;font-size:13px}
.hist{margin-top:12px;padding-top:10px;border-top:1px solid #e2e8f0;font-size:12px}
.hist p{margin:6px 0}.hist span{display:block;color:#758197}

@media (max-width:1100px){.columns{grid-template-columns:minmax(0,1fr)}.co,.co-list.crm .co{grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:12px}.co-head{display:none}.co-actions{grid-column:1/-1;justify-content:flex-start}}
@media (max-width:600px){.co,.co-list.crm .co{grid-template-columns:minmax(0,1fr)}}
@media (max-width:600px){.kpis{grid-template-columns:1fr}.actions-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
</style>
