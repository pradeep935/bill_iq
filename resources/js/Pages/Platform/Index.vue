<script setup>
import { computed, ref } from 'vue';
import Layout from '../Layout.vue';

const props = defineProps({
  page: { type: String, default: 'platform' },
  title: { type: String, default: 'Platform' },
  stats: { type: Object, default: () => ({}) },
  companies: { type: Array, default: () => [] },
});
const q = ref('');
const rows = computed(() => {
  const t = q.value.trim().toLowerCase();
  if (!t) return props.companies;
  return props.companies.filter((c) => [c.name, c.gstin, c.email, c.owner?.email, c.owner?.name].some((v) => String(v || '').toLowerCase().includes(t)));
});
const tiles = computed(() => [
  ['Companies', props.stats.companies],
  ['Total users', props.stats.users],
  ['Active users', props.stats.active_users],
  ['New this month', props.stats.new_companies_month],
  ['Invoices (all)', props.stats.invoices],
]);
const day = (v) => (v ? String(v).slice(0, 10) : '-');
</script>

<template>
  <Layout :page="page" :title="title">
    <div class="pf-wrap">
      <h1 class="pf-title">Platform overview</h1>
      <p class="pf-sub">All companies using BillIQ. Customer business data is not shown here.</p>
      <div class="pf-tiles">
        <div v-for="t in tiles" :key="t[0]" class="pf-tile"><span>{{ t[0] }}</span><b>{{ t[1] ?? 0 }}</b></div>
      </div>
      <div class="pf-actions">
        <a class="pf-btn" href="/app/crm">Open CRM (leads &amp; pipeline)</a>
        <a class="pf-btn alt" href="/app/setup/saas">Plans &amp; subscriptions</a>
        <input v-model="q" class="pf-search" placeholder="Search company, owner, GSTIN">
      </div>
      <div class="pf-table-wrap">
        <table class="pf-table" data-no-cards>
          <thead><tr><th>Company</th><th>Owner</th><th>Users</th><th>Plan</th><th>Invoices</th><th>Last bill</th><th>Joined</th></tr></thead>
          <tbody>
            <tr v-for="c in rows" :key="c.id">
              <td><b>{{ c.name }}</b><small>{{ c.gstin || '' }}</small></td>
              <td>{{ c.owner?.name || '-' }}<small>{{ c.owner?.email || '' }}</small></td>
              <td>{{ c.users }}</td>
              <td>{{ c.plan || '-' }}<small>{{ c.plan_status }}<template v-if="c.plan_ends"> · till {{ day(c.plan_ends) }}</template></small></td>
              <td>{{ c.invoices }}</td>
              <td>{{ day(c.last_invoice_at) }}</td>
              <td>{{ day(c.created_at) }}</td>
            </tr>
            <tr v-if="!rows.length"><td colspan="7" class="pf-empty">No companies found.</td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </Layout>
</template>

<style scoped>
.pf-wrap{padding:18px;max-width:1200px}
.pf-title{font-size:20px;font-weight:700;margin:0}
.pf-sub{color:#64748b;margin:4px 0 14px;font-size:13px}
.pf-tiles{display:grid;grid-template-columns:repeat(5,1fr);gap:10px;margin-bottom:14px}
.pf-tile{background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:12px}
.pf-tile span{display:block;font-size:12px;color:#64748b}
.pf-tile b{font-size:22px}
.pf-actions{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px}
.pf-btn{background:#2563eb;color:#fff;border-radius:8px;padding:8px 12px;font-size:13px;text-decoration:none}
.pf-btn.alt{background:#fff;color:#2563eb;border:1px solid #2563eb}
.pf-search{margin-left:auto;border:1px solid #cbd5e1;border-radius:8px;padding:8px 10px;font-size:13px;min-width:220px}
.pf-table-wrap{overflow-x:auto;background:#fff;border:1px solid #e2e8f0;border-radius:10px}
.pf-table{width:100%;border-collapse:collapse;font-size:13px}
.pf-table th,.pf-table td{padding:9px 10px;text-align:left;border-bottom:1px solid #f1f5f9;vertical-align:top}
.pf-table small{display:block;color:#64748b;font-size:11px}
.pf-empty{text-align:center;color:#64748b;padding:20px}
@media (max-width:760px){.pf-tiles{grid-template-columns:repeat(2,1fr)}.pf-search{margin-left:0;width:100%}.pf-wrap{padding:12px}}
</style>
