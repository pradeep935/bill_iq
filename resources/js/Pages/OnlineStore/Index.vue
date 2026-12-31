<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import Layout from '../Layout.vue';
import { FIELD_LABELS, SECTION_OF, openBlockers, paymentOn, validateStore } from './storeRules.js';

const props = defineProps({
  page: { type: String, default: 'online-store' },
  title: { type: String, default: 'Online Store' },
  initial_tab: { type: String, default: null },
  store: { type: Object, default: null },
  defaults: { type: Object, default: () => ({}) },
  store_base: { type: String, default: '' },
  upi_ready: { type: Boolean, default: false },
  online_products: { type: Number, default: 0 },
  themes: { type: Object, default: () => ({}) },
  theme_colors: { type: Object, default: () => ({}) },
  product_limit: { type: Number, default: null },
  expires_on: { type: String, default: null },
  branches: { type: Array, default: () => [] },
  warehouses: { type: Array, default: () => [] },
});

const startTab = () => (!props.store ? 'settings' : ['orders', 'products', 'settings'].includes(props.initial_tab) ? props.initial_tab : 'orders');
const tab = ref(startTab());
// The menu on the left shows which of the three screens is open.
const menuPage = computed(() => (tab.value === 'products' ? 'online-store-products' : tab.value === 'settings' ? 'online-store-settings' : 'online-store'));
const message = ref('');
const money = (v) => '₹' + Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const errorText = (e) => Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'Could not save. Check your internet and try again.';
let fade;
const later = () => { clearTimeout(fade); fade = setTimeout(() => { message.value = ''; }, 5000); };
// A small note for something that went well. Anything the owner must read or decide opens a dialog instead.
const say = (text) => { message.value = text; later(); };

