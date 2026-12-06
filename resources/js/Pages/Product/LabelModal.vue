<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { code128DataUri } from '@/Pages/Inventory/Shared/barcodeRenderer';
import { packSize, priceWithTax, rupees } from '../../Support/labelInfo.js';

const props = defineProps({
    modelValue: Boolean,
    products: {
        type: Array,
        default: () => [],
    },
});

const emit = defineEmits([
    'update:modelValue',
]);

// Scannable Code128 barcode. Uses the product barcode; falls back to the SKU when no barcode is set.
const codeFor = (p) => {
    const code = String(p?.primary_barcode || p?.barcode || '').trim();
    return code && code !== '-' ? code : String(p?.sku || '').trim();
};
const barUri = (p) => {
    try { return code128DataUri(codeFor(p), { height: 60, moduleWidth: 2 }); } catch (e) { return ''; }
};

// The list that will print: a product can be taken out without closing the popup.
const chosen = ref([]);
watch(() => [props.modelValue, props.products], () => { if (props.modelValue) chosen.value = [...props.products]; }, { immediate: true });
const remove = (product) => { chosen.value = chosen.value.filter((p) => p !== product); };

const copies = ref(1);
const copyCount = computed(() => Math.min(Math.max(parseInt(copies.value, 10) || 1, 1), 200));

// Dates are typed when printing, because they belong to the packet and not to the product.
const madeWord = ref('PKD');
const madeDate = ref('');
const expiryDate = ref('');
const day = (value) => value ? value.split('-').reverse().join('/') : '';
const dateLine = computed(() => [madeDate.value ? `${madeWord.value}: ${day(madeDate.value)}` : '', expiryDate.value ? `EXP: ${day(expiryDate.value)}` : ''].filter(Boolean).join('   '));
const datesWrong = computed(() => Boolean(madeDate.value && expiryDate.value && expiryDate.value <= madeDate.value));

// Label size is remembered on this computer, as each printer has its own roll.
const sizes = [['sheet', 'A4 sheet (many labels)'], ['38x25', '38 x 25 mm'], ['50x25', '50 x 25 mm'], ['50x38', '50 x 38 mm'], ['75x50', '75 x 50 mm'], ['100x50', '100 x 50 mm'], ['custom', 'My own size']];
let saved = {};
try { saved = JSON.parse(localStorage.getItem('billiq-label-size') || '{}'); } catch (e) { saved = {}; }
const size = ref(saved.size || 'sheet');
const width = ref(saved.width || 50);
const height = ref(saved.height || 30);
watch([size, width, height], () => localStorage.setItem('billiq-label-size', JSON.stringify({ size: size.value, width: width.value, height: height.value })));
const mm = computed(() => {
    if (size.value === 'sheet') return null;
    const [w, h] = size.value === 'custom' ? [width.value, height.value] : size.value.split('x').map(Number);
    return { w: Math.min(Math.max(Number(w) || 50, 20), 150), h: Math.min(Math.max(Number(h) || 30, 15), 150) };
});

// Not printed: tells the shop which labels will come without an MRP.
const withoutMrp = computed(() => chosen.value.filter((p) => !(Number(p.mrp) > 0)).length);
const labels = computed(() => chosen.value.flatMap((p) => Array.from({ length: copyCount.value }, () => p)));

const close = () => {
    emit('update:modelValue', false);
};
const onKey = (event) => { if (event.key === 'Escape' && props.modelValue) close(); };
onMounted(() => window.addEventListener('keydown', onKey));
onUnmounted(() => window.removeEventListener('keydown', onKey));

