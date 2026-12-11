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

const editUrl = (id) => '/app/inventory/products?' + new URLSearchParams({
    ...(id ? { edit_product: id } : { packing: 1 }),
    return_to: base,
});
</script>

<template>
    <Layout page="packing-management" title="Packing Management">
    <template #topbar-title>
        <div class="bill-page-title"><h1>Packing Management</h1></div>
    </template>
    <div class="packing-page">
        <div class="packing-heading">
            <p>Manage packing stock and the materials used to fulfil sales.</p>
            <div class="actions">
                <Link href="/app/inventory/add">Opening Stock</Link>
                <Link class="primary" :href="editUrl()">Add Packing Material</Link>
            </div>
        </div>

        <div class="metrics">
            <article><span>Packing materials</span><strong>{{ summary.materials }}</strong></article>
            <article><span>Available stock</span><strong>{{ byUnit.map(row => formatQty(row.available) + ' ' + (row.unit || row.code || 'PCS')).join(' · ') || '0' }}</strong></article>
            <article><span>Low stock items</span><strong>{{ summary.low_stock || 0 }}</strong></article>
            <article><span>Net consumption</span><strong>{{ byUnit.map(row => formatQty(row.consumed) + ' ' + (row.unit || row.code || 'PCS')).join(' · ') || '0' }}</strong></article>
        </div>

        <section>
            <div class="section-heading"><h2>Materials</h2><Link href="/app/purchase/bills">Open Purchase Bills</Link></div>
            <form class="filters" @submit.prevent="filter()">
                <input v-model.trim="form.search" aria-label="Search materials" placeholder="Search name, SKU or size" />
                <select v-model="form.status" aria-label="Stock status"><option :value="undefined">All statuses</option><option value="active">Active</option><option value="inactive">Inactive</option><option value="low">Low stock</option></select>
                <select v-model="form.sort" aria-label="Sort by"><option :value="undefined">Name A–Z</option><option value="available">Lowest available</option><option value="consumed">Most consumed</option></select>
                <button type="submit">Apply</button>
            </form>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Material</th><th>Size</th><th>Unit</th><th>Purchased</th><th>Consumed</th><th>On hand</th><th>Available</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody>
                        <tr v-for="material in materials.data" :key="material.id">
                            <td><strong>{{ material.name }}</strong><small>{{ material.sku }}</small></td><td>{{ material.size || '—' }}</td><td>{{ material.unit }}</td>
                            <td>{{ formatQty(material.purchased) }}</td><td>{{ formatQty(material.consumed) }}</td><td>{{ formatQty(material.on_hand) }}</td><td>{{ formatQty(material.available) }}</td>
                            <td><span class="status" :class="{ low: material.status === 'active' && material.low_stock }">{{ material.status !== 'active' ? 'Inactive' : material.low_stock ? 'Low stock' : 'Active' }}</span></td>
                            <td><div class="actions"><Link :href="editUrl(material.id)">Edit</Link><button type="button" @click="filter({ history: material.id }); $refs.history.scrollIntoView({ block: 'start', behavior: 'smooth' })">History</button></div></td>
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

        <section>
            <div class="section-heading"><h2>Product packing rules</h2></div>
            <form class="filters" @submit.prevent="lookup(false)">
                <input v-model.trim="productTerm" aria-label="Selling product" placeholder="Search selling products by name or SKU" />
                <button>Find Product</button>
            </form>
            <div v-if="productResults.length" class="results">
                <button v-for="item in productResults" :key="item.id" type="button" @click="selectProduct(item)">{{ item.name }} · {{ item.sku }}</button>
            </div>
            <div v-if="configuration">
                <label class="toggle"><input v-model="configuration.automatic" type="checkbox" /> Automatically consume packing for {{ product.name }}</label>
                <p class="hint">Fixed components are issued per sale unit or selected sale pack. For cashier-selected sizes, enter how much each pack holds in the selling product’s stock unit ({{ product.unit }}).</p>
                <form class="filters" @submit.prevent="lookup(true)">
                    <input v-model.trim="materialTerm" aria-label="Packing material search" placeholder="Find a packing material" />
                    <button>Find Material</button>
                </form>
                <div v-if="materialResults.length" class="results">
                    <button v-for="material in materialResults" :key="material.id" type="button" @click="addRule(material)">{{ material.name }} {{ material.size || '' }} · {{ material.unit }}</button>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Material</th><th>Variant</th><th>Sale pack</th><th>Material qty</th><th>Flexible capacity</th><th>Enabled</th><th>Action</th></tr></thead>
                        <tbody>
                            <tr v-for="(rule, index) in configuration.rules" :key="index">
                                <td>{{ rule.name }} <small>{{ rule.unit }}</small></td>
                                <td><select v-model="rule.product_variant_id" :aria-label="'Variant for ' + rule.name"><option :value="null">Default</option><option v-for="variant in configuration.variants" :key="variant.id" :value="variant.id">{{ variant.sku }}</option></select></td>
                                <td><select v-model="rule.pack_factor" :aria-label="'Sale pack for ' + rule.name"><option :value="null">Base unit</option><option v-for="pack in configuration.packs" :key="pack.quantity" :value="pack.quantity">{{ pack.label || pack.quantity + ' ' + product.unit }}</option></select></td>
                                <td><input v-model.number="rule.quantity" type="number" min="0.001" step="0.001" :aria-label="'Material quantity for ' + rule.name" /></td>
                                <td><input v-model.number="rule.capacity" type="number" min="0.001" step="0.001" placeholder="Fixed" :aria-label="'Flexible capacity for ' + rule.name" /></td>
                                <td><input v-model="rule.enabled" type="checkbox" :aria-label="'Enable ' + rule.name" /></td>
                                <td><button type="button" @click="configuration.rules.splice(index, 1)">Remove</button></td>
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

        <section ref="history">
            <div class="section-heading"><h2>Stock movement history</h2><button v-if="form.history" type="button" @click="filter({ history: undefined })">Show All Materials</button></div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Material</th><th>Movement</th><th>Quantity</th><th>Voucher</th><th>Transaction date</th><th>Recorded at</th><th>Recorded by</th></tr></thead>
                    <tbody>
                        <tr v-for="movement in movements.data" :key="movement.id">
                            <td>{{ movement.material }}</td><td class="movement">{{ movement.type.replaceAll('_', ' ') }}</td>
                            <td>{{ formatQty(movement.quantity) }}</td>
                            <td>{{ movement.reference }}</td>
                            <td>{{ movement.date }}</td><td>{{ movement.recorded_at }}</td><td>{{ movement.user || '—' }}</td>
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
.packing-page { min-width: 0; max-width: 100%; grid-template-columns: minmax(0, 1fr); color: #17233a; padding: clamp(12px, 2vw, 24px); display: grid; gap: 18px; }
.packing-heading, .section-heading, .actions, .filters, .pager { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; }
h2 { font-size: 1.05rem; margin: 0; font-weight: 700; }
p, .hint { margin: .35rem 0; color: #51617a; }
.metrics { display: grid; grid-template-columns: repeat(auto-fit, minmax(145px, 1fr)); gap: 12px; }
.metrics article, section { min-width: 0; border: 1px solid #dce4ef; border-radius: 12px; background: #fff; padding: 16px; }
.metrics span, small { color: #51617a; display: block; }
.metrics strong { overflow-wrap: anywhere; display: block; font-size: 1.25rem; margin-top: 4px; }
section { display: grid; grid-template-columns: minmax(0, 1fr); gap: 12px; }
.filters { justify-content: flex-start; }
.filters input { flex: 1 1 220px; }
button, a, input, select { border-radius: 7px; }
button, a { border: 1px solid #d0d9e7; padding: 7px 10px; font-weight: 650; background: white; color: #253b62; text-decoration: none; }
button:hover, a:hover { background: #eef4ff; }
.primary { background: #225bcb; color: #fff; border-color: #225bcb; }
.primary:hover { background: #1747aa; }
input:not([type=checkbox]), select { border: 1px solid #bacadd; min-width: 0; padding: 6px 9px; background: white; }
table { border-collapse: collapse; width: 100%; font-size: .88rem; }
.table-wrap { min-width: 0; max-width: 100%; overflow-x: auto; }
th, td { padding: 9px 12px; text-align: left; border-bottom: 1px solid #e4eaf3; white-space: nowrap; }
th { background: #f4f7fb; }
td input[type=number] { width: 100px; }
.empty { text-align: center; padding: 22px; color: #51617a; white-space: normal; }
.status { padding: 4px 8px; background: #edf4fb; border-radius: 12px; }
.status.low { background: #fff0dd; color: #793e08; }
.toggle { display: flex; align-items: center; gap: 8px; margin: 12px 0 5px; font-weight: 650; }
.results { display: flex; flex-wrap: wrap; gap: 7px; margin: 8px 0; }
.pager { justify-content: end; }
.save { margin-top: 12px; }
.error { color: #a41d2b; }
.movement { text-transform: capitalize; }
</style>
