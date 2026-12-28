<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import Layout from '../Layout.vue';

const props = defineProps({
  page: { type: String, default: 'online-store' },
  title: { type: String, default: 'Online Store' },
  store: { type: Object, default: null },
  defaults: { type: Object, default: () => ({}) },
  store_base: { type: String, default: '' },
  upi_ready: { type: Boolean, default: false },
  themes: { type: Object, default: () => ({}) },
  theme_colors: { type: Object, default: () => ({}) },
  product_limit: { type: Number, default: null },
  expires_on: { type: String, default: null },
  branches: { type: Array, default: () => [] },
  warehouses: { type: Array, default: () => [] },
});

const tab = ref(props.store ? 'orders' : 'settings');
const message = ref('');
const failure = ref('');
const money = (v) => '₹' + Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const errorText = (e) => Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'Could not save. Check your internet and try again.';
const say = (text) => { failure.value = ''; message.value = text; };
const fail = (e) => { message.value = ''; failure.value = errorText(e); };

// Orders
const orders = ref({ data: [] });
const counts = ref({});
const orderFilter = reactive({ status: '', search: '', page: 1 });
const loadingOrders = ref(false);
const busy = ref(null);
const statuses = { new: 'New', accepted: 'Accepted', billed: 'Billed', dispatched: 'Sent', delivered: 'Delivered', cancelled: 'Cancelled' };
const loadOrders = async (page = 1) => {
  loadingOrders.value = true;
  orderFilter.page = page;
  try {
    const { data } = await axios.get('/app/online-store/orders', { params: orderFilter });
    orders.value = data.orders;
    counts.value = data.counts;
  } catch (e) { fail(e); } finally { loadingOrders.value = false; }
};
const pickStatus = (status) => { orderFilter.status = status; loadOrders(); };
const steps = {
  new: { action: 'accept', label: 'Accept and keep stock' },
  accepted: { action: 'bill', label: 'Make bill' },
  billed: { action: 'dispatched', label: 'Mark as sent' },
  dispatched: { action: 'delivered', label: 'Mark as delivered' },
};
const act = async (order, action) => {
  let reason = null;
  if (action === 'cancel') {
    reason = window.prompt(`Cancel order ${order.order_number}? You can write a reason.`, '');
    if (reason === null) return;
  }
  busy.value = order.id;
  try {
    const { data } = await axios.post(`/app/online-store/orders/${order.id}`, { action, reason });
    say(`${order.order_number}: ${data.message}`);
  } catch (e) { fail(e); } finally {
    busy.value = null;
    await loadOrders(orderFilter.page);
  }
};
const canCancel = (order) => ['new', 'accepted'].includes(order.status) || (order.sales_voucher_id && ['billed', 'dispatched'].includes(order.status));
const when = (v) => new Date(v).toLocaleString('en-IN', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });

// Products
const products = ref({ data: [] });
const online = ref(0);
const productFilter = reactive({ filter: 'all', search: '', page: 1 });
const loadingProducts = ref(false);
const chosen = ref([]);
const seo = reactive({ id: null, name: '', seo_title: '', seo_description: '' });
const loadProducts = async (page = 1) => {
  loadingProducts.value = true;
  productFilter.page = page;
  try {
    const { data } = await axios.get('/app/online-store/products', { params: productFilter });
    products.value = data.products;
    online.value = data.online;
    chosen.value = [];
  } catch (e) { fail(e); } finally { loadingProducts.value = false; }
};
const saveProducts = async (ids, changes) => {
  try {
    const { data } = await axios.post('/app/online-store/products', { ids, ...changes });
    say(data.message);
    seo.id = null;
  } catch (e) { fail(e); }
  await loadProducts(productFilter.page);
};
const selectable = computed(() => products.value.data.filter((p) => p.options.length));
const allChosen = computed({
  get: () => selectable.value.length > 0 && chosen.value.length === selectable.value.length,
  set: (on) => { chosen.value = on ? selectable.value.map((p) => p.id) : []; },
});
const editSeo = (p) => Object.assign(seo, { id: p.id, name: p.name, seo_title: p.seo_title || '', seo_description: p.seo_description || '' });