const escape = (value) => String(value ?? '').replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;');
const labelHtml = (p, wide = false) => {
    const mrp = Number(p.mrp) > 0;
    const qty = packSize(p.name) ? `Net Qty: ${escape(packSize(p.name))}` : '';
    const price = `<b class="price">${mrp ? 'Our Price' : 'Price'}: ${escape(rupees(priceWithTax(p)))}</b>`;
    const dates = dateLine.value ? `<span class="dates">${escape(dateLine.value)}</span>` : '';
    const bars = barUri(p) ? `<img src="${barUri(p)}" alt="">` : '';
    // A long, low label (like 104 x 15 mm): words on the left, barcode on the right, so the bars stay tall enough to scan.
    if (wide) {
        return `<article class="wide"><div class="txt"><b class="name">${escape(p.name)}</b>${qty ? `<b>${qty}</b>` : ''}${mrp ? `<span>MRP: ${escape(rupees(p.mrp))}</span>` : ''}${price}${dates}</div><div class="bc">${bars}<span>${escape(codeFor(p) || '-')}</span></div></article>`;
    }
    return `<article><b class="name">${escape(p.name)}</b>${qty ? `<b>${qty}</b>` : ''}${bars}<span>${escape(codeFor(p) || '-')}</span>${mrp ? `<span>MRP: ${escape(rupees(p.mrp))}</span>` : ''}${price}${dates}</article>`;
};
// A page of its own, so that only the labels print and at the chosen size.
const printHtml = () => {
    const box = mm.value;
    const wide = Boolean(box && box.w / box.h >= 2.2);
    const font = box ? (wide ? Math.max(1.9, Math.min(box.h / 6.4, 3.2)) : Math.max(1.8, Math.min(box.h / 13, box.w / 19))) : 2.8;
    const wideCss = wide ? `article.wide{flex-direction:row;align-items:stretch;justify-content:space-between;gap:1.5mm;padding:.8mm 1.5mm;text-align:left}.wide .txt{flex:1 1 45%;display:flex;flex-direction:column;justify-content:center;min-width:0}.wide .name{max-height:2.3em}.wide .bc{flex:1 1 55%;display:flex;flex-direction:column;align-items:center;justify-content:center;min-width:0}.wide .bc img{width:100%;height:${(box.h * 0.66).toFixed(1)}mm}.wide .bc span{font-size:.95em;font-weight:700}` : '';
    const page = box ? `@page{size:${box.w}mm ${box.h}mm;margin:0}article{width:${box.w}mm;height:${box.h}mm;page-break-after:always}${wide ? '' : `img{height:${(box.h * 0.27).toFixed(1)}mm}`}`
        : '@page{size:A4;margin:8mm}body{display:flex;flex-wrap:wrap;gap:3mm;align-content:flex-start}article{width:60mm;min-height:34mm;border:1px dashed #999;page-break-inside:avoid}img{height:11mm}';
    return `<!doctype html><html><head><meta charset="utf-8"><title>Barcode labels</title><style>${page}*{box-sizing:border-box}body{margin:0;font-family:Arial,Helvetica,sans-serif;color:#000}article{display:flex;flex-direction:column;align-items:center;justify-content:center;overflow:hidden;padding:1mm;text-align:center;font-size:${font.toFixed(2)}mm;line-height:1.12;-webkit-print-color-adjust:exact;print-color-adjust:exact}img{width:94%;object-fit:fill}.name{max-height:2.3em;overflow:hidden}.price{font-size:1.12em}.dates{white-space:pre;font-weight:700}${wideCss}</style></head><body>${labels.value.map((p) => labelHtml(p, wide)).join('')}</body></html>`;
};
const printLabels = () => {
    const win = window.open('', '_blank');
    if (!win) { alert('The browser blocked the print window. Allow pop-ups for this site and press Print again.'); return; }
    win.document.write(printHtml());
    win.document.close();
    win.onload = () => { win.focus(); win.print(); };
};
defineExpose({ printHtml });
</script>

