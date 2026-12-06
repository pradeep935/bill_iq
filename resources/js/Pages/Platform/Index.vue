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
const closePanels = () => { formOpen.value = false; plOpen.value = false; fuOpen.value = false; };
const scrollTop = () => window.scrollTo({ top: 0, behavior: 'smooth' });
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

    <section class="pf">
      <div class="bq-cards">
        <div v-for="t in tiles" :key="t[0]" class="bq-card"><span>{{ t[0] }}</span><strong>{{ t[1] ?? 0 }}</strong></div>
      </div>

      <div v-if="!isCrm && expiring.length" class="pf-alert">
        <b>Plan expiring / expired:</b>
        <button v-for="c in expiring.slice(0, 8)" :key="c.id" type="button" class="pf-pill" :class="{ bad: c.days_left < 0 }" @click="filter = 'expiring'">{{ c.name }} · {{ left(c) }}</button>
      </div>
      <p v-if="!followups_ready" class="pf-warn">Follow-up table is not created yet, so follow-ups cannot be saved. Run the SQL once.</p>

      <div v-if="formOpen" class="bq-entry open">
        <div class="bq-entry-head"><strong>{{ form.id ? 'Edit company' : (isCrm ? 'Add lead' : 'Add company') }}</strong><button type="button" class="bq-entry-close" @click="formOpen = false">Close</button></div>
        <form class="pf-form" @submit.prevent="saveForm">
          <label>Company name<input v-model="form.name" required></label>
          <label>GSTIN<input v-model="form.gstin"></label>
          <label>Phone<input v-model="form.phone"></label>
          <label>Email<input v-model="form.email" type="email"></label>
          <div class="pf-form-actions"><button type="submit" class="primary-action">Save</button></div>
        </form>
      </div>

      <div v-if="plOpen" class="bq-entry open">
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
          <div class="pf-form-actions"><button type="submit" class="primary-action">Save plan</button></div>
        </form>
      </div>

      <div v-if="fuOpen" class="bq-entry open">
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
          <div class="pf-form-actions"><button type="submit" class="primary-action">Save follow-up</button></div>
        </form>
        <div v-if="history.length" class="pf-hist">
          <b>History</b>
          <p v-for="h in history" :key="h.id"><span>{{ day(h.created_at) }} · {{ h.channel }} · {{ h.stage }}</span>{{ h.note }}</p>
        </div>
      </div>

      <div class="pf-panel">
        <form class="bq-search" role="search" @submit.prevent>
          <input v-model="q" type="search" aria-label="Search" placeholder="Search company, owner, phone or GSTIN" />
          <button type="button" class="primary-action" @click="openForm(null)">{{ isCrm ? '+ Add lead' : '+ Add company' }}</button>
        </form>
        <div class="bq-chips">
          <button v-for="chip in chips" :key="chip.value" type="button" :class="{ active: filter === chip.value }" :aria-pressed="filter === chip.value" @click="filter = chip.value">{{ chip.label }}</button>
        </div>

        <div class="pf-wrap">
          <table class="bq-table bq-labeled">
            <thead><tr><th>Company</th><th>Owner / contact</th><th v-if="!isCrm" class="num">Users</th><th v-if="!isCrm">Plan</th><th>Lead stage</th><th v-if="!isCrm" class="num">Last bill</th><th>Joined</th><th></th></tr></thead>
            <tbody>
              <tr v-for="c in rows" :key="c.id" :class="{ off: c.suspended }">
                <td data-label="Company" class="bq-name"><strong>{{ c.name }}</strong><small v-if="c.gstin">{{ c.gstin }}</small><span v-if="c.suspended" class="bq-badge off">Suspended</span></td>
                <td data-label="Owner">{{ c.owner?.name || '—' }}<small v-if="c.owner?.email">{{ c.owner.email }}</small><small v-if="c.phone">{{ c.phone }}</small></td>
                <td v-if="!isCrm" data-label="Users" class="num">{{ c.users }}</td>
                <td v-if="!isCrm" data-label="Plan">{{ c.plan || 'No plan' }}<small>{{ c.plan_status }}<template v-if="c.plan_ends"> · till {{ day(c.plan_ends) }}</template></small><small v-if="c.days_left !== null" :class="{ red: c.days_left <= 7 }">{{ left(c) }}</small></td>
                <td data-label="Lead stage"><span class="bq-badge" :class="'st-' + c.stage">{{ c.stage }}</span><small v-if="c.last_contact">{{ c.last_channel }} · {{ day(c.last_contact) }}</small><small v-if="c.next_follow_up" :class="{ red: String(c.next_follow_up).slice(0, 10) <= todayStr }">next: {{ day(c.next_follow_up) }}</small></td>
                <td v-if="!isCrm" data-label="Last bill" class="num">{{ day(c.last_invoice_at) }}<small>{{ c.invoices }} bills</small></td>
                <td data-label="Joined">{{ day(c.created_at) }}</td>
                <td class="bq-actions">
                  <div class="row-actions">
                    <button type="button" class="bq-quick wa" :disabled="!c.phone" :title="c.phone ? 'Message on WhatsApp' : 'No mobile number'" @click="whatsapp(c)">WhatsApp</button>
                    <button type="button" class="bq-quick" :disabled="!(c.owner?.email || c.email)" @click="mail(c)">Email</button>
                    <button type="button" class="bq-quick" @click="openFollow(c)">Follow-up</button>
                    <button type="button" class="bq-quick" @click="openPlan(c)">{{ c.plan ? 'Renew plan' : 'Give plan' }}</button>
                    <button type="button" class="bq-quick" @click="openForm(c)">Edit</button>
                    <button type="button" class="bq-quick" :class="c.suspended ? 'ok' : 'danger'" @click="toggle(c)">{{ c.suspended ? 'Activate' : 'Suspend' }}</button>
                  </div>
                </td>
              </tr>
              <tr v-if="!rows.length"><td colspan="8" class="empty">No companies found.</td></tr>
            </tbody>
          </table>
        </div>
      </div>
    </section>
  </Layout>