// Dialogs: one place for every warning, question and result, so nothing is a browser pop-up.
const dlg = ref(null);
const dialog = (d) => { dlg.value = { kind: 'info', buttons: [{ label: 'OK', primary: true }], ...d }; };
const closeDlg = () => { dlg.value = null; };
const press = (b) => { closeDlg(); b.run?.(); };
const dismiss = () => { if (!dlg.value) return; if (dlg.value.kind === 'ask') press(dlg.value.buttons[0]); else closeDlg(); };
const ask = (d) => new Promise((resolve) => {
  dlg.value = { kind: 'ask', ...d, buttons: [{ label: d.no || 'Cancel', run: () => resolve(false) }, { label: d.yes || 'Yes', primary: true, danger: d.danger, run: () => resolve(true) }] };
});
const fail = (e) => dialog({ kind: 'err', title: 'Something went wrong', text: errorText(e) });
const dialogIcon = { warn: '!', ok: '✓', ask: '?', err: '×', info: 'i' };
const onKey = (event) => { if (event.key === 'Escape') dismiss(); };
onMounted(() => window.addEventListener('keydown', onKey));
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
watch(dlg, (d) => { if (d) nextTick(() => document.querySelector('.os-dlg .primary')?.focus()); });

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
// Cancelling asks for a reason on the order itself, not in a browser pop-up.
const cancelling = ref(null);
const cancelReason = ref('');
const startCancel = (order) => { cancelling.value = order.id; cancelReason.value = ''; };
const flow = ['new', 'accepted', 'billed', 'dispatched', 'delivered'];
const act = async (order, action, reason = null) => {
  busy.value = order.id;
  try {
    const { data } = await axios.post(`/app/online-store/orders/${order.id}`, { action, reason });
    say(`${order.order_number}: ${data.message}`);
  } catch (e) { fail(e); } finally {
    busy.value = null;
    cancelling.value = null;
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
// The promises are four boxes (heading and detail), saved as one line each, so nobody has to remember a format.
const parsePromises = (text) => {
  const rows = String(text || '').split(/\r?\n/).map((l) => l.trim()).filter(Boolean).slice(0, 4).map((line) => {
    const at = line.indexOf('|');
    return at < 0 ? { t: line, d: '' } : { t: line.slice(0, at).trim(), d: line.slice(at + 1).trim() };
  });
  while (rows.length < 4) rows.push({ t: '', d: '' });
  return rows;
};
const promises = reactive(parsePromises(form.highlights));
const promiseHints = [{ t: 'Fresh stock', d: 'Packed after you order' }, { t: 'Home delivery', d: 'Safe and on time' }, { t: 'Easy returns', d: 'Within 7 days' }, { t: 'Need help?', d: 'Call or WhatsApp us' }];
const tidy = (row, key) => { row[key] = String(row[key]).replace(/[|\r\n]+/g, ' '); };
watch(promises, () => {
  form.highlights = promises.filter((r) => r.t.trim() || r.d.trim()).map((r) => (r.d.trim() ? `${r.t.trim()} | ${r.d.trim()}` : r.t.trim())).join('\n');
}, { deep: true });
const errors = ref({});
const clientErrors = ref({});
const err = (key) => errors.value[key] || clientErrors.value[key] || '';
const saving = ref(false);
// Tells the owner whether what is on the screen is already saved.
const saved = ref(JSON.stringify(form));
const unsaved = computed(() => JSON.stringify(form) !== saved.value);
const parts = [['os-store', 'Store details'], ['os-look', 'Look of the store'], ['os-pay', 'Delivery and payment'], ['os-google', 'Google and pages']];
const jump = (id) => document.getElementById(id)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
const themeNotes = { fresh: 'Offer card beside the products. For grocery, organic food and daily needs.', classic: 'Strong colour banner and clean product cards. For electronics and general stores.', style: 'Tall photos and a wide offer. For fashion and lifestyle.', living: 'Big category pictures first. For furniture and home decor.', beauty: 'Soft colours and centred products. For cosmetics and skincare.' };
// A theme brings its own colour, unless the shop has already picked one of its own.
const pickTheme = (key) => {
  const usual = [...Object.values(props.theme_colors), '#1f7a4d'];
  if (usual.includes(form.primary_color.toLowerCase())) form.primary_color = props.theme_colors[key] || form.primary_color;
};
const branchWarehouses = computed(() => props.warehouses.filter((w) => Number(w.branch_id) === Number(form.branch_id)));
const branchChanged = () => { form.warehouse_id = branchWarehouses.value[0]?.id || ''; };
const field = (key) => (['logo', 'banner', 'offer'].includes(key) ? 'image' : key);
// Takes the owner to a field, opens its part of the settings and makes it flash so it is easy to find.
const goField = (key) => {
  tab.value = 'settings';
  nextTick(() => {
    const el = document.getElementById('f-' + key) || document.getElementById(SECTION_OF[key] || 'os-store');
    el?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    setTimeout(() => { el?.focus?.({ preventScroll: true }); el?.classList.add('os-flash'); setTimeout(() => el?.classList.remove('os-flash'), 2400); }, 350);
  });
};
const showProblems = (bad, title = 'Please fix this first') => {
  const keys = Object.keys(bad).map(field).filter((k, i, all) => all.indexOf(k) === i);
  const text = (k) => bad[k] || bad.logo || bad.banner || bad.offer;
  dialog({
    kind: 'warn', title, text: keys.length > 1 ? `${keys.length} things need your attention. Press Fix to go to each one.` : 'One thing needs your attention.',
    list: keys.map((k) => ({ key: k, label: FIELD_LABELS[k] || 'Problem', text: text(k) })),
    buttons: [{ label: 'Show me', primary: true, run: () => goField(keys[0]) }],
  });
};
const fixItem = (item) => { closeDlg(); goField(item.key); };
const send = (url, data, done, after) => router.post(url, data, {
  preserveScroll: true, preserveState: true,
  onStart: () => { saving.value = true; errors.value = {}; },
  onError: (e) => { errors.value = { ...e, ...Object.fromEntries(Object.entries(e).map(([k, v]) => [field(k), v])) }; showProblems(e, 'Could not save'); },
  onSuccess: () => { if (done) say(done); saved.value = JSON.stringify(form); after?.(); }, onFinish: () => { saving.value = false; },
});
// Pictures picked before the store exists wait here and are saved together with it.
const waiting = reactive({ logo: null, banner: null, offer: null });
const preview = reactive({ logo: '', banner: '', offer: '' });
const ctx = () => ({ branches: props.branches, warehouses: props.warehouses });
const clearPictures = (files) => Object.keys(files).forEach((k) => { waiting[k] = null; preview[k] = ''; });
// Checks the form on the screen first, in plain words, and only then sends it.
const save = async (opts = {}) => {
  clientErrors.value = validateStore(form, ctx());
  if (Object.keys(clientErrors.value).length) { showProblems(clientErrors.value); return; }
  let goProducts = false;
  if (form.is_published && !props.online_products && !opts.skipEmpty) {
    const openAnyway = await ask({ kind: 'warn', title: 'No products are online yet', text: 'The store will open, but customers will see an empty shop. It is better to choose products first.', yes: 'Open anyway', no: 'Save closed, add products' });
    if (!openAnyway) { form.is_published = false; goProducts = true; }
  }
  const first = !props.store;
  const wasOpen = Boolean(props.store?.is_published);
  const files = Object.fromEntries(Object.entries(waiting).filter(([, f]) => f));
  send('/app/online-store', { ...form, ...files }, null, () => {
    clearPictures(files);
    clientErrors.value = {};
    afterSave({ first, wasOpen, goProducts });
  });
};
// Tells the owner what just happened and what comes next, instead of leaving a quiet "saved".
const afterSave = ({ first, wasOpen, goProducts }) => {
  const link = props.store?.link;
  if (form.is_published && !wasOpen) {
    dialog({ kind: 'ok', title: 'Your store is open!', text: 'Customers can now order from this link. Share it on WhatsApp, Instagram and your shop board.', link,
      buttons: [{ label: 'Copy link', run: copyLink }, { label: 'View store', primary: true, run: () => window.open(link, '_blank', 'noopener') }] });
  } else if (goProducts) {
    dialog({ kind: 'ok', title: 'Store saved', text: 'It is closed for now. Choose the products customers will see, then open the store.', buttons: [{ label: 'Choose products', primary: true, run: () => open('products') }] });
  } else if (first) {
    dialog({ kind: 'ok', title: 'Store saved', text: 'Your store is saved, but it is still closed. Customers cannot see it yet.', steps: ['Open Products and tick what you want to sell online.', 'Add logo and banner pictures (you can do it now).', 'Press Open store when the checklist is complete.'],
      buttons: [{ label: 'Later' }, { label: 'Choose products', primary: true, run: () => open('products') }] });
  } else if (!form.is_published && wasOpen) {
    say('Store is closed. Customers cannot see it now.');
  } else {
    say('Changes saved.');
  }
};
// One button to open or close the store, with a question first and a list of what is missing.
const toggleOpen = async () => {
  if (!props.store) return;
  if (props.store.is_published) {
    if (!(await ask({ kind: 'warn', title: 'Close your store?', text: 'Customers will not be able to see it or order. Orders you already have stay safe.', yes: 'Close store', danger: true }))) return;
    form.is_published = false;
    save({ skipEmpty: true });
    return;
  }
  const blockers = openBlockers(form, ctx());
  if (blockers.length) { tab.value = 'settings'; showProblems(Object.fromEntries(blockers.map((b) => [b.key, b.text])), 'Not ready to open yet'); return; }
  const empty = !props.online_products;
  const yes = await ask({ kind: 'ask', title: 'Open your store?', text: empty ? 'Customers will be able to order, but no products are online yet, so the shop will look empty.' : 'Customers will be able to see your products and place orders.', yes: 'Open store' });
  if (!yes) return;
  form.is_published = true;
  save({ skipEmpty: true });
};
// Ticking "Store is open" before it is ready explains what is missing instead of failing later.
watch(() => form.is_published, (on) => {
  if (!on || props.store?.is_published) return;
  const blockers = openBlockers(form, ctx());
  if (blockers.length) {
    form.is_published = false;
    // The value went true and back to false in one step, so the box on the screen has to be un-ticked by hand.
    nextTick(() => { const box = document.getElementById('f-is_published'); if (box) box.checked = false; });
    showProblems(Object.fromEntries(blockers.map((b) => [b.key, b.text])), 'Not ready to open yet');
  }
});
// What is still left before customers can see the store.
const checklist = computed(() => {
  const bad = validateStore({ ...form, is_published: true }, ctx());
  return [
    { ok: Boolean(props.store), text: 'Store details saved', fix: 'Fill the details and press Save store', key: 'name' },
    { ok: !bad.branch_id && !bad.warehouse_id, text: 'Branch and warehouse chosen', fix: 'Choose them in Store details', key: bad.branch_id ? 'branch_id' : 'warehouse_id' },
    { ok: paymentOn(form), text: 'A way to pay is on (Cash on delivery or UPI)', fix: 'Turn one on in Delivery and payment', key: 'cod_enabled' },
    { ok: props.online_products > 0, text: 'At least one product is shown online', fix: 'Choose products', products: true },
    { ok: Boolean((form.phone || form.whatsapp) && form.address), text: 'Phone and shop address, so customers can trust you', fix: 'Add them in Store details', key: form.address ? 'whatsapp' : 'address', optional: true },
  ];
});
const readyToOpen = computed(() => checklist.value.filter((i) => !i.optional).every((i) => i.ok));
const doneCount = computed(() => checklist.value.filter((i) => i.ok).length);
const fixCheck = (item) => { if (item.products) { if (props.store) open('products'); else goField('name'); } else goField(item.key); };
const upload = (kind, event) => {
  const image = event.target.files[0];
  event.target.value = '';
  if (!image) return;
  if (!props.store) { waiting[kind] = image; preview[kind] = URL.createObjectURL(image); return; }
  send('/app/online-store/image', { kind, image }, 'Picture saved.');
};
const removePicture = async (kind) => {
  const name = { logo: 'logo', banner: 'banner', offer: 'offer picture' }[kind];
  if (await ask({ kind: 'warn', title: `Remove the ${name}?`, text: 'The store will show without it. You can add a new picture any time.', yes: 'Remove', danger: true })) send('/app/online-store/image', { kind }, 'Picture removed.');
};
const dropWaiting = (kind) => { waiting[kind] = null; preview[kind] = ''; };
const copyLink = async () => {
  try { await navigator.clipboard.writeText(props.store.link); say('Link copied.'); } catch { say(props.store.link); }
};

const open = async (name) => {
  if (tab.value === 'settings' && name !== 'settings' && props.store && unsaved.value) {
    const leave = await ask({ kind: 'warn', title: 'Leave without saving?', text: 'You changed some settings that are not saved yet.', yes: 'Leave without saving', no: 'Stay here', danger: true });
    if (!leave) return;
    Object.assign(form, JSON.parse(saved.value));
    promises.splice(0, promises.length, ...parsePromises(form.highlights));
    clientErrors.value = {};
  }
  message.value = '';
  tab.value = name;
  if (name === 'orders') loadOrders();
  if (name === 'products') loadProducts();
};
onMounted(() => {
  if (props.store) { if (tab.value === 'products') loadProducts(); else if (tab.value !== 'settings') loadOrders(); }
});
// A menu link to another screen of this same page only changes the address.
watch(() => props.initial_tab, () => { if (props.store) open(startTab()); });
</script>

<template>
  <Layout :page="menuPage" :title="title">
    <template #topbar-title><div class="bill-page-title"><span>ONLINE STORE</span><h1>Online Store</h1><p>Orders from your website use the same stock and bills as your shop.</p></div></template>

    <div class="os">
      <section class="os-state">
        <div>
          <span :class="['os-pill', store?.is_published ? 'on' : 'off']">{{ !store ? 'Not set up' : store.is_published ? 'Open' : 'Closed' }}</span>
          <strong>{{ !store ? 'Your store is not set up yet' : store.is_published ? 'Customers can order from your store' : 'Your store is closed. Customers cannot see it' }}</strong>
          <a v-if="store" :href="store.link" target="_blank" rel="noopener">{{ store.link }}</a>
          <small v-if="expires_on">Valid until {{ expires_on.split('-').reverse().join('/') }}</small>
          <span v-if="store?.domain_link" class="os-own">Own address: <a :href="store.domain_link" target="_blank" rel="noopener">{{ store.domain }}</a></span>
        </div>
        <div v-if="store" class="os-state-go"><button type="button" :class="store.is_published ? 'os-close' : 'os-main'" :disabled="saving" @click="toggleOpen">{{ store.is_published ? 'Close store' : 'Open store' }}</button><button type="button" @click="copyLink">Copy link</button><a :href="store.link" target="_blank" rel="noopener" class="os-view">View store</a></div>
      </section>

      <section v-if="!store?.is_published" class="os-ready" aria-label="Before you open the store">
        <header><strong>Get your store ready</strong><span>{{ doneCount }} of {{ checklist.length }} done</span></header>
        <div class="os-bar-track" aria-hidden="true"><i :style="{ width: (doneCount / checklist.length * 100) + '%' }"></i></div>
        <ul>
          <li v-for="item in checklist" :key="item.text" :class="{ ok: item.ok }">
            <i aria-hidden="true">{{ item.ok ? '✓' : item.optional ? '–' : '' }}</i>
            <span>{{ item.text }}<small v-if="item.optional && !item.ok"> (recommended)</small></span>
            <button v-if="!item.ok" type="button" @click="fixCheck(item)">{{ item.fix }}</button>
          </li>
        </ul>
        <p v-if="store && readyToOpen" class="os-ready-go">Everything needed is done. <button type="button" class="os-main" :disabled="saving" @click="toggleOpen">Open store</button></p>
      </section>

      <nav class="os-tabs" aria-label="Online store">
        <button v-for="(label, name) in { orders: 'Orders', products: 'Products', settings: 'Store settings' }" :key="name" type="button" :class="{ on: tab === name }" :aria-pressed="tab === name" :disabled="!store && name !== 'settings'" @click="open(name)">{{ label }}<b v-if="name === 'orders' && counts.new">{{ counts.new }}</b></button>
      </nav>
      <div class="os-toasts" aria-live="polite">
        <p v-if="message" class="os-ok" role="status">{{ message }}<button type="button" aria-label="Close message" @click="message = ''">×</button></p>
      </div>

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
          <ol v-if="order.status !== 'cancelled'" class="os-flow" aria-label="Order progress"><li v-for="(step, i) in flow" :key="step" :class="{ done: flow.indexOf(order.status) > i, now: order.status === step }">{{ statuses[step] }}</li></ol>
          <div class="os-order-body">
            <ul><li v-for="item in order.items" :key="item.id">{{ item.product_name }} <small>{{ item.option_label }} × {{ item.count }}</small><span>{{ money(item.line_total) }}</span></li><li v-if="Number(order.delivery_charge)"><small>Delivery</small><span>{{ money(order.delivery_charge) }}</span></li></ul>
            <div><strong>{{ order.customer_name }}</strong> <a :href="`tel:${order.mobile}`">{{ order.mobile }}</a><p>{{ order.address }}, {{ order.city }} - {{ order.pincode }}</p><p v-if="order.note">Note: {{ order.note }}</p><p>Payment: {{ order.payment_method === 'cod' ? 'Cash on delivery' : 'UPI. Check your UPI app before sending' }}</p><p v-if="order.voucher">Bill <a :href="`/app/sales/invoices/${order.voucher.id}/print`" target="_blank" rel="noopener">{{ order.voucher.invoice_number }}</a>, {{ Number(order.voucher.balance_amount) > 0 ? `${money(order.voucher.balance_amount)} to collect` : 'paid' }}</p><p v-if="order.cancel_reason">Cancelled: {{ order.cancel_reason }}</p></div>
          </div>
          <div class="os-order-foot">
            <button v-if="steps[order.status]" type="button" class="os-main" :disabled="busy === order.id" @click="act(order, steps[order.status].action)">{{ busy === order.id ? 'Please wait…' : steps[order.status].label }}</button>
            <a v-if="order.link" :href="order.link" target="_blank" rel="noopener">Customer's order page</a>
            <button v-if="canCancel(order) && cancelling !== order.id" type="button" class="os-danger" :disabled="busy === order.id" @click="startCancel(order)">Cancel order</button>
          </div>
          <form v-if="cancelling === order.id" class="os-cancel" @submit.prevent="act(order, 'cancel', cancelReason)">
            <label>Why is this order cancelled? <small>Optional. The customer can see it.</small><input v-model="cancelReason" maxlength="255" placeholder="Item out of stock"></label>
            <div><button class="os-danger-solid" :disabled="busy === order.id">Yes, cancel order</button><button type="button" @click="cancelling = null">Keep order</button></div>
          </form>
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

      <nav v-if="tab === 'settings'" class="os-jump" aria-label="Jump to a part of the settings"><button v-for="[id, label] in parts" :key="id" type="button" @click="jump(id)">{{ label }}</button></nav>
      <form v-if="tab === 'settings'" class="os-form" novalidate @submit.prevent="save()">
        <fieldset id="os-store"><legend>Store details</legend>
          <p class="wide os-hint">Who you are and which stock the store sells from.</p>
          <label class="wide os-check"><input id="f-is_published" v-model="form.is_published" type="checkbox"> Store is open for customers <small>Turn this on only when the checklist at the top is complete.</small></label>
          <label :class="{ bad: err('name') }">Store name<input id="f-name" v-model="form.name" maxlength="120"><em v-if="err('name')">{{ err('name') }}</em></label>
          <label :class="{ bad: err('slug') }">Store link<span class="os-link"><small>{{ store_base }}</small><input id="f-slug" v-model="form.slug" maxlength="60" placeholder="my-shop"></span><em v-if="err('slug')">{{ err('slug') }}</em><small v-else>Small letters, numbers and dashes. This is what customers open.</small></label>
          <label :class="{ bad: err('branch_id') }">Branch<select id="f-branch_id" v-model="form.branch_id" @change="branchChanged"><option v-if="!branches.length" value="">No branch yet</option><option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option></select><em v-if="err('branch_id')">{{ err('branch_id') }}</em></label>
          <label :class="{ bad: err('warehouse_id') }">Sell stock from<select id="f-warehouse_id" v-model="form.warehouse_id"><option v-if="!branchWarehouses.length" value="">No warehouse yet</option><option v-for="w in branchWarehouses" :key="w.id" :value="w.id">{{ w.name }}</option></select><em v-if="err('warehouse_id')">{{ err('warehouse_id') }}</em><small v-else>Online orders reduce stock of this warehouse.</small></label>
          <label>Phone<input id="f-phone" v-model="form.phone" maxlength="20"></label>
          <label :class="{ bad: err('whatsapp') }">WhatsApp number<input id="f-whatsapp" v-model="form.whatsapp" inputmode="numeric" maxlength="10" placeholder="9876543210"><em v-if="err('whatsapp')">{{ err('whatsapp') }}</em></label>
          <label :class="{ bad: err('email') }">Email<input id="f-email" v-model="form.email" type="email"><em v-if="err('email')">{{ err('email') }}</em></label>
          <label :class="{ bad: err('fssai') }">FSSAI number (food)<input id="f-fssai" v-model="form.fssai" inputmode="numeric" maxlength="14"><em v-if="err('fssai')">{{ err('fssai') }}</em></label>
          <label class="wide">Shop address<input id="f-address" v-model="form.address" maxlength="500"></label>
        </fieldset>
        <fieldset id="os-look"><legend>Look of the store</legend>
          <p class="wide os-hint">Pick a theme and colour. Pictures can be added after the store is saved once.</p>
          <div class="wide os-themes"><label v-for="(label, key) in themes" :key="key" :class="{ on: form.theme === key }"><input v-model="form.theme" type="radio" :value="key" @change="pickTheme(key)"><i :class="['os-look', key]" :style="{ '--c': theme_colors[key] }" aria-hidden="true"><b></b><b></b><b></b><b></b></i><strong>{{ label }}</strong><small>{{ themeNotes[key] }}</small></label></div>
          <label :class="{ bad: err('primary_color') }">Main colour<span class="os-link"><input v-model="form.primary_color" type="color"><input id="f-primary_color" v-model="form.primary_color" maxlength="7" aria-label="Colour code"></span><em v-if="err('primary_color')">{{ err('primary_color') }}</em></label>
          <label>Heading on the first page<input v-model="form.headline" maxlength="120" placeholder="Fresh spices from Haridwar"></label>
          <label class="wide">Line below it<input v-model="form.tagline" maxlength="255"></label>
          <label>Offer heading <small>Empty shows your biggest real discount.</small><input v-model="form.offer_title" maxlength="60" placeholder="Diwali offer"></label>
          <label>Offer line<input v-model="form.offer_text" maxlength="120"></label>
          <div id="f-highlights" class="wide os-promises" :class="{ bad: err('highlights') }" tabindex="-1">
            <span class="os-pl">Your promises <small>Four small boxes shown under the banner, like “Easy returns · Within 7 days”. Keep the heading short. Leave all empty to show your delivery and payment details instead.</small></span>
            <div v-for="(row, i) in promises" :key="i" class="os-prow">
              <input v-model="row.t" maxlength="30" :placeholder="promiseHints[i].t" :aria-label="`Promise ${i + 1} heading`" @input="tidy(row, 't')">
              <input v-model="row.d" maxlength="60" :placeholder="promiseHints[i].d" :aria-label="`Promise ${i + 1} detail`" @input="tidy(row, 'd')">
            </div>
            <em v-if="err('highlights')">{{ err('highlights') }}</em>
          </div>
          <div v-for="kind in ['logo', 'banner', 'offer']" :key="kind" class="os-pic"><span>{{ { logo: 'Logo', banner: 'Banner (wide picture, main subject on the right)', offer: 'Offer picture' }[kind] }}</span>
            <img v-if="preview[kind] || store?.[`${kind}_url`]" :src="preview[kind] || store[`${kind}_url`]" :alt="kind">
            <input type="file" accept="image/png,image/jpeg,image/webp" :disabled="saving" :aria-label="`Choose ${kind}`" @change="upload(kind, $event)">
            <small v-if="waiting[kind]">Chosen. It is saved with “Save store”. <a href="#" @click.prevent="dropWaiting(kind)">Undo</a></small>
            <small v-else>JPG, PNG or WebP, up to 3 MB<template v-if="store?.[`${kind}_url`]"> · <a href="#" @click.prevent="removePicture(kind)">Remove</a></template></small></div>
          <em v-if="err('image')" id="f-image" class="wide">{{ err('image') }}</em>
        </fieldset>
        <fieldset id="os-pay"><legend>Delivery and payment</legend>
          <p class="wide os-hint">What customers pay for delivery and how they can pay you.</p>
          <label :class="{ bad: err('delivery_charge') }">Delivery charge (₹)<input id="f-delivery_charge" v-model="form.delivery_charge" type="number" min="0" step="0.01"><em v-if="err('delivery_charge')">{{ err('delivery_charge') }}</em></label>
          <label :class="{ bad: err('free_delivery_above') }">Free delivery from (₹, optional)<input id="f-free_delivery_above" v-model="form.free_delivery_above" type="number" min="0" step="0.01"><em v-if="err('free_delivery_above')">{{ err('free_delivery_above') }}</em></label>
          <label :class="{ bad: err('minimum_order') }">Minimum order (₹)<input id="f-minimum_order" v-model="form.minimum_order" type="number" min="0" step="0.01"><em v-if="err('minimum_order')">{{ err('minimum_order') }}</em></label>
          <label class="wide">Deliver only to these PIN codes <small>Leave empty to deliver everywhere.</small><textarea v-model="form.pincodes" rows="2" placeholder="249401, 249407"></textarea></label>
          <label class="os-check"><input id="f-cod_enabled" v-model="form.cod_enabled" type="checkbox"> Cash on delivery</label>
          <label class="os-check"><input v-model="form.upi_enabled" type="checkbox" :disabled="!upi_ready && !form.upi_enabled"> UPI QR <small>{{ upi_ready ? 'You check each payment yourself.' : 'Add your UPI ID in Settings first.' }}</small></label>
          <em v-if="err('cod_enabled') || err('upi_enabled')" class="wide">{{ err('cod_enabled') || err('upi_enabled') }}</em>
        </fieldset>
        <fieldset id="os-google"><legend>Google and pages</legend>
          <p class="wide os-hint">Optional. Helps people find your store on Google and read your policies.</p>
          <label>Title on Google <small>{{ form.seo_title.length }}/70</small><input v-model="form.seo_title" maxlength="70" :placeholder="form.name"></label>
          <label>Description on Google <small>{{ form.seo_description.length }}/170</small><input v-model="form.seo_description" maxlength="170"></label>
          <label>Google Analytics ID<input v-model="form.analytics_id" placeholder="G-XXXXXXXXXX"><em v-if="err('analytics_id')">{{ err('analytics_id') }}</em></label>
          <label>Search Console code<input v-model="form.search_console"><em v-if="err('search_console')">{{ err('search_console') }}</em></label>
          <label class="wide">About us<textarea v-model="form.about" rows="4" maxlength="5000"></textarea></label>
          <label class="wide">Delivery and return policy<textarea v-model="form.policy" rows="4" maxlength="5000"></textarea></label>
        </fieldset>
        <div class="os-save"><span :class="['os-dirty', { on: unsaved }]">{{ !store ? 'Not saved yet' : unsaved ? 'You have changes that are not saved' : 'All changes are saved' }}</span><button class="os-main" :disabled="saving || (!!store && !unsaved)">{{ saving ? 'Saving…' : store ? 'Save changes' : 'Save store' }}</button></div>
      </form>

      <div v-if="dlg" class="os-dlg" @click.self="dismiss">
        <div class="os-dlg-box" role="alertdialog" aria-modal="true" aria-labelledby="os-dlg-title">
          <i :class="['os-dlg-ic', dlg.kind]" aria-hidden="true">{{ dialogIcon[dlg.kind] }}</i>
          <h2 id="os-dlg-title">{{ dlg.title }}</h2>
          <p v-if="dlg.text">{{ dlg.text }}</p>
          <ul v-if="dlg.list" class="os-dlg-list"><li v-for="item in dlg.list" :key="item.key"><div><b>{{ item.label }}</b><span>{{ item.text }}</span></div><button type="button" @click="fixItem(item)">Fix</button></li></ul>
          <ol v-if="dlg.steps" class="os-dlg-steps"><li v-for="step in dlg.steps" :key="step">{{ step }}</li></ol>
          <code v-if="dlg.link" class="os-dlg-link">{{ dlg.link }}</code>
          <div class="os-dlg-go"><button v-for="b in dlg.buttons" :key="b.label" type="button" :class="{ primary: b.primary, danger: b.danger }" @click="press(b)">{{ b.label }}</button></div>
        </div>
      </div>
    </div>
  </Layout>
</template>

<style scoped>
.os{display:grid;gap:14px;color:#344159;font-size:13px}.os section{display:grid;gap:12px}
button,input,select,textarea{min-height:38px;padding:7px 11px;border:1px solid #cfd8e5;border-radius:8px;background:#fff;color:#142139;font:inherit}button{font-weight:700;cursor:pointer}button:disabled{opacity:.55;cursor:default}input[type=checkbox],input[type=radio]{width:18px;min-height:18px;margin:0}input[type=color]{width:52px;padding:3px}
a{color:#2457d6;font-weight:700}small{color:#5d687b}em{color:#b42318;font-style:normal;font-size:12px}
.os-main,.os-bar .on{background:#2457d6;border-color:#2457d6;color:#fff}.os-danger{color:#b42318;margin-left:auto}
.os-steps{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin:0;padding:0;list-style:none}.os-steps li{display:grid;gap:4px;padding:12px 14px;border:1px solid #dbe5f6;border-radius:10px;background:#f3f7ff}.os-steps b{color:#1a3c8b}.os-steps span{color:#52607a;font-size:13px}@media(max-width:760px){.os-steps{grid-template-columns:1fr}}
.os-state{grid-template-columns:1fr auto!important;align-items:center;padding:14px 16px;border:1px solid #e0e6ef;border-radius:10px;background:#fff}.os-state>div{display:flex;flex-wrap:wrap;gap:4px 14px;align-items:center;overflow-wrap:anywhere}
.os-pill{padding:3px 10px;border-radius:12px;background:#eef2f7;color:#5d687b;font-size:12px;font-weight:800}.os-pill.on{background:#e7f6ea;color:#17602c}.os-pill.off{background:#fff0d6;color:#7a4b00}
.os-state-go{flex-wrap:nowrap!important}.os-view{display:inline-flex;align-items:center;min-height:38px;padding:7px 14px;border-radius:8px;background:#2457d6;color:#fff;text-decoration:none}
.os-toasts{position:fixed;top:78px;right:20px;z-index:60;display:grid;gap:8px;max-width:min(420px,calc(100vw - 40px));pointer-events:none}.os-toasts p{display:flex;gap:12px;align-items:center;justify-content:space-between;box-shadow:0 8px 24px rgba(20,33,57,.18);pointer-events:auto}.os-toasts button{min-height:28px;padding:0 8px;border:0;background:none;color:inherit;font-size:18px;line-height:1}
.os-flow{display:flex;gap:0;margin:0;padding:0 16px 12px;list-style:none;font-size:12px}.os-order .os-flow li{display:block;gap:0;margin:0;position:relative;flex:1;padding-top:14px;text-align:center;color:#8a94a6}.os-order .os-flow li:before{content:'';position:absolute;top:3px;left:50%;width:9px;height:9px;margin-left:-4px;border-radius:50%;background:#cfd8e5;z-index:1}.os-order .os-flow li:after{content:'';position:absolute;top:7px;left:-50%;width:100%;height:2px;background:#cfd8e5}.os-order .os-flow li:first-child:after{display:none}.os-order .os-flow .done,.os-order .os-flow .now{color:#142139}.os-order .os-flow .done:before,.os-order .os-flow .now:before{background:#2457d6}.os-order .os-flow .done:after,.os-order .os-flow .now:after{background:#2457d6}.os-order .os-flow .now{font-weight:800}.os-order .os-flow .now:before{box-shadow:0 0 0 4px #dbe5f6}
.os-cancel{display:grid;gap:10px;padding:12px 16px;border-top:1px solid #f3d0cc;background:#fff6f5;border-radius:0 0 10px 10px}.os-cancel input{display:block;width:100%;margin-top:4px;font-weight:400}.os-cancel div{display:flex;flex-wrap:wrap;gap:8px}.os-danger-solid{background:#b42318;border-color:#b42318;color:#fff}
.os-jump{position:sticky;top:0;z-index:20;display:flex;gap:8px;overflow-x:auto;padding:8px 0;background:#f4f7fb}.os-jump button{white-space:nowrap;border-radius:20px;color:#344159}
.os-hint{margin:-4px 0 2px;color:#5d687b}.os-own{flex-basis:100%;color:#344159}
.os-dirty{margin-right:auto;color:#5d687b}.os-dirty.on{color:#8a5a00;font-weight:700}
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
.os-pic{display:grid;gap:6px;justify-items:start}.os-pic span{font-weight:700}.os-pic img{max-width:180px;max-height:90px;object-fit:contain}.os-pic input{max-width:100%}.os-save{position:sticky;bottom:0;z-index:20;display:flex;gap:14px;align-items:center;justify-content:flex-end;padding:12px 0;border-top:1px solid #d8e0eb;background:#f4f7fb}.os-form fieldset{scroll-margin-top:60px}
@media(max-width:720px){.os-order-body,.os-seo,.os-form fieldset{grid-template-columns:minmax(0,1fr)}.os-state{grid-template-columns:1fr!important}.os-state-go{flex-wrap:wrap!important}.os-toasts{top:auto;right:12px;bottom:76px;left:12px;max-width:none}.os-flow{font-size:11px}}
/* readiness checklist */
.os-ready{padding:14px 16px;border:1px solid #dbe5f6;border-radius:10px;background:#f3f7ff}.os-ready header{display:flex;justify-content:space-between;gap:10px;color:#1a3c8b}.os-ready header span{color:#52607a;font-weight:700}
.os-bar-track{height:6px;border-radius:4px;background:#dbe5f6;overflow:hidden}.os-bar-track i{display:block;height:100%;background:#2457d6;transition:width .3s}
.os-ready ul{display:grid;gap:8px;margin:0;padding:0;list-style:none}.os-ready li{display:flex;gap:10px;align-items:center;flex-wrap:wrap}.os-ready li>i{display:grid;place-items:center;flex:none;width:22px;height:22px;border:2px solid #b8c4da;border-radius:50%;background:#fff;color:#fff;font-style:normal;font-size:13px;font-weight:800}.os-ready li.ok>i{border-color:#17803a;background:#17803a}.os-ready li span{flex:1;min-width:180px}.os-ready li:not(.ok) button{min-height:32px;padding:4px 12px;font-size:12px}
.os-ready-go{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin:0;color:#17602c;font-weight:700}
.os-close{border-color:#e4b4af;color:#b42318}
/* promises */
.os-promises{display:grid;gap:8px}.os-pl{font-weight:700}.os-prow{display:grid;grid-template-columns:1fr 2fr;gap:8px}.os-prow input{width:100%;font-weight:400}@media(max-width:720px){.os-prow{grid-template-columns:1fr}}
.os-promises.bad input{border-color:#b42318;background:#fff8f7}
/* field problems */
.os-form label.bad>input,.os-form label.bad>select,.os-form label.bad .os-link input{border-color:#b42318;background:#fff8f7}.os-form label.bad em{display:block;margin-top:4px}
.os-flash{outline:3px solid #f59e0b!important;outline-offset:2px;border-radius:8px}
/* dialogs */
.os-dlg{position:fixed;inset:0;z-index:2000;display:grid;place-items:center;padding:18px;background:rgba(15,23,42,.5);backdrop-filter:blur(2px);animation:osfade .15s}
.os-dlg-box{display:grid;gap:10px;justify-items:center;width:min(460px,100%);max-height:calc(100vh - 36px);overflow:auto;padding:24px 22px 18px;border-radius:16px;background:#fff;text-align:center;box-shadow:0 24px 64px rgba(15,23,42,.35);animation:ospop .18s}
.os-dlg-box h2{margin:0;font-size:19px;color:#142139}.os-dlg-box p{margin:0;color:#52607a;font-size:14px;line-height:1.5}
.os-dlg-ic{display:grid;place-items:center;width:52px;height:52px;border:3px solid currentColor;border-radius:50%;font-style:normal;font-size:26px;font-weight:800;line-height:1}
.os-dlg-ic.warn{color:#d98a00}.os-dlg-ic.ok{color:#17803a}.os-dlg-ic.ask,.os-dlg-ic.info{color:#2457d6}.os-dlg-ic.err{color:#b42318}
.os-dlg-list,.os-dlg-steps{width:100%;margin:0;padding:0;text-align:left;font-size:13px}.os-dlg-list{display:grid;gap:8px;list-style:none}
.os-dlg-list li{display:flex;gap:10px;align-items:center;justify-content:space-between;padding:10px 12px;border:1px solid #f1d9a8;border-radius:10px;background:#fffaf0}.os-dlg-list li div{display:grid;gap:2px}.os-dlg-list b{color:#142139}.os-dlg-list span{color:#6a4a00}.os-dlg-list button{flex:none;min-height:32px;padding:4px 14px}
.os-dlg-steps{display:grid;gap:6px;padding-left:20px;color:#344159}
.os-dlg-link{max-width:100%;padding:8px 12px;border-radius:8px;background:#eef2f8;color:#1a3c8b;font-size:13px;font-weight:700;overflow-wrap:anywhere}
.os-dlg-go{display:flex;flex-wrap:wrap;gap:10px;justify-content:center;width:100%;margin-top:6px}.os-dlg-go button{min-width:110px}.os-dlg-go .primary{background:#2457d6;border-color:#2457d6;color:#fff}.os-dlg-go .danger{background:#b42318;border-color:#b42318;color:#fff}
@keyframes osfade{from{opacity:0}}@keyframes ospop{from{opacity:0;transform:scale(.94) translateY(8px)}}
@media(max-width:720px){.os-dlg{align-items:end;padding:0}.os-dlg-box{width:100%;border-radius:18px 18px 0 0}.os-dlg-go button{flex:1}}
</style>