<template>
    <Teleport to="body">
    <div
        v-if="modelValue"
        class="modal-backdrop"
        @click.self="close"
    >
        <section class="modal-box">
            <header class="modal-header">
                <div>
                    <span>BARCODE LABELS</span>
                    <h3>Print Barcode Labels</h3>
                    <p>{{ labels.length }} label{{ labels.length === 1 ? '' : 's' }} ready for printing.</p>
                    <p v-if="withoutMrp" class="mrp-missing">{{ withoutMrp === 1 && chosen.length === 1 ? 'This product has no MRP' : `${withoutMrp} product(s) have no MRP` }}: fill “MRP” in Product Master to print it.</p>
                </div>

                <button
                    type="button"
                    class="icon-button"
                    aria-label="Close"
                    @click="close"
                >
                    x
                </button>
            </header>

            <div class="label-options">
                <label>Date type<select v-model="madeWord"><option value="PKD">Packed (PKD)</option><option value="MFD">Made (MFD)</option></select></label>
                <label>{{ madeWord }} date<input v-model="madeDate" type="date" /></label>
                <label>Expiry date<input v-model="expiryDate" type="date" /></label>
                <label>Label size<select v-model="size"><option v-for="[value, name] in sizes" :key="value" :value="value">{{ name }}</option></select></label>
                <label v-if="size === 'custom'">Width (mm)<input v-model="width" type="number" min="20" max="150" /></label>
                <label v-if="size === 'custom'">Height (mm)<input v-model="height" type="number" min="15" max="150" /></label>
                <p v-if="datesWrong" class="date-wrong" role="alert">The expiry date is not after the {{ madeWord }} date. Please check.</p>
            </div>

            <main class="modal-body">
                <p v-if="!chosen.length" class="no-code">All labels were removed. Close and choose the products again.</p>
                <div class="label-grid">
                    <article
                        v-for="(product, index) in labels"
                        :key="`${product.id}-${index}`"
                        class="label-card"
                    >
                        <button type="button" class="label-remove" :aria-label="`Do not print ${product.name}`" title="Do not print this product" @click="remove(product)">×</button>
                        <strong class="label-name">{{ product.name }}</strong>
                        <b v-if="packSize(product.name)" class="label-size">Net Qty: {{ packSize(product.name) }}</b>
                        <small>SKU: {{ product.sku || '-' }}</small>

                        <img v-if="barUri(product)" :src="barUri(product)" class="barcode-img" alt="Barcode" />
                        <div v-else class="no-code">No barcode or SKU</div>

                        <div class="barcode-number">
                            {{ codeFor(product) || '-' }}
                        </div>

                        <div class="label-prices">
                            <span v-if="Number(product.mrp) > 0">MRP: {{ rupees(product.mrp) }}</span>
                            <strong>{{ Number(product.mrp) > 0 ? 'Our Price' : 'Price' }}: {{ rupees(priceWithTax(product)) }}</strong>
                        </div>
                        <small v-if="dateLine" class="label-dates">{{ dateLine }}</small>
                    </article>
                </div>
            </main>

            <footer class="modal-footer">
                <label class="copies-field">Copies <input v-model="copies" type="number" min="1" max="200" /></label>

                <button
                    type="button"
                    class="secondary-button"
                    @click="close"
                >
                    Close
                </button>

                <button
                    type="button"
                    class="primary-button"
                    :disabled="!labels.length"
                    @click="printLabels"
                >
                    Print
                </button>
            </footer>
        </section>
    </div>
    </Teleport>
</template>

<style scoped>
.modal-backdrop {
    position: fixed;
    inset: 0;
    z-index: 10000;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 24px;
    background: rgba(15, 23, 42, 0.54);
}

.modal-box {
    width: min(760px, 94vw);
    max-height: 90vh;
    max-height: 90dvh;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    background: #ffffff;
    border: 1px solid #dfe6ef;
    border-radius: 10px;
    box-shadow: 0 28px 70px rgba(15, 23, 42, 0.26);
}

.modal-header,
.modal-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 18px 22px;
}

.modal-header {
    border-bottom: 1px solid #edf1f5;
}

.modal-header span {
    display: block;
    margin-bottom: 5px;
    color: #2457d6;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 1.8px;
}

.modal-header h3 {
    margin: 0;
    color: #142038;
    font-size: 20px;
    font-weight: 800;
}

.modal-header p {
    margin: 5px 0 0;
    color: #718096;
    font-size: 12px;
}