// Settings
const firstBranch = props.branches[0]?.id || '';
const blank = {
  name: props.defaults.name || '', slug: props.defaults.slug || '', is_published: false, branch_id: firstBranch,
  warehouse_id: props.warehouses.find((w) => w.branch_id === firstBranch)?.id || '', theme: Object.keys(props.themes)[0] || 'fresh', primary_color: props.theme_colors[Object.keys(props.themes)[0]] || '#0b5d2e',
  headline: '', tagline: '', offer_title: '', offer_text: '', highlights: '', about: '', policy: '', phone: props.defaults.phone || '', whatsapp: String(props.defaults.phone || '').replace(/\D/g, '').slice(-10), email: props.defaults.email || '', address: '', fssai: '',
  delivery_charge: 0, free_delivery_above: '', minimum_order: 0, pincodes: '', cod_enabled: true, upi_enabled: false,
  seo_title: '', seo_description: '', analytics_id: '', search_console: '',
};
const form = reactive(Object.fromEntries(Object.entries(blank).map(([key, value]) => [key, props.store ? (props.store[key] ?? '') : value])));
if (!props.themes[form.theme]) form.theme = blank.theme;
const errors = ref({});
const saving = ref(false);
const themeNotes = { fresh: 'Offer card beside the products. For grocery, organic food and daily needs.', classic: 'Strong colour banner and clean product cards. For electronics and general stores.', style: 'Tall photos and a wide offer. For fashion and lifestyle.', living: 'Big category pictures first. For furniture and home decor.', beauty: 'Soft colours and centred products. For cosmetics and skincare.' };
// A theme brings its own colour, unless the shop has already picked one of its own.
const pickTheme = (key) => {
  const usual = [...Object.values(props.theme_colors), '#1f7a4d'];
  if (usual.includes(form.primary_color.toLowerCase())) form.primary_color = props.theme_colors[key] || form.primary_color;
};
const branchWarehouses = computed(() => props.warehouses.filter((w) => Number(w.branch_id) === Number(form.branch_id)));
const branchChanged = () => { form.warehouse_id = branchWarehouses.value[0]?.id || ''; };
const send = (url, data, done) => router.post(url, data, {
  preserveScroll: true, preserveState: true,
  onStart: () => { saving.value = true; errors.value = {}; },
  onError: (e) => { errors.value = e; message.value = ''; failure.value = Object.values(e)[0]; },
  onSuccess: () => say(done), onFinish: () => { saving.value = false; },
});
const save = () => send('/app/online-store', { ...form }, 'Store saved.');
const upload = (kind, event) => {
  const image = event.target.files[0];
  event.target.value = '';
  if (image) send('/app/online-store/image', { kind, image }, 'Picture saved.');
};
const copyLink = async () => {
  try { await navigator.clipboard.writeText(props.store.link); say('Link copied.'); } catch { say(props.store.link); }
};

const open = (name) => {
  message.value = failure.value = '';
  tab.value = name;
  if (name === 'orders') loadOrders();
  if (name === 'products') loadProducts();
};
onMounted(() => { if (props.store) loadOrders(); });
</script>

