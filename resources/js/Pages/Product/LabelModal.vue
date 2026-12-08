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

// The POS can look up either a stored barcode or the product SKU.
const codeFor = (product) => [product.primary_barcode, product.barcode, product.barcode_fallback, product.sku]
    .map((value) => String(value ?? '').trim())
    .find((value) => value !== '-' && /^[ -~]+$/.test(value)) || '';
const barUri = (code) => code128DataUri(code, { height: 60, moduleWidth: 2 });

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
const batchNumber = ref('');
const datesWrong = computed(() => Boolean(madeDate.value && expiryDate.value && expiryDate.value <= madeDate.value));

// Label size is remembered on this computer, as each printer has its own roll.
const sizes = [['sheet', 'A4 sheet (many labels)'], ['38x25', '38 x 25 mm'], ['50x25', '50 x 25 mm'], ['50x38', '50 x 38 mm'], ['75x50', '75 x 50 mm'], ['100x50', '100 x 50 mm'], ['custom', 'My own size']];
let saved = {};
try { saved = JSON.parse(localStorage.getItem('billiq-label-size') || '{}'); } catch (e) { saved = {}; }
const size = ref(saved.size || 'sheet');
const paper = ref(saved.paper || 'label');
const width = ref(saved.width || 50);
const height = ref(saved.height || 30);
watch([size, width, height, paper], () => localStorage.setItem('billiq-label-size', JSON.stringify({ size: size.value, width: width.value, height: height.value, paper: paper.value })));
const mm = computed(() => {
    if (size.value === 'sheet') return null;
    const [w, h] = size.value === 'custom' ? [width.value, height.value] : size.value.split('x').map(Number);
    return { w: Math.min(Math.max(Number(w) || 50, 20), 150), h: Math.min(Math.max(Number(h) || 30, 15), 150) };
});

// Not printed: tells the shop which labels will come without an MRP.
const withoutMrp = computed(() => chosen.value.filter((p) => !(Number(p.mrp) > 0)).length);
const withoutCode = computed(() => chosen.value.filter((product) => !codeFor(product)));
const labels = computed(() => chosen.value.flatMap((p) => Array.from({ length: copyCount.value }, () => p)));

const close = () => {
    emit('update:modelValue', false);
};
const onKey = (event) => { if (event.key === 'Escape' && props.modelValue) close(); };
onMounted(() => window.addEventListener('keydown', onKey));
onUnmounted(() => window.removeEventListener('keydown', onKey));

const escape = (value) => String(value ?? '').replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;');
const labelHtml = (product, wide) => {
    const hasMrp = Number(product.mrp) > 0;
    const quantity = packSize(product.name);
    const batch = batchNumber.value || product.batch_number || product.batch_no;
    const made = madeDate.value ? `<span>${escape(madeWord.value)}: ${escape(day(madeDate.value))}</span>` : '';
    const expires = expiryDate.value ? `<span>EXP: ${escape(day(expiryDate.value))}</span>` : '';
    const code = codeFor(product);
    const barcode = barUri(code);
    const hasPrice = product.selling_price !== undefined && product.selling_price !== null && product.selling_price !== '';

    return `<article class="${wide ? 'wide' : 'stacked'}">
        <div class="details">
            <b class="name">${escape(product.name)}</b>
            ${quantity ? `<span>Net Qty: ${escape(quantity)}</span>` : ''}
            ${batch ? `<span class="batch">Batch: ${escape(batch)}</span>` : ''}
            <div class="prices">
                ${hasMrp ? `<span>MRP: ${escape(rupees(product.mrp))}</span>` : ''}
                ${hasPrice ? `<b>${hasMrp ? 'Our Price' : 'Price'}: ${escape(rupees(priceWithTax(product)))}</b>` : ''}
            </div>
            ${made || expires ? `<div class="dates">${made}${expires}</div>` : ''}
        </div>
        <div class="barcode">
            ${barcode ? `<img src="${barcode}" alt="Barcode">` : ''}
            <b>${escape(code || 'No scannable code')}</b>
        </div>
    </article>`;
};

