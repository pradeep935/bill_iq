<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import ProductApi from './ProductApi';

// Every purchase and sale of one product: when, which bill, which supplier or customer, how many, at what rate.
const props = defineProps({ product: { type: Object, required: true } });
const emit = defineEmits(['close']);

const loading = ref(true);
const error = ref('');
const data = ref(null);
const filters = reactive({ from: '', to: '', type: '' });

const LINKS = {
    sale: (id) => `/app/sales/invoices/${id}/print`,
    sales_return: (id) => `/app/sales/returns/${id}/print`,
    purchase_return: (id) => `/app/purchase/returns/${id}/print`,
};

const load = async () => {
    loading.value = true;
    error.value = '';
    try {
        data.value = await ProductApi.getHistory(props.product.id, { from: filters.from || undefined, to: filters.to || undefined });
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the item history.';
    } finally {
        loading.value = false;
    }
};
onMounted(load);

const rows = computed(() => (data.value?.rows || []).filter((row) => !filters.type || row.type === filters.type));
const totals = computed(() => data.value?.totals || {});
const unit = computed(() => data.value?.product?.unit || '');
const qty = (v) => Number(v || 0).toLocaleString('en-IN', { maximumFractionDigits: 3 });
const money = (v) => '₹' + Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const date = (v) => (v ? v.split('-').reverse().join('/') : '-');
const isIn = (row) => row.direction === 'in';
</script>