<template>
  <Layout :page="page" :title="title">
    <template #topbar-title><div class="bill-page-title"><span>SALES</span><h1>Online Store</h1><p>Orders from your website use the same stock and bills as your shop.</p></div></template>

    <div class="os">
      <section class="os-state">
        <div>
          <strong>{{ !store ? 'Your store is not set up yet' : store.is_published ? 'Your store is open' : 'Your store is closed' }}</strong>
          <a v-if="store" :href="store.link" target="_blank" rel="noopener">{{ store.link }}</a>
          <small v-if="expires_on">Valid until {{ expires_on.split('-').reverse().join('/') }}</small>
        </div>
        <button v-if="store" type="button" @click="copyLink">Copy link</button>
      </section>

      <nav class="os-tabs" aria-label="Online store">
        <button v-for="(label, name) in { orders: 'Orders', products: 'Products', settings: 'Store settings' }" :key="name" type="button" :class="{ on: tab === name }" :aria-pressed="tab === name" :disabled="!store && name !== 'settings'" @click="open(name)">{{ label }}<b v-if="name === 'orders' && counts.new">{{ counts.new }}</b></button>
      </nav>
      <p v-if="message" class="os-ok" role="status">{{ message }}</p>
      <p v-if="failure" class="os-bad" role="alert">{{ failure }}</p>

      <section v-if="tab === 'orders'">
        <form class="os-bar" @submit.prevent="loadOrders()">
          <button type="button" :class="{ on: !orderFilter.status }" @click="pickStatus('')">All</button>
          <button v-for="(label, key) in statuses" :key="key" type="button" :class="{ on: orderFilter.status === key }" @click="pickStatus(key)">{{ label }} {{ counts[key] || 0 }}</button>
          <input v-model="orderFilter.search" type="search" placeholder="Order number, name or mobile" aria-label="Search orders">
          <button>Search</button>
        </form>
        <p v-if="!orders.data.length" class="os-empty">{{ loadingOrders ? 'Loading…' : 'No orders here yet. Share your store link with customers to get the first one.' }}</p>
        <article v-for="order in orders.data" :key="order.id" class="os-order">
          <div class="os-order-head"><div><strong>{{ order.order_number }}</strong> <span :class="['os-tag', order.status]">{{ statuses[order.status] }}</span><small>{{ when(order.created_at) }}</small></div><b>{{ money(order.grand_total) }}</b></div>
          <div class="os-order-body">
            <ul><li v-for="item in order.items" :key="item.id">{{ item.product_name }} <small>{{ item.option_label }} × {{ item.count }}</small><span>{{ money(item.line_total) }}</span></li><li v-if="Number(order.delivery_charge)"><small>Delivery</small><span>{{ money(order.delivery_charge) }}</span></li></ul>
            <div><strong>{{ order.customer_name }}</strong> <a :href="`tel:${order.mobile}`">{{ order.mobile }}</a><p>{{ order.address }}, {{ order.city }} - {{ order.pincode }}</p><p v-if="order.note">Note: {{ order.note }}</p><p>Payment: {{ order.payment_method === 'cod' ? 'Cash on delivery' : 'UPI. Check your UPI app before sending' }}</p><p v-if="order.voucher">Bill <a :href="`/app/sales/invoices/${order.voucher.id}/print`" target="_blank" rel="noopener">{{ order.voucher.invoice_number }}</a>, {{ Number(order.voucher.balance_amount) > 0 ? `${money(order.voucher.balance_amount)} to collect` : 'paid' }}</p><p v-if="order.cancel_reason">Cancelled: {{ order.cancel_reason }}</p></div>
          </div>
          <div class="os-order-foot">
            <button v-if="steps[order.status]" type="button" class="os-main" :disabled="busy === order.id" @click="act(order, steps[order.status].action)">{{ busy === order.id ? 'Please wait…' : steps[order.status].label }}</button>
            <a v-if="order.link" :href="order.link" target="_blank" rel="noopener">Customer's order page</a>
            <button v-if="canCancel(order)" type="button" class="os-danger" :disabled="busy === order.id" @click="act(order, 'cancel')">Cancel order</button>
          </div>
        </article>
        <div v-if="orders.last_page > 1" class="os-pages"><button type="button" :disabled="orders.current_page <= 1" @click="loadOrders(orders.current_page - 1)">Previous</button><span>Page {{ orders.current_page }} of {{ orders.last_page }}</span><button type="button" :disabled="orders.current_page >= orders.last_page" @click="loadOrders(orders.current_page + 1)">Next</button></div>
      </section>

      <section v-if="tab === 'products'">
        <p class="os-note"><b>{{ online }}</b> products online<template v-if="product_limit"> of {{ product_limit }} in your plan</template>. The price is the Online Price in Product Master, or the Selling Price when that is empty. Products with variants or serial numbers cannot be sold online yet.</p>
        <form class="os-bar" @submit.prevent="loadProducts()">
          <button v-for="(label, key) in { all: 'All', online: 'Online', ready: 'Ready to add' }" :key="key" type="button" :class="{ on: productFilter.filter === key }" @click="productFilter.filter = key; loadProducts()">{{ label }}</button>
          <input v-model="productFilter.search" type="search" placeholder="Product name or SKU" aria-label="Search products"><button>Search</button>
        </form>
        <div v-if="chosen.length" class="os-chosen"><span>{{ chosen.length }} selected</span><button type="button" class="os-main" @click="saveProducts(chosen, { visible: true })">Show online</button><button type="button" @click="saveProducts(chosen, { visible: false })">Hide</button></div>
        <form v-if="seo.id" class="os-seo" @submit.prevent="saveProducts([seo.id], { seo_title: seo.seo_title, seo_description: seo.seo_description })">
          <strong>Google text for {{ seo.name }}</strong>
          <label>Title <small>{{ seo.seo_title.length }}/70. Empty uses the product name.</small><input v-model="seo.seo_title" maxlength="70"></label>
          <label>Description <small>{{ seo.seo_description.length }}/170. Empty uses the product description.</small><textarea v-model="seo.seo_description" rows="2" maxlength="170"></textarea></label>
          <div><button class="os-main">Save</button> <button type="button" @click="seo.id = null">Close</button></div>
        </form>
        <div class="os-table"><table>
          <thead><tr><th><input v-model="allChosen" type="checkbox" aria-label="Select all on this page"></th><th>Product</th><th>Price with GST</th><th>Online</th><th>On top</th><th></th></tr></thead>
          <tbody>
            <tr v-for="p in products.data" :key="p.id">
              <td><input v-model="chosen" type="checkbox" :value="p.id" :disabled="!p.options.length" :aria-label="`Select ${p.name}`"></td>
              <td><div class="os-product"><img v-if="p.image" :src="p.image" alt="" width="40" height="40" loading="lazy"><span v-else>No photo</span><div><strong>{{ p.name }}</strong><small>{{ p.sku }}</small></div></div></td>
              <td><template v-if="p.options.length"><div v-for="o in p.options" :key="o.label">{{ money(o.price) }} <small>{{ o.label }}</small></div></template><span v-else class="os-missing">Add a price first</span></td>
              <td><input type="checkbox" :checked="p.visible" :disabled="!p.options.length && !p.visible" :aria-label="`Show ${p.name} online`" @change="saveProducts([p.id], { visible: $event.target.checked })"></td>
              <td><input type="checkbox" :checked="p.featured" :disabled="!p.visible" :aria-label="`Show ${p.name} at the top`" @change="saveProducts([p.id], { featured: $event.target.checked })"></td>
              <td><button type="button" @click="editSeo(p)">Google text</button></td>
            </tr>
          </tbody>
        </table></div>
        <p v-if="!products.data.length" class="os-empty">{{ loadingProducts ? 'Loading…' : 'No products found.' }}</p>
        <div v-if="products.last_page > 1" class="os-pages"><button type="button" :disabled="products.current_page <= 1" @click="loadProducts(products.current_page - 1)">Previous</button><span>Page {{ products.current_page }} of {{ products.last_page }}</span><button type="button" :disabled="products.current_page >= products.last_page" @click="loadProducts(products.current_page + 1)">Next</button></div>
      </section>

      <form v-if="tab === 'settings'" class="os-form" @submit.prevent="save">
        <fieldset><legend>Store</legend>
          <label class="wide os-check"><input v-model="form.is_published" type="checkbox"> Store is open for customers</label>
          <label>Store name<input v-model="form.name" required maxlength="120"></label>
          <label>Store link<span class="os-link"><small>{{ store_base }}</small><input v-model="form.slug" required maxlength="60"></span><em v-if="errors.slug">{{ errors.slug }}</em></label>
          <label>Branch<select v-model="form.branch_id" required @change="branchChanged"><option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option></select></label>
          <label>Sell stock from<select v-model="form.warehouse_id" required><option v-for="w in branchWarehouses" :key="w.id" :value="w.id">{{ w.name }}</option></select><em v-if="errors.warehouse_id">{{ errors.warehouse_id }}</em></label>
          <label>Phone<input v-model="form.phone" maxlength="20"></label>
          <label>WhatsApp number<input v-model="form.whatsapp" inputmode="numeric" maxlength="10"><em v-if="errors.whatsapp">{{ errors.whatsapp }}</em></label>
          <label>Email<input v-model="form.email" type="email"></label>
          <label>FSSAI number (food)<input v-model="form.fssai" inputmode="numeric" maxlength="14"><em v-if="errors.fssai">{{ errors.fssai }}</em></label>
          <label class="wide">Shop address<input v-model="form.address" maxlength="500"></label>
        </fieldset>
        <fieldset><legend>Theme</legend>
          <div class="wide os-themes"><label v-for="(label, key) in themes" :key="key" :class="{ on: form.theme === key }"><input v-model="form.theme" type="radio" :value="key" @change="pickTheme(key)"><i :class="['os-look', key]" :style="{ '--c': theme_colors[key] }" aria-hidden="true"><b></b><b></b><b></b><b></b></i><strong>{{ label }}</strong><small>{{ themeNotes[key] }}</small></label></div>
          <label>Main colour<span class="os-link"><input v-model="form.primary_color" type="color"><input v-model="form.primary_color" maxlength="7" aria-label="Colour code"></span><em v-if="errors.primary_color">{{ errors.primary_color }}</em></label>
          <label>Heading on the first page<input v-model="form.headline" maxlength="120" placeholder="Fresh spices from Haridwar"></label>
          <label class="wide">Line below it<input v-model="form.tagline" maxlength="255"></label>
          <label>Offer heading <small>Empty shows your biggest real discount.</small><input v-model="form.offer_title" maxlength="60" placeholder="Diwali offer"></label>
          <label>Offer line<input v-model="form.offer_text" maxlength="120"></label>
          <label class="wide">Your promises <small>Up to 4 lines, like: Easy returns | Within 7 days. Empty uses your delivery and payment settings.</small><textarea v-model="form.highlights" rows="4" maxlength="600"></textarea></label>
          <div v-for="kind in ['logo', 'banner', 'offer']" :key="kind" class="os-pic"><span>{{ { logo: 'Logo', banner: 'Banner (wide picture, main subject on the right)', offer: 'Offer picture' }[kind] }}</span><img v-if="store?.[`${kind}_url`]" :src="store[`${kind}_url`]" :alt="kind"><input type="file" accept="image/png,image/jpeg,image/webp" :disabled="!store || saving" :aria-label="`Choose ${kind}`" @change="upload(kind, $event)"><small>{{ store ? 'JPG, PNG or WebP, up to 3 MB' : 'Save the store first' }}</small></div>
          <em v-if="errors.image" class="wide">{{ errors.image }}</em>
        </fieldset>
        <fieldset><legend>Delivery and payment</legend>
          <label>Delivery charge (₹)<input v-model="form.delivery_charge" type="number" min="0" step="0.01" required></label>
          <label>Free delivery from (₹, optional)<input v-model="form.free_delivery_above" type="number" min="0" step="0.01"></label>
          <label>Minimum order (₹)<input v-model="form.minimum_order" type="number" min="0" step="0.01" required></label>
          <label class="wide">Deliver only to these PIN codes <small>Leave empty to deliver everywhere.</small><textarea v-model="form.pincodes" rows="2" placeholder="249401, 249407"></textarea></label>
          <label class="os-check"><input v-model="form.cod_enabled" type="checkbox"> Cash on delivery</label>
          <label class="os-check"><input v-model="form.upi_enabled" type="checkbox" :disabled="!upi_ready && !form.upi_enabled"> UPI QR <small>{{ upi_ready ? 'You check each payment yourself.' : 'Add your UPI ID in Settings first.' }}</small></label>
          <em v-if="errors.cod_enabled || errors.upi_enabled" class="wide">{{ errors.cod_enabled || errors.upi_enabled }}</em>
        </fieldset>
        <fieldset><legend>Google and pages</legend>
          <label>Title on Google <small>{{ form.seo_title.length }}/70</small><input v-model="form.seo_title" maxlength="70" :placeholder="form.name"></label>
          <label>Description on Google <small>{{ form.seo_description.length }}/170</small><input v-model="form.seo_description" maxlength="170"></label>
          <label>Google Analytics ID<input v-model="form.analytics_id" placeholder="G-XXXXXXXXXX"><em v-if="errors.analytics_id">{{ errors.analytics_id }}</em></label>
          <label>Search Console code<input v-model="form.search_console"><em v-if="errors.search_console">{{ errors.search_console }}</em></label>
          <label class="wide">About us<textarea v-model="form.about" rows="4" maxlength="5000"></textarea></label>
          <label class="wide">Delivery and return policy<textarea v-model="form.policy" rows="4" maxlength="5000"></textarea></label>
        </fieldset>
        <div class="os-save"><button class="os-main" :disabled="saving">{{ saving ? 'Saving…' : 'Save store' }}</button></div>
      </form>
    </div>
  </Layout>