.icon-button {
    width: 34px;
    height: 34px;
    color: #536179;
    background: #f7f9fc;
    border: 1px solid #dce3ec;
    border-radius: 8px;
    cursor: pointer;
    font-size: 15px;
    font-weight: 800;
}

.modal-body {
    flex: 1 1 auto;
    min-height: 0;
    overflow: auto;
    padding: 22px;
    background: #f8fafc;
}

.label-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
    gap: 14px;
}

.label-card {
    position: relative;
    min-height: 130px;
    display: grid;
    align-content: center;
    justify-items: center;
    padding: 14px 12px;
    color: #17233b;
    background: #ffffff;
    border: 1px dashed #b9c4d3;
    border-radius: 8px;
    text-align: center;
}

/* The whole name shows, on as many lines as it needs. */
.label-name {
    max-width: 100%;
    overflow-wrap: anywhere;
    font-size: 13px;
    font-weight: 800;
    line-height: 1.25;
}

.label-size {
    margin-top: 3px;
    font-size: 14px;
    font-weight: 900;
}

.label-card small {
    margin-top: 3px;
    color: #536179;
    font-size: 11px;
    font-weight: 700;
}

.barcode-lines {
    margin: 9px 0 4px;
    color: #142038;
    font-size: 26px;
    font-weight: 800;
    letter-spacing: 4px;
    line-height: 1;
}

.barcode-number {
    color: #17233b;
    font-size: 16px;
    font-weight: 800;
    letter-spacing: 0.5px;
}

.label-prices {
    display: grid;
    gap: 1px;
    margin-top: 3px;
    font-size: 13px;
    font-weight: 700;
}

.label-prices strong {
    white-space: nowrap;
    font-size: 14px;
    font-weight: 900;
}

.mrp-missing {
    color: #b45309 !important;
}

.modal-footer {
    border-top: 1px solid #edf1f5;
}

.primary-button,
.secondary-button {
    min-height: 38px;
    padding: 0 18px;
    border-radius: 8px;
    cursor: pointer;
    font-size: 13px;
    font-weight: 800;
}

.primary-button {
    color: #ffffff;
    background: #2d5be3;
    border: 1px solid #2d5be3;
}

.secondary-button {
    color: #344158;
    background: #ffffff;
    border: 1px solid #dce3ec;
}

.barcode-img { width: 100%; max-width: 220px; height: 52px; margin: 8px 0 4px; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.no-code { margin: 10px 0; color: #b42318; font-size: 11px; }
.copies-field { display: inline-flex; align-items: center; gap: 6px; margin-right: auto; color: #475569; font-size: 12px; font-weight: 700; }
.copies-field input { width: 64px; min-height: 34px; padding: 4px 8px; border: 1px solid #d8e0eb; border-radius: 8px; }
.label-options { flex: 0 0 auto; display: flex; flex-wrap: wrap; gap: 10px; padding: 12px 22px; border-bottom: 1px solid #edf1f5; }
.label-options label { display: grid; gap: 3px; color: #475569; font-size: 11px; font-weight: 800; }
.label-options select, .label-options input { min-height: 34px; padding: 4px 8px; border: 1px solid #d8e0eb; border-radius: 8px; font-size: 13px; }
.label-options input[type="number"] { width: 90px; }
.date-wrong { flex-basis: 100%; margin: 0; color: #b42318; font-size: 12px; font-weight: 700; }
.label-remove { position: absolute; top: 4px; right: 4px; width: 26px; height: 26px; color: #c4323d; background: #fff3f4; border: 1px solid #ffd6da; border-radius: 7px; font-size: 16px; line-height: 1; cursor: pointer; }
.label-dates { white-space: pre; }
.primary-button:disabled { opacity: .5; cursor: default; }
@media (max-width: 600px) {
    .modal-backdrop { padding: 8px; }
    .modal-header, .modal-footer { padding: 12px; }
    .label-options { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); padding: 10px 12px; }
    .modal-header p { font-size: 11px; }
    .label-options input[type="number"] { width: auto; }
}
</style>