<template>
    <div class="ih-backdrop" @click.self="emit('close')">
        <section class="ih-box" role="dialog" aria-modal="true" :aria-label="`Item history of ${product.name}`">
            <header class="ih-head">
                <div><span>ITEM HISTORY</span><h2>{{ product.name }}</h2><p>{{ product.sku || '' }} · Purchases, sales and other stock entries with supplier, customer, rate and amount</p></div>
                <button type="button" @click="emit('close')">Close</button>
            </header>

            <form class="ih-filters" @submit.prevent="load">
                <label>From<input v-model="filters.from" type="date" /></label>
                <label>To<input v-model="filters.to" type="date" /></label>
                <label>Show
                    <select v-model="filters.type">
                        <option value="">All entries</option>
                        <option value="purchase">Purchases only</option>
                        <option value="sale">Sales only</option>
                        <option value="sales_return">Sales returns</option>
                        <option value="purchase_return">Purchase returns</option>
                        <option value="stock">Opening stock, adjustments, production</option>
                    </select>
                </label>
                <button type="submit" class="ih-primary">Search</button>
            </form>

            <p v-if="loading" class="ih-muted">Loading…</p>
            <p v-else-if="error" class="ih-error" role="alert">{{ error }}</p>
            <template v-else-if="data">
                <div class="ih-cards">
                    <div v-if="data.shows.purchases"><small>Purchased</small><strong>{{ qty(totals.purchased_quantity) }} {{ unit }}</strong><em>{{ money(totals.purchased_amount) }}</em></div>
                    <div v-if="data.shows.sales"><small>Sold</small><strong>{{ qty(totals.sold_quantity) }} {{ unit }}</strong><em>{{ money(totals.sold_amount) }}</em></div>
                    <div v-if="data.shows.stock && (totals.other_in_quantity || totals.other_out_quantity)"><small>Other stock entries</small><strong>+{{ qty(totals.other_in_quantity) }} / −{{ qty(totals.other_out_quantity) }}</strong><em>Opening stock, adjustments, production, unbilled challans</em></div>
                    <div v-if="data.shows.purchases"><small>Last purchase</small><strong>{{ totals.last_purchase ? date(totals.last_purchase.date) : '-' }}</strong><em>{{ totals.last_purchase ? `${totals.last_purchase.party} · ${money(totals.last_purchase.rate)}` : 'Never bought' }}</em></div>
                    <div v-if="data.shows.sales"><small>Last sale</small><strong>{{ totals.last_sale ? date(totals.last_sale.date) : '-' }}</strong><em>{{ totals.last_sale ? `${totals.last_sale.party} · ${money(totals.last_sale.rate)}` : 'Never sold' }}</em></div>
                </div>

                <p v-if="!rows.length" class="ih-muted">No entry for this item{{ filters.from || filters.to ? ' in these dates' : '' }}.</p>
                <div v-else class="ih-table">
                    <table>
                        <thead><tr><th>Date</th><th>Type</th><th>Bill / Invoice</th><th>Supplier / Customer</th><th class="num">Qty</th><th class="num">Rate</th><th class="num">Amount</th></tr></thead>
                        <tbody>
                            <tr v-for="(row, index) in rows" :key="`${row.type}-${row.document_id}-${index}`">
                                <td>{{ date(row.date) }}</td>
                                <td><span class="ih-type" :class="row.type">{{ row.type_label }}</span></td>
                                <td><a v-if="LINKS[row.type]" :href="LINKS[row.type](row.document_id)" target="_blank" rel="noopener">{{ row.document }}</a><template v-else>{{ row.document }}</template></td>
                                <td>{{ row.party }}</td>
                                <td class="num" :class="isIn(row) ? 'in' : 'out'">{{ isIn(row) ? '+' : '−' }}{{ qty(row.quantity) }}<small v-if="row.free_quantity > 0"> +{{ qty(row.free_quantity) }} free</small></td>
                                <td class="num">{{ money(row.rate) }}</td>
                                <td class="num">{{ money(row.amount) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p v-if="data.truncated" class="ih-muted">Showing the latest 1,000 entries. Pick dates to see older ones.</p>
                <p class="ih-muted">Only posted bills are shown; drafts, cancelled and reversed bills are left out. A challan that has been billed shows as its invoice.</p>
            </template>
        </section>
    </div>
</template>

<style scoped>
.ih-backdrop{position:fixed;inset:0;z-index:60;display:flex;align-items:flex-start;justify-content:center;padding:32px 16px;background:rgba(15,23,42,.45);overflow:auto}
.ih-box{width:min(1080px,100%);background:#fff;border-radius:12px;box-shadow:0 20px 50px rgba(15,23,42,.3);padding:20px 22px}
.ih-head{display:flex;justify-content:space-between;gap:12px;align-items:flex-start}.ih-head span{color:#2457d6;font-size:10px;font-weight:800;letter-spacing:1.2px}.ih-head h2{margin:2px 0;font-size:20px;color:#142139}.ih-head p{margin:0;color:#667085;font-size:12px}
button,input,select{min-height:36px;padding:6px 10px;border:1px solid #d8e0eb;border-radius:8px;background:#fff;color:#344159;font-size:12px;font-weight:700}
.ih-filters{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin:16px 0}.ih-filters label{display:grid;gap:4px;font-size:11px;font-weight:800;color:#667085}
.ih-primary{background:#2457d6;border-color:#2457d6;color:#fff}
.ih-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;margin-bottom:14px}.ih-cards div{border:1px solid #e4e9f1;border-radius:10px;padding:10px 12px;display:grid;gap:2px}.ih-cards small{color:#667085;font-size:11px;font-weight:800}.ih-cards strong{font-size:17px;color:#142139}.ih-cards em{font-style:normal;color:#475467;font-size:12px}
.ih-table{overflow:auto;max-height:60vh;border:1px solid #e4e9f1;border-radius:10px}table{width:100%;border-collapse:collapse;font-size:12px}th{position:sticky;top:0;background:#f5f7fb;color:#667085;font-size:10px;letter-spacing:.6px;text-transform:uppercase;text-align:left;padding:9px 10px}td{padding:9px 10px;border-top:1px solid #eef2f6;color:#344159}.num{text-align:right;white-space:nowrap}td.in{color:#137333;font-weight:800}td.out{color:#b42318;font-weight:800}td small{color:#667085;font-weight:600}
td a{color:#2457d6;font-weight:800}
.ih-type{display:inline-block;border-radius:999px;padding:2px 8px;font-size:11px;font-weight:800;background:#eef2f7}.ih-type.purchase{background:#e3f9e5;color:#137333}.ih-type.sale{background:#e8efff;color:#2457d6}.ih-type.sales_return,.ih-type.purchase_return{background:#fff4e5;color:#9a5b00}.ih-type.stock{background:#f2f4f7;color:#475467}
.ih-muted{color:#667085;font-size:12px}.ih-error{color:#b42318;font-size:13px}
</style>
