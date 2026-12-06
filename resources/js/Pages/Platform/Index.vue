<script setup>
import { computed, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import Layout from '../Layout.vue';

const props = defineProps({
  page: { type: String, default: 'platform' },
  title: { type: String, default: 'Platform' },
  view: { type: String, default: 'companies' },
  stats: { type: Object, default: () => ({}) },
  companies: { type: Array, default: () => [] },
  followups_ready: { type: Boolean, default: true },
  plan_names: { type: Array, default: () => [] },
});
const q = ref('');
const filter = ref('all');
const isCrm = computed(() => props.view === 'crm');
const todayStr = new Date().toISOString().slice(0, 10);
const due = computed(() => props.companies.filter((c) => c.next_follow_up && String(c.next_follow_up).slice(0, 10) <= todayStr && !['converted', 'lost'].includes(c.stage)));
const stageCount = (s) => props.companies.filter((c) => c.stage === s).length;
const stages = ['new', 'contacted', 'interested', 'demo', 'converted', 'lost'];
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
const openForm = (c) => {
  Object.assign(form, c ? { id: c.id, name: c.name, gstin: c.gstin || '', phone: c.phone || '', email: c.email || '' } : { id: null, name: '', gstin: '', phone: '', email: '' });
  formOpen.value = true;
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
  plOpen.value = true;
};
const planCycle = () => { pl.ends_at = addDays(pl.starts_at, pl.billing_cycle); };
const savePlan = () => {
  router.post(`/app/platform/companies/${pl.company.id}/plan`, { name: pl.name, billing_cycle: pl.billing_cycle, starts_at: pl.starts_at, ends_at: pl.ends_at, amount: pl.amount || 0 }, { preserveScroll: true, onSuccess: () => { plOpen.value = false; } });
};

// Follow-up
const fu = reactive({ company: null, channel: 'note', stage: 'contacted', note: '', next_follow_up_at: '' });
const history = ref([]);
const fuOpen = ref(false);
const openFollow = async (c, channel = 'note') => {
  Object.assign(fu, { company: c, channel, stage: c.stage === 'new' ? 'contacted' : c.stage, note: '', next_follow_up_at: '' });
  fuOpen.value = true;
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
</script>

<template>
  <Layout :page="page" :title="title">
    <div class="pf-wrap">
      <h1 class="pf-title">{{ isCrm ? 'CRM: leads & follow-ups' : 'Companies & users' }}</h1>
      <p class="pf-sub">{{ isCrm ? 'Every signup from the website is a lead. Contact them on WhatsApp or email and track the stage.' : 'All companies, plans and users. Customer business data is not shown here.' }}</p>
      <div class="pf-tiles">
        <div v-for="t in tiles" :key="t[0]" class="pf-tile"><span>{{ t[0] }}</span><b>{{ t[1] ?? 0 }}</b></div>
      </div>

      <div v-if="isCrm" class="pf-stages">
        <button :class="{ on: filter === 'all' }" @click="filter = 'all'">All {{ companies.length }}</button>
        <button :class="{ on: filter === 'due' }" @click="filter = 'due'">Due {{ due.length }}</button>
        <button v-for="s in stages" :key="s" :class="{ on: filter === s }" @click="filter = s">{{ s }} {{ stageCount(s) }}</button>
      </div>

      <div v-if="!isCrm && expiring.length" class="pf-alert">
        <b>Plan expiring / expired:</b>
        <span v-for="c in expiring.slice(0, 8)" :key="c.id" class="pf-chip" :class="{ bad: c.days_left < 0 }" @click="filter = 'expiring'">{{ c.name }} · {{ left(c) }}</span>
      </div>
      <p v-if="!followups_ready" class="pf-warn">Follow-up table is not created yet, so follow-ups cannot be saved. Run the SQL once.</p>

      <div class="pf-actions">
        <button class="pf-btn" @click="openForm(null)">{{ isCrm ? '+ Add lead' : '+ Add company' }}</button>
        <select v-if="!isCrm" v-model="filter" class="pf-search sel">
          <option value="all">All companies</option>
          <option value="expiring">Plan expiring (30 days)</option>
          <option value="noplan">No plan</option>
          <option value="suspended">Suspended</option>
          <option v-for="s in stages" :key="s" :value="s">Lead: {{ s }}</option>
        </select>
        <input v-model="q" class="pf-search" placeholder="Search company, owner, phone, GSTIN">
      </div>

      <div class="pf-table-wrap">
        <table class="pf-table" data-no-cards>
          <thead><tr><th>Company</th><th>Owner / contact</th><th v-if="!isCrm">Users</th><th v-if="!isCrm">Plan</th><th>Lead stage</th><th v-if="!isCrm">Last bill</th><th>Joined</th><th>Actions</th></tr></thead>
          <tbody>
            <tr v-for="c in rows" :key="c.id" :class="{ off: c.suspended }">
              <td><b>{{ c.name }}</b><small>{{ c.gstin || '' }}</small><small v-if="c.suspended" class="red">Suspended</small></td>
              <td>{{ c.owner?.name || '-' }}<small>{{ c.owner?.email || '' }}</small><small>{{ c.phone || '' }}</small></td>
              <td v-if="!isCrm">{{ c.users }}</td>
              <td v-if="!isCrm">{{ c.plan || '-' }}<small>{{ c.plan_status }}<template v-if="c.plan_ends"> · till {{ day(c.plan_ends) }}</template></small><small v-if="c.days_left !== null" :class="{ red: c.days_left <= 7 }">{{ left(c) }}</small></td>
              <td><span class="pf-stage" :class="c.stage">{{ c.stage }}</span><small v-if="c.last_contact">{{ c.last_channel }} · {{ day(c.last_contact) }}</small><small v-if="c.next_follow_up">next: {{ day(c.next_follow_up) }}</small></td>
              <td v-if="!isCrm">{{ day(c.last_invoice_at) }}<small>{{ c.invoices }} bills</small></td>
              <td>{{ day(c.created_at) }}</td>
              <td class="pf-acts">
                <button :disabled="!c.phone" @click="whatsapp(c)">WhatsApp</button>
                <button :disabled="!(c.owner?.email || c.email)" @click="mail(c)">Email</button>
                <button @click="openFollow(c)">Follow-up</button>
                <button @click="openPlan(c)">{{ c.plan ? 'Renew plan' : 'Give plan' }}</button>
                <button @click="openForm(c)">Edit</button>
                <button :class="c.suspended ? 'ok' : 'danger'" @click="toggle(c)">{{ c.suspended ? 'Activate' : 'Suspend' }}</button>
              </td>
            </tr>
            <tr v-if="!rows.length"><td colspan="8" class="pf-empty">No companies found.</td></tr>
          </tbody>
        </table>
      </div>

      <div v-if="formOpen" class="pf-modal" @click.self="formOpen = false">
        <form class="pf-card" @submit.prevent="saveForm">
          <h3>{{ form.id ? 'Edit company' : 'Add company' }}</h3>
          <label>Company name<input v-model="form.name" required></label>
          <label>GSTIN<input v-model="form.gstin"></label>
          <label>Phone<input v-model="form.phone"></label>
          <label>Email<input v-model="form.email" type="email"></label>
          <div class="row"><button type="button" @click="formOpen = false">Cancel</button><button class="primary">Save</button></div>
        </form>
      </div>

      <div v-if="plOpen" class="pf-modal" @click.self="plOpen = false">
        <form class="pf-card" @submit.prevent="savePlan">
          <h3>{{ pl.company?.plan ? 'Renew plan' : 'Give plan' }}: {{ pl.company?.name }}</h3>
          <label>Plan name<input v-model="pl.name" list="pf-plans" required placeholder="e.g. Starter"></label>
          <datalist id="pf-plans"><option v-for="n in plan_names" :key="n" :value="n" /></datalist>
          <label>Type
            <select v-model="pl.billing_cycle" @change="planCycle"><option value="trial">Free trial (14 days)</option><option value="monthly">Monthly</option><option value="yearly">Yearly</option></select>
          </label>
          <label>Starts<input v-model="pl.starts_at" type="date" required @change="planCycle"></label>
          <label>Ends<input v-model="pl.ends_at" type="date" required></label>
          <label>Amount (Rs)<input v-model="pl.amount" type="number" min="0" step="0.01"></label>
          <div class="row"><button type="button" @click="plOpen = false">Cancel</button><button class="primary">Save plan</button></div>
        </form>
      </div>

      <div v-if="fuOpen" class="pf-modal" @click.self="fuOpen = false">
        <form class="pf-card" @submit.prevent="saveFollow">
          <h3>Follow-up: {{ fu.company?.name }}</h3>
          <label>Contacted by
            <select v-model="fu.channel"><option value="whatsapp">WhatsApp</option><option value="email">Email</option><option value="call">Call</option><option value="note">Note only</option></select>
          </label>
          <label>Lead stage
            <select v-model="fu.stage"><option v-for="s in stages" :key="s" :value="s">{{ s }}</option></select>
          </label>
          <label>Note<textarea v-model="fu.note" rows="3" placeholder="What did they say?"></textarea></label>
          <label>Next follow-up date<input v-model="fu.next_follow_up_at" type="date"></label>
          <div class="row"><button type="button" @click="fuOpen = false">Close</button><button class="primary">Save</button></div>
          <div v-if="history.length" class="hist">
            <b>History</b>
            <p v-for="h in history" :key="h.id"><span>{{ day(h.created_at) }} · {{ h.channel }} · {{ h.stage }}</span>{{ h.note }}</p>
          </div>
        </form>
      </div>
    </div>
  </Layout>
</template>

<style scoped>
.pf-wrap{padding:18px;max-width:1300px}
.pf-title{font-size:20px;font-weight:700;margin:0}
.pf-sub{color:#64748b;margin:4px 0 14px;font-size:13px}
.pf-tiles{display:grid;grid-template-columns:repeat(5,1fr);gap:10px;margin-bottom:14px}
.pf-tile{background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:12px}
.pf-tile span{display:block;font-size:12px;color:#64748b}
.pf-tile b{font-size:22px}
.pf-stages{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px}
.pf-stages button{border:1px solid #cbd5e1;background:#fff;border-radius:999px;padding:5px 12px;font-size:12px;text-transform:capitalize;cursor:pointer}
.pf-stages button.on{background:#0f172a;color:#fff;border-color:#0f172a}
.pf-alert{background:#fff7ed;border:1px solid #fed7aa;border-radius:10px;padding:10px;margin-bottom:12px;font-size:13px;display:flex;flex-wrap:wrap;gap:6px;align-items:center}
.pf-chip{background:#fff;border:1px solid #fdba74;border-radius:999px;padding:3px 10px;cursor:pointer}
.pf-chip.bad{border-color:#f87171;color:#b91c1c}
.pf-warn{background:#fef2f2;color:#b91c1c;border-radius:8px;padding:8px 10px;font-size:13px}
.pf-actions{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px}
.pf-btn{background:#2563eb;color:#fff;border:0;border-radius:8px;padding:8px 12px;font-size:13px;text-decoration:none;cursor:pointer}
.pf-btn.alt{background:#fff;color:#2563eb;border:1px solid #2563eb}
.pf-search{border:1px solid #cbd5e1;border-radius:8px;padding:8px 10px;font-size:13px;min-width:200px}
.pf-search:not(.sel){margin-left:auto}
.pf-table-wrap{overflow-x:auto;background:#fff;border:1px solid #e2e8f0;border-radius:10px}
.pf-table{width:100%;border-collapse:collapse;font-size:13px}
.pf-table th,.pf-table td{padding:9px 10px;text-align:left;border-bottom:1px solid #f1f5f9;vertical-align:top}
.pf-table small{display:block;color:#64748b;font-size:11px}
.pf-table small.red,.red{color:#dc2626}
tr.off{opacity:.6}
.pf-empty{text-align:center;color:#64748b;padding:20px}
.pf-stage{display:inline-block;border-radius:999px;padding:2px 9px;font-size:11px;background:#e2e8f0;text-transform:capitalize}
.pf-stage.converted{background:#dcfce7;color:#166534}.pf-stage.lost{background:#fee2e2;color:#991b1b}.pf-stage.interested,.pf-stage.demo{background:#dbeafe;color:#1e40af}
.pf-acts{display:flex;flex-wrap:wrap;gap:4px;min-width:210px}
.pf-acts button{border:1px solid #cbd5e1;background:#fff;border-radius:6px;padding:4px 8px;font-size:11px;cursor:pointer}
.pf-acts button:disabled{opacity:.4;cursor:not-allowed}
.pf-acts .danger{color:#dc2626;border-color:#fca5a5}.pf-acts .ok{color:#16a34a;border-color:#86efac}
.pf-modal{position:fixed;inset:0;background:rgba(15,23,42,.45);display:flex;align-items:center;justify-content:center;z-index:200;padding:12px}
.pf-card{background:#fff;border-radius:12px;padding:16px;width:100%;max-width:420px;max-height:90vh;overflow:auto;display:grid;gap:10px}
.pf-card h3{margin:0;font-size:16px}
.pf-card label{display:grid;gap:4px;font-size:12px;color:#475569}
.pf-card input,.pf-card select,.pf-card textarea{border:1px solid #cbd5e1;border-radius:8px;padding:8px;font-size:14px}
.pf-card .row{display:flex;justify-content:flex-end;gap:8px}
.pf-card .row button{border:1px solid #cbd5e1;background:#fff;border-radius:8px;padding:8px 14px;cursor:pointer}
.pf-card .row .primary{background:#2563eb;color:#fff;border-color:#2563eb}
.hist{border-top:1px solid #e2e8f0;padding-top:8px;font-size:12px}
.hist p{margin:6px 0}.hist span{display:block;color:#64748b}
@media (max-width:760px){.pf-tiles{grid-template-columns:repeat(2,1fr)}.pf-search{margin-left:0!important;width:100%}.pf-wrap{padding:12px}}
</style>
