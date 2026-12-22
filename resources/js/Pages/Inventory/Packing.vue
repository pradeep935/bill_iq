<script setup>
import { Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import Layout from '../Layout.vue';
import { ref } from 'vue';

const props = defineProps({
    filters: Object, materials: Object, summary: Object, byUnit: Array, movements: Object,
});
const base = '/app/inventory/packing';
const form = ref({ ...props.filters });
const productTerm = ref('');
const productResults = ref([]);
const materialTerm = ref('');
const materialResults = ref([]);
const product = ref(null);
const configuration = ref(null);
const busy = ref(false);
const feedback = ref('');
const error = ref('');
const formatQty = (value) => Number(value || 0).toLocaleString('en-IN', { maximumFractionDigits: 3 });
const problem = (e) => Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'Could not complete the request.';

function filter(changes = {}) {
    form.value = { ...form.value, ...changes };
    router.get(base, form.value, { preserveState: true, preserveScroll: true, replace: true });
}

async function lookup(materials) {
    const search = (materials ? materialTerm : productTerm).value;
    try {
        const response = await axios.get(base + '/lookup', { params: { search, materials: materials ? 1 : 0 } });
        if (search === (materials ? materialTerm : productTerm).value) {
            (materials ? materialResults : productResults).value = response.data;
        }
    } catch (e) {
        error.value = problem(e);
    }
}

async function selectProduct(item) {
    product.value = item;
    configuration.value = null;
    productResults.value = [];
    productTerm.value = item.name;
    materialResults.value = [];
    error.value = feedback.value = '';
    try {
        const response = await axios.get(base + '/rules/' + item.id);
        if (product.value?.id === item.id) configuration.value = {
            ...response.data,
            rules: response.data.rules.map(rule => ({ ...rule, pack_factor: rule.pack_factor === null ? null : Number(rule.pack_factor) })),
        };
    } catch (e) {
        error.value = problem(e);
    }
}

function addRule(material) {
    configuration.value.rules.push({
        material_id: material.id, name: material.name, unit: material.unit,
        product_variant_id: null, pack_factor: null, quantity: 1, capacity: null, enabled: true,
    });
    materialResults.value = [];
    materialTerm.value = '';
}

async function saveRules() {
    if (busy.value) return;
    busy.value = true;
    feedback.value = error.value = '';
    try {
        const { automatic, rules } = configuration.value;
        const response = await axios.put(base + '/rules/' + product.value.id, { automatic, rules: rules.map(rule => ({ ...rule, capacity: rule.capacity || null })) });
        feedback.value = response.data.message;
    } catch (e) {
        error.value = problem(e);
    } finally {
        busy.value = false;
    }
}

const statusChips = [{ label: 'All materials', value: undefined }, { label: 'Active', value: 'active' }, { label: 'Low stock', value: 'low' }, { label: 'Inactive', value: 'inactive' }];
const formatDate = (value) => /^\d{4}-\d{2}-\d{2}/.test(value || '') ? value.slice(0, 10).split('-').reverse().join('/') : (value || '—');

const editUrl = (id) => '/app/inventory/products?' + new URLSearchParams({
    ...(id ? { edit_product: id } : { packing: 1 }),
    return_to: base,
});
</script>

<template>
    <Layout page="packing-management" title="Packing Management">
    <template #topbar-title>
        <div class="bill-page-title"><span>INVENTORY MANAGEMENT</span><h1>Packing Management</h1><p>Manage packing stock and the materials used to fulfil sales.</p></div>
    </template>
    <div class="packing-page">
        <section class="bq-cards" aria-label="Summary">
            <button type="button" class="bq-card" @click="filter({ status: undefined })"><span>Packing materials</span><strong>{{ summary.materials }}</strong><small>tap to see all</small></button>
            <article class="bq-card stock"><span>Available stock</span><strong>{{ byUnit.map(row => formatQty(row.available) + ' ' + (row.unit || row.code || 'PCS')).join(' · ') || '0' }}</strong><small>Free to use</small></article>
            <button type="button" class="bq-card due" @click="filter({ status: 'low' })"><span>Low stock items</span><strong>{{ summary.low_stock || 0 }}</strong><small>tap to see</small></button>
            <article class="bq-card draft"><span>Net consumption</span><strong>{{ byUnit.map(row => formatQty(row.consumed) + ' ' + (row.unit || row.code || 'PCS')).join(' · ') || '0' }}</strong><small>Used in sales</small></article>
        </section>

        <section class="panel">
            <form class="bq-search" role="search" @submit.prevent="filter()">
                <input v-model.trim="form.search" type="search" aria-label="Search materials" placeholder="Search name, SKU or size" />
                <button type="submit">Search</button>
                <select v-model="form.sort" aria-label="Sort by" @change="filter()"><option :value="undefined">Name A–Z</option><option value="available">Lowest available</option><option value="consumed">Most consumed</option></select>
                <button type="button" @click="router.visit('/app/purchase/bills')">Purchase Bills</button>
                <button type="button" @click="router.visit('/app/inventory/add')">Opening Stock</button>
                <button type="button" class="primary" @click="router.visit(editUrl())">Add Packing Material</button>
            </form>
            <div class="bq-chips">
                <button v-for="chip in statusChips" :key="chip.label" type="button" :class="{ active: (filters.status || undefined) === chip.value }" :aria-pressed="(filters.status || undefined) === chip.value" @click="filter({ status: chip.value })">{{ chip.label }}</button>
            </div>
            <div class="table-wrap">
                <table class="bq-table bq-labeled">
                    <thead><tr><th>Material</th><th>Size</th><th>Unit</th><th class="num">Purchased</th><th class="num">Consumed</th><th class="num">On hand</th><th class="num">Available</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        <tr v-for="material in materials.data" :key="material.id">
                            <td data-label="Material" class="bq-name">{{ material.name }}<small>{{ material.sku }}</small></td>
                            <td data-label="Size">{{ material.size || '—' }}</td><td data-label="Unit">{{ material.unit }}</td>
                            <td data-label="Purchased" class="num">{{ formatQty(material.purchased) }}</td><td data-label="Consumed" class="num">{{ formatQty(material.consumed) }}</td>
                            <td data-label="On hand" class="num">{{ formatQty(material.on_hand) }}</td><td data-label="Available" class="num"><b>{{ formatQty(material.available) }}</b></td>
                            <td data-label="Status"><span class="bq-badge" :class="material.status !== 'active' ? 'off' : material.low_stock ? 'wait' : 'ok'">{{ material.status !== 'active' ? 'Inactive' : material.low_stock ? 'Low stock' : 'Active' }}</span></td>
                            <td class="bq-actions"><div class="row-actions"><button type="button" class="bq-quick" @click="router.visit(editUrl(material.id))">Edit</button><button type="button" class="bq-quick" @click="filter({ history: material.id }); $refs.history.scrollIntoView({ block: 'start', behavior: 'smooth' })">History</button></div></td>
                        </tr>
                        <tr v-if="!materials.data.length"><td colspan="9" class="empty">No packing materials match the current filters.</td></tr>
                    </tbody>
                </table>
            </div>
            <nav v-if="materials.last_page > 1" class="pager" aria-label="Material pages">
                <Link v-if="materials.prev_page_url" :href="materials.prev_page_url" preserve-scroll>Previous</Link>
                <span>Page {{ materials.current_page }} of {{ materials.last_page }}</span>
                <Link v-if="materials.next_page_url" :href="materials.next_page_url" preserve-scroll>Next</Link>
            </nav>
        </section>

        <section class="panel">
            <div class="section-heading"><h2>Product packing rules</h2></div>
            <form class="bq-search" @submit.prevent="lookup(false)">
                <input v-model.trim="productTerm" type="search" aria-label="Selling product" placeholder="Search selling products by name or SKU" />
                <button type="submit">Find Product</button>
            </form>
            <div v-if="productResults.length" class="results">
                <button v-for="item in productResults" :key="item.id" type="button" @click="selectProduct(item)">{{ item.name }} · {{ item.sku }}</button>
            </div>
            <div v-if="configuration">
                <label class="toggle"><input v-model="configuration.automatic" type="checkbox" /> Automatically consume packing for {{ product.name }}</label>
                <p class="hint">Fixed components are issued per sale unit or selected sale pack. For cashier-selected sizes, enter how much each pack holds in the selling product’s stock unit ({{ product.unit }}).</p>
                <form class="bq-search" @submit.prevent="lookup(true)">
                    <input v-model.trim="materialTerm" type="search" aria-label="Packing material search" placeholder="Find a packing material" />
                    <button type="submit">Find Material</button>
                </form>
                <div v-if="materialResults.length" class="results">
                    <button v-for="material in materialResults" :key="material.id" type="button" @click="addRule(material)">{{ material.name }} {{ material.size || '' }} · {{ material.unit }}</button>
                </div>
                <div class="table-wrap">
                    <table class="bq-table bq-labeled">
                        <thead><tr><th>Material</th><th>Variant</th><th>Sale pack</th><th>Material qty</th><th>Flexible capacity</th><th>Enabled</th><th>Action</th></tr></thead>
                        <tbody>
                            <tr v-for="(rule, index) in configuration.rules" :key="index">
                                <td data-label="Material" class="bq-name">{{ rule.name }} <small>{{ rule.unit }}</small></td>
                                <td data-label="Variant"><select v-model="rule.product_variant_id" :aria-label="'Variant for ' + rule.name"><option :value="null">Default</option><option v-for="variant in configuration.variants" :key="variant.id" :value="variant.id">{{ variant.sku }}</option></select></td>
                                <td data-label="Sale pack"><select v-model="rule.pack_factor" :aria-label="'Sale pack for ' + rule.name"><option :value="null">Base unit</option><option v-for="pack in configuration.packs" :key="pack.quantity" :value="pack.quantity">{{ pack.label || pack.quantity + ' ' + product.unit }}</option></select></td>
                                <td data-label="Material qty"><input v-model.number="rule.quantity" type="number" min="0.001" step="0.001" :aria-label="'Material quantity for ' + rule.name" /></td>
                                <td data-label="Capacity"><input v-model.number="rule.capacity" type="number" min="0.001" step="0.001" placeholder="Fixed" :aria-label="'Flexible capacity for ' + rule.name" /></td>
                                <td data-label="Enabled"><input v-model="rule.enabled" type="checkbox" :aria-label="'Enable ' + rule.name" /></td>
                                <td data-label="Action"><button type="button" @click="configuration.rules.splice(index, 1)">Remove</button></td>
                            </tr>
                            <tr v-if="!configuration.rules.length"><td colspan="7" class="empty">No components configured. Find a packing material to add a rule.</td></tr>
                        </tbody>
                    </table>
                </div>
                <button class="primary save" type="button" :disabled="busy" @click="saveRules">{{ busy ? 'Saving…' : 'Save Packing Rules' }}</button>
            </div>
            <p v-if="error" class="error" role="alert">{{ error }}</p>
            <p v-if="feedback" role="status">{{ feedback }}</p>
        </section>

        <section ref="history" class="panel">
            <div class="section-heading"><h2>Stock movement history</h2><button v-if="form.history" type="button" @click="filter({ history: undefined })">Show All Materials</button><button type="button" :aria-pressed="Boolean(filters.edits)" @click="filter({ edits: filters.edits ? undefined : 1 })">{{ filters.edits ? 'Hide edited entries' : 'Show edited entries' }}</button></div>
            <div class="table-wrap">
                <table class="bq-table bq-labeled">
                    <thead><tr><th>Material</th><th>Movement</th><th class="num">Quantity</th><th>Voucher</th><th>Transaction date</th><th>Recorded at</th><th>Recorded by</th></tr></thead>
                    <tbody>
                        <tr v-for="movement in movements.data" :key="movement.id">
                            <td data-label="Material" class="bq-name">{{ movement.material }}</td><td data-label="Movement" class="movement">{{ movement.type.replaceAll('_', ' ') }}</td>
                            <td data-label="Quantity" class="num"><b>{{ formatQty(movement.quantity) }}</b></td>
                            <td data-label="Voucher">{{ movement.reference }}</td>
                            <td data-label="Date">{{ formatDate(movement.date) }}</td><td data-label="Recorded at">{{ movement.recorded_at }}</td><td data-label="Recorded by">{{ movement.user || '—' }}</td>
                        </tr>
                        <tr v-if="!movements.data.length"><td colspan="7" class="empty">No purchase or consumption movements recorded.</td></tr>
                    </tbody>
                </table>
            </div>
            <nav v-if="movements.last_page > 1" class="pager" aria-label="History pages">
                <Link v-if="movements.prev_page_url" :href="movements.prev_page_url" preserve-scroll>Previous</Link>
                <span>Page {{ movements.current_page }} of {{ movements.last_page }}</span>
                <Link v-if="movements.next_page_url" :href="movements.next_page_url" preserve-scroll>Next</Link>
            </nav>
        </section>
    </div>
    </Layout>
</template>

<style scoped>
.packing-page { min-width: 0; padding: 4px 0 28px; }
.panel { min-width: 0; margin-bottom: 18px; padding: 18px; background: #fff; border: 1px solid #dfe6ef; border-radius: 8px; }
.packing-page .bq-card.stock { border-left-color: #168757; }
.packing-page article.bq-card { cursor: default; }
.packing-page article.bq-card:hover { border-color: #dfe6ef; border-left-color: #168757; box-shadow: none; }
.packing-page article.bq-card.draft:hover { border-left-color: #f59e0b; }
.bq-search select { min-height: 44px; padding: 8px 12px; color: #344159; background: #fff; border: 1px solid #d8e0eb; border-radius: 8px; }
.section-heading { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 12px; }
h2 { margin: 0; color: #142139; font-size: 15px; font-weight: 800; }
.table-wrap { min-width: 0; max-width: 100%; margin-top: 12px; overflow-x: auto; }
table { width: 100%; border-collapse: collapse; }
th { padding: 12px 8px; color: #69758a; background: #f8fafc; border-bottom: 1px solid #e7ecf2; text-align: left; white-space: nowrap; font-size: 10px; font-weight: 800; text-transform: uppercase; }
th.num { text-align: right; }
td { padding: 11px 8px; color: #27344c; border-bottom: 1px solid #edf1f5; white-space: nowrap; font-size: 12px; }
.row-actions { display: flex; justify-content: flex-end; gap: 8px; }
.row-actions button, td button { min-height: 32px; padding: 5px 14px; }
td input[type=number], td select { min-height: 36px; padding: 6px 9px; border: 1px solid #d8e0eb; border-radius: 8px; background: #fff; }
td input[type=number] { width: 100px; }
.empty { padding: 28px; color: #8490a2; text-align: center; white-space: normal; }
.hint { margin: 6px 0 12px; color: #758197; font-size: 12px; }
.toggle { display: flex; align-items: center; gap: 8px; margin: 14px 0 5px; font-weight: 700; font-size: 13px; }
.results { display: flex; flex-wrap: wrap; gap: 8px; margin: 10px 0; }
.results button, .pager a, .section-heading button, td button:not(.bq-quick) { min-height: 36px; padding: 7px 14px; color: #344159; background: #fff; border: 1px solid #d8e0eb; border-radius: 8px; font-size: 12px; font-weight: 750; text-decoration: none; cursor: pointer; }
.pager { display: flex; align-items: center; justify-content: flex-end; flex-wrap: wrap; gap: 10px; margin-top: 12px; font-size: 12px; }
.save { min-height: 40px; margin-top: 12px; padding: 8px 16px; color: #fff; background: #2457d6; border: 1px solid #2457d6; border-radius: 8px; font-weight: 800; cursor: pointer; }
.error { color: #96333a; }
.movement { text-transform: capitalize; }
/* Phone cards: the status sits beside the name, not on a line above it. */
@media (max-width: 760px) { .packing-page .bq-table.bq-labeled tr > td.bq-name { grid-column: 1; grid-row: 1; min-width: 0; } }
</style>