</template>

<style scoped>
.os{display:grid;gap:14px;color:#344159;font-size:13px}.os section{display:grid;gap:12px}
button,input,select,textarea{min-height:38px;padding:7px 11px;border:1px solid #cfd8e5;border-radius:8px;background:#fff;color:#142139;font:inherit}button{font-weight:700;cursor:pointer}button:disabled{opacity:.55;cursor:default}input[type=checkbox],input[type=radio]{width:18px;min-height:18px;margin:0}input[type=color]{width:52px;padding:3px}
a{color:#2457d6;font-weight:700}small{color:#5d687b}em{color:#b42318;font-style:normal;font-size:12px}
.os-main,.os-bar .on{background:#2457d6;border-color:#2457d6;color:#fff}.os-danger{color:#b42318;margin-left:auto}
.os-state{grid-template-columns:1fr auto!important;align-items:center;padding:14px 16px;border:1px solid #e0e6ef;border-radius:10px;background:#fff}.os-state div{display:flex;flex-wrap:wrap;gap:4px 16px;overflow-wrap:anywhere}
.os-tabs{display:flex;gap:4px;overflow-x:auto;border-bottom:1px solid #d8e0eb}.os-tabs button{border:0;border-radius:0;background:none;color:#5d687b;white-space:nowrap}.os-tabs .on{color:#142139;box-shadow:inset 0 -3px #2457d6}.os-tabs b{margin-left:6px;padding:1px 7px;border-radius:10px;background:#b42318;color:#fff}
.os-ok,.os-bad,.os-note{margin:0;padding:10px 14px;border-radius:8px;background:#e7f6ea;color:#17602c}.os-bad{background:#fdecea;color:#8a1c12}.os-note{background:#eef2f8;color:#344159}.os-empty{padding:26px 0;color:#5d687b}
.os-bar,.os-chosen,.os-pages{display:flex;flex-wrap:wrap;gap:8px;align-items:center}.os-bar input{flex:1;min-width:200px}.os-chosen{padding:10px 14px;border-radius:8px;background:#e8efff}.os-pages{justify-content:center}
.os-order{border:1px solid #e0e6ef;border-radius:10px;background:#fff}.os-order-head,.os-order-foot{display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between;padding:12px 16px}.os-order-head b{font-size:17px;color:#142139}.os-order-head small{margin-left:10px}.os-order-foot{justify-content:flex-start;border-top:1px solid #edf1f6}
.os-order-body{display:grid;grid-template-columns:1fr 1fr;gap:24px;padding:0 16px 14px}.os-order ul{margin:0;padding:0;list-style:none}.os-order li{display:flex;gap:8px;padding:4px 0}.os-order li span{margin-left:auto}.os-order p{margin:4px 0}
.os-tag{padding:3px 9px;border-radius:12px;background:#eef2f7;font-size:12px;font-weight:700}.os-tag.new{background:#fff0d6;color:#7a4b00}.os-tag.accepted,.os-tag.billed,.os-tag.dispatched{background:#e8efff;color:#1f49b5}.os-tag.delivered{background:#e7f6ea;color:#17602c}.os-tag.cancelled{background:#fdecea;color:#8a1c12}
.os-table{overflow:auto;border:1px solid #e0e6ef;border-radius:10px;background:#fff}table{width:100%;border-collapse:collapse}th,td{padding:10px 12px;border-bottom:1px solid #edf1f6;text-align:left}.os-product{display:flex;gap:10px;align-items:center;min-width:200px}.os-product>span{width:40px;color:#5d687b;font-size:11px}.os-product img{object-fit:contain}.os-product small{display:block}.os-missing{color:#8a5a00}
.os-seo,.os-form fieldset{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin:0;padding:16px;border:1px solid #e0e6ef;border-radius:10px;background:#fff}.os-seo>*{grid-column:1/-1}.os-form{display:grid;gap:14px}.os-form legend{padding:0 6px;color:#142139;font-size:15px;font-weight:800}.wide{grid-column:1/-1}
label{font-weight:700}.os-form label>input:not([type=checkbox]):not([type=radio]),.os-form label>select,.os-form label>textarea,.os-seo label>input,.os-seo label>textarea{display:block;width:100%;margin-top:4px;font-weight:400}label small{font-weight:400}.os-check{display:flex;flex-wrap:wrap;gap:8px;align-items:center}.os-link{display:flex;gap:6px;align-items:center;margin-top:4px}.os-link small{overflow-wrap:anywhere}.os-link input:not([type=color]){flex:1;min-width:110px;font-weight:400}
.os-themes{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px}.os-themes label{display:grid;gap:4px;padding:12px;border:1px solid #cfd8e5;border-radius:8px;cursor:pointer}.os-themes .on{border-color:#2457d6;box-shadow:inset 0 0 0 1px #2457d6}.os-look{--t:color-mix(in srgb,var(--c) 18%,#fff);display:grid;grid-template-columns:repeat(3,1fr);gap:4px;height:84px;padding:5px;border-top:7px solid var(--c);border-radius:5px;background:#f6f7f9}.os-look b{border-radius:2px;background:#fff;box-shadow:0 0 0 1px #dfe4ec}.os-look b:first-child{grid-column:1/-1;height:32px;background:var(--t);box-shadow:none}.os-look.fresh b:nth-child(2),.os-look.classic b:first-child{background:var(--c)}.os-look.style{border-top-width:3px}.os-look.living b:not(:first-child){background:var(--t)}.os-look.beauty b:not(:first-child){border-radius:12px;background:var(--t)}
.os-pic{display:grid;gap:6px;justify-items:start}.os-pic span{font-weight:700}.os-pic img{max-width:180px;max-height:90px;object-fit:contain}.os-pic input{max-width:100%}.os-save{position:sticky;bottom:0;padding:10px 0;background:#f4f7fb}
@media(max-width:720px){.os-order-body,.os-seo,.os-form fieldset{grid-template-columns:minmax(0,1fr)}}
</style>