</template>

<style scoped>
.pf { padding: 8px 0 40px; }
.pf-panel { background: #fff; border: 1px solid #dfe6ef; border-radius: 10px; padding: 18px; }
.pf-wrap { overflow-x: auto; }
.pf-alert { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 14px; padding: 10px 14px; background: #fff7ed; border: 1px solid #fed7aa; border-radius: 10px; font-size: 13px; color: #7c2d12; }
.pf-pill { background: #fff; border: 1px solid #fdba74; border-radius: 999px; padding: 4px 12px; font-size: 12px; font-weight: 700; color: #7c2d12; cursor: pointer; }
.pf-pill.bad { border-color: #f87171; color: #b91c1c; }
.pf-warn { background: #fef2f2; color: #b91c1c; border-radius: 8px; padding: 9px 12px; font-size: 13px; }
.pf-form { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; align-items: end; }
.pf-form label { display: grid; gap: 4px; color: #5f6d82; font-size: 12px; font-weight: 800; }
.pf-form label.wide { grid-column: 1 / -1; }
.pf-form input, .pf-form select, .pf-form textarea { min-height: 38px; padding: 8px 12px; color: #344159; background: #fff; border: 1px solid #d8e0eb; border-radius: 8px; font-size: 14px; font-weight: 500; }
.pf-form-actions { display: flex; align-items: end; }
.pf-form-actions .primary-action { min-height: 38px; padding: 8px 20px; color: #fff; background: #2457d6; border: 1px solid #2457d6; border-radius: 8px; font-weight: 800; cursor: pointer; }
.pf-hist { margin-top: 12px; padding-top: 10px; border-top: 1px solid #e2e8f0; font-size: 12px; }
.pf-hist p { margin: 6px 0; }
.pf-hist span { display: block; color: #758197; }
tr.off { opacity: .6; }
.red { color: #dc2626 !important; font-weight: 800; }
.empty { text-align: center; color: #8490a2; padding: 28px; }
.bq-name strong { display: block; }
.bill-main .pf .bq-table td.bq-actions { width: 270px; min-width: 270px; }
.bill-main .pf .bq-actions .row-actions { display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px; }
.bill-main .pf .bq-actions .bq-quick { min-width: 0; min-height: 32px; padding: 4px 6px; font-size: 12px; }
.bill-main .pf .bq-table th { text-align: left; }
.bill-main .pf .bq-table th.num, .bill-main .pf .bq-table td.num { text-align: right; }
.bq-quick.wa { background: #16a34a; color: #fff; border: 1px solid #16a34a; border-radius: 8px; font-weight: 750; cursor: pointer; }
.bq-quick.wa:disabled { background: #cbd5e1; border-color: #cbd5e1; cursor: not-allowed; }
.bq-quick:disabled { opacity: .5; cursor: not-allowed; }
.bq-quick.danger { color: #dc2626 !important; border-color: #fca5a5 !important; }
.bq-quick.ok { color: #16a34a !important; border-color: #86efac !important; }
.bq-badge { text-transform: capitalize; }
.bq-badge.off { color: #b91c1c; background: #fee2e2; margin-top: 4px; }
.bq-badge.st-converted { color: #166534; background: #dcfce7; }
.bq-badge.st-lost { color: #991b1b; background: #fee2e2; }
.bq-badge.st-interested, .bq-badge.st-demo { color: #1e40af; background: #dbeafe; }
.bq-badge.st-new { color: #475569; background: #eef2f7; }
</style>