const printHtml = () => {
    const label = mm.value || { w: 60, h: 34 };
    const sheet = size.value === 'sheet' ? { w: 210, h: 297 }
        : paper.value === '5x8' ? { w: 127, h: 203.2 } : null;
    const page = sheet || label;
    const padding = sheet ? 5 : 0;
    const gap = sheet ? 3 : 0;
    const columns = Math.floor((page.w - 2 * padding + gap) / (label.w + gap));
    const rows = Math.floor((page.h - 2 * padding + gap) / (label.h + gap));
    const perPage = Math.max(1, columns * rows);
    const wide = label.w / label.h >= 2.2;
    const font = wide ? Math.max(1.45, Math.min(label.h / 10, 3)) : Math.max(1.05, Math.min(label.h / 15, label.w / 19, 3));
    const sheets = [];
    for (let index = 0; index < labels.value.length; index += perPage) {
        sheets.push(`<section>${labels.value.slice(index, index + perPage).map((product) => labelHtml(product, wide)).join('')}</section>`);
    }

    return `<!doctype html><html><head><meta charset="utf-8"><title>Barcode labels</title><style>
        @page { size: ${page.w}mm ${page.h}mm; margin: 0; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Arial, Helvetica, sans-serif; color: #000; }
        section { width: ${page.w}mm; height: ${page.h}mm; padding: ${padding}mm; display: flex; flex-wrap: wrap; gap: ${gap}mm; align-content: flex-start; break-after: page; }
        section:last-child { break-after: auto; }
        article { width: ${label.w}mm; height: ${label.h}mm; font-size: ${font.toFixed(2)}mm; line-height: 1.05; padding: 0.8mm 1mm; display: grid; overflow: hidden; break-inside: avoid; }
        .wide { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); column-gap: 2mm; align-items: center; }
        .stacked { grid-template-rows: 1fr auto; text-align: center; align-items: center; }
        .details, .prices, .dates, .barcode { display: flex; flex-direction: column; min-width: 0; }
        .details { overflow: hidden; }
        .name, .batch { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .dates { font-weight: bold; }
        .dates span { white-space: nowrap; }
        .barcode { align-items: center; text-align: center; overflow: hidden; }
        .barcode img { width: 94%; height: ${(label.h * (wide ? 0.62 : 0.23)).toFixed(2)}mm; object-fit: fill; }
        @media screen { body { background: #edf0f4; } section { background: white; margin-bottom: 4px; } }
    </style></head><body>${sheets.join('')}</body></html>`;
};
const fitsPaper = computed(() => paper.value !== '5x8' || !mm.value || (mm.value.w <= 117 && mm.value.h <= 193.2));
const printLabels = () => {
    if (!labels.value.length || !fitsPaper.value || datesWrong.value) return;
    const win = window.open('', '_blank');
    if (!win) { alert('The browser blocked the print window. Allow pop-ups for this site and press Print again.'); return; }
    win.document.write(printHtml());
    win.onload = async () => {
        try {
            await Promise.all(Array.from(win.document.images, (image) => image.decode()));
            if (!win.closed) { win.focus(); win.print(); }
        } catch {
            if (!win.closed) win.alert('Some barcode images could not load. Close this window and try printing again.');
        }
    };
    win.document.close();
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
                <label v-if="size !== 'sheet'">Paper<select v-model="paper"><option value="label">One label per page</option><option value="5x8">5 ? 8 in sheet</option></select></label>
                <label>Batch<input v-model="batchNumber" type="text" maxlength="60" placeholder="Optional" /></label>
                <p v-if="!fitsPaper" class="date-wrong" role="alert">The label is too large for the selected paper.</p>
                <p v-if="datesWrong" class="date-wrong" role="alert">The expiry date is not after the {{ madeWord }} date. Please check.</p>
            </div>

            <main class="modal-body">
                <p v-if="withoutCode.length" class="no-code" role="status">
                    Add a valid barcode or SKU in Product Master to scan these labels: {{ withoutCode.map((product) => product.name).join(', ') }}.
                </p>
                <p v-if="!chosen.length" class="no-code">All labels were removed. Close and choose the products again.</p>
                <div v-if="chosen.length" class="label-selection">
                    <button v-for="(product, index) in chosen" :key="index" type="button" class="secondary-button"
                        :aria-label="`Remove ${product.name}`" @click="remove(product)">{{ product.name }} ?</button>
                </div>
                <iframe v-if="chosen.length && fitsPaper" :srcdoc="printHtml()" title="Barcode print preview" class="print-preview" sandbox></iframe>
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
                    :disabled="!labels.length || !fitsPaper || datesWrong"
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
.label-selection { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 12px; }
.print-preview { width: 100%; height: min(46vh, 380px); border: 0; display: block; }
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

.no-code { margin: 10px 0; color: #b42318; font-size: 11px; }
.copies-field { display: inline-flex; align-items: center; gap: 6px; margin-right: auto; color: #475569; font-size: 12px; font-weight: 700; }
.copies-field input { width: 64px; min-height: 34px; padding: 4px 8px; border: 1px solid #d8e0eb; border-radius: 8px; }
.label-options { flex: 0 0 auto; display: flex; flex-wrap: wrap; gap: 10px; padding: 12px 22px; border-bottom: 1px solid #edf1f5; }
.label-options label { display: grid; gap: 3px; color: #475569; font-size: 11px; font-weight: 800; }
.label-options select, .label-options input { min-height: 34px; padding: 4px 8px; border: 1px solid #d8e0eb; border-radius: 8px; font-size: 13px; }
.label-options input[type="number"] { width: 90px; }
.date-wrong { flex-basis: 100%; margin: 0; color: #b42318; font-size: 12px; font-weight: 700; }
.primary-button:disabled { opacity: .5; cursor: default; }
@media (max-width: 600px) {
    .modal-backdrop { padding: 8px; }
    .modal-header, .modal-footer { padding: 12px; }
    .label-options { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); padding: 10px 12px; }
    .modal-header p { font-size: 11px; }
    .label-options input[type="number"] { width: auto; }
}
</style>
