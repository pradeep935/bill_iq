<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import axios from 'axios';
import { code128DataUri } from '@/Pages/Inventory/Shared/barcodeRenderer';
import { labelEntries, packSize, priceWithTax, rupees } from '../../Support/labelInfo.js';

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
watch(() => [props.modelValue, props.products], () => { if (props.modelValue) chosen.value = props.products.flatMap(labelEntries); }, { immediate: true });
const chipName = (product) => product.net_qty ? `${product.name} · ${product.net_qty}` : product.name;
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

const sizes = [['sheet', 'A4 sheet (many labels)'], ['38x25', '38 x 25 mm'], ['50x25', '50 x 25 mm'], ['50x38', '50 x 38 mm'], ['75x50', '75 x 50 mm'], ['100x50', '100 x 50 mm'], ['custom', 'My own size']];
const size = ref('sheet');
const paper = ref('label');
const width = ref(50);
const height = ref(30);
const rollWidth = ref('');
const columnGap = ref('');
const leftOffset = ref(0);
// 'roll3' is the saved name of a roll with stickers side by side; `across` says how many (3 if never saved).
const across = ref(3);
const sideBySide = computed(() => size.value !== 'sheet' && paper.value === 'roll3');
const settingsUrl = '/app/inventory/barcode-printer-settings';
const settingsReady = ref(false);
const canManagePrinter = ref(false);
const editingPrinter = ref(false);
const savingPrinter = ref(false);
const printerMessage = ref('');

watch(() => props.modelValue, async (open, previous, onCleanup) => {
    if (!open) return;
    const controller = new AbortController();
    onCleanup(() => controller.abort());
    settingsReady.value = false;
    canManagePrinter.value = false;
    editingPrinter.value = false;
    printerMessage.value = '';
    try {
        const { data } = await axios.get(settingsUrl, { signal: controller.signal });
        if (controller.signal.aborted) return;
        const settings = data.settings || {};
        size.value = settings.size ?? 'sheet';
        paper.value = settings.paper ?? 'label';
        width.value = settings.width ?? 50;
        height.value = settings.height ?? 30;
        rollWidth.value = settings.rollWidth ?? '';
        columnGap.value = settings.columnGap ?? '';
        leftOffset.value = settings.leftOffset ?? 0;
        across.value = settings.across ?? 3;
        canManagePrinter.value = data.can_manage;
        settingsReady.value = true;
    } catch {
        if (!controller.signal.aborted) printerMessage.value = 'Printer settings could not load. Reopen this window to try again.';
    }
}, { immediate: true });

const savePrinterSettings = async () => {
    savingPrinter.value = true;
    printerMessage.value = '';
    try {
        await axios.put(settingsUrl, {
            size: size.value, width: width.value, height: height.value, paper: paper.value,
            rollWidth: rollWidth.value === '' ? null : rollWidth.value,
            columnGap: columnGap.value === '' ? null : columnGap.value,
            leftOffset: leftOffset.value,
            across: across.value,
        });
        editingPrinter.value = false;
        printerMessage.value = 'Saved as the company default.';
    } catch (error) {
        printerMessage.value = Object.values(error.response?.data?.errors || {}).flat()[0] || 'Printer settings could not be saved.';
    } finally {
        savingPrinter.value = false;
    }
};
const mm = computed(() => {
    if (size.value === 'sheet') return null;
    const [w, h] = size.value === 'custom' ? [width.value, height.value] : size.value.split('x').map(Number);
    return { w: Math.min(Math.max(Number(w) || 50, 20), 150), h: Math.min(Math.max(Number(h) || 30, 15), 150) };
});

// Not printed: tells the shop which labels will come without an MRP or a price.
const withoutMrp = computed(() => chosen.value.filter((p) => !(Number(p.mrp) > 0)).length);
const zeroPrice = computed(() => chosen.value.filter((p) => !(Number(p.selling_price) > 0)).length);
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
    const quantity = product.net_qty || packSize(product.name);
    const batch = batchNumber.value || product.batch_number || product.batch_no;
    const made = madeDate.value ? `<span>${escape(madeWord.value)}: ${escape(day(madeDate.value))}</span>` : '';
    const expires = expiryDate.value ? `<span>EXP: ${escape(day(expiryDate.value))}</span>` : '';
    const code = codeFor(product);
    const barcode = barUri(code);
    // A product with no price yet must not be labelled "Rs. 0".
    const hasPrice = Number(product.selling_price) > 0;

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
    const roll = sideBySide.value;
    const page = roll ? { w: Number(rollWidth.value), h: label.h } : sheet || label;
    const padding = sheet ? 5 : 0;
    const gap = roll ? Number(columnGap.value) : sheet ? 3 : 0;
    const columns = roll ? across.value : Math.floor((page.w - 2 * padding + gap) / (label.w + gap));
    const rows = Math.floor((page.h - 2 * padding + gap) / (label.h + gap));
    const perPage = Math.max(1, columns * rows);
    const wide = label.w / label.h >= 2.2;
    const font = wide ? Math.max(1.45, Math.min(label.h / 10, 3)) : Math.max(1.05, Math.min(label.h / 15, label.w / 19, 3));
    const sheets = [];
    for (let index = 0; index < labels.value.length; index += perPage) {
        sheets.push(`<section class="${roll ? 'roll-row' : ''}">${labels.value.slice(index, index + perPage).map((product) => labelHtml(product, wide)).join('')}</section>`);
    }

    return `<!doctype html><html><head><meta charset="utf-8"><title>Barcode labels</title><style>
        @page { size: ${page.w}mm ${page.h}mm; margin: 0; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Arial, Helvetica, sans-serif; color: #000; }
        section { width: ${page.w}mm; height: ${page.h}mm; padding: ${padding}mm; display: flex; flex-wrap: wrap; gap: ${gap}mm; align-content: flex-start; break-after: page; }
        section:last-child { break-after: auto; }
        .roll-row { padding-left: ${Number(leftOffset.value)}mm; flex-wrap: nowrap; }
        .roll-row article { flex-shrink: 0; }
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
        @media screen { body { background: #edf0f4; } section { background: white; margin: 0 auto 4px; } }
    </style></head><body>${sheets.join('')}</body></html>`;
};
const fitsPaper = computed(() => {
    if (!mm.value) return true;
    if (sideBySide.value) {
        const dimensions = [rollWidth.value, columnGap.value, leftOffset.value];
        return dimensions.every((value) => value !== '' && Number.isFinite(Number(value)) && Number(value) >= 0)
            && across.value * mm.value.w + (across.value - 1) * Number(columnGap.value) + Number(leftOffset.value) <= Number(rollWidth.value) + 0.000001;
    }
    return paper.value !== '5x8' || (mm.value.w <= 117 && mm.value.h <= 193.2);
});
// One line that says how the labels will come out.
const printerSummary = computed(() => {
    if (!mm.value) return 'A4 sheet, many labels on a page';
    const paperName = { label: 'one label per page', roll3: `thermal roll, ${across.value} across`, '5x8': '5 × 8 in sheet' }[paper.value];
    return `${mm.value.w} × ${mm.value.h} mm, ${paperName}`;
});
// The preview is only enlarged or shrunk on screen; the printed size does not change.
const previewScale = computed(() => {
    const widthMm = !mm.value ? 210 : sideBySide.value ? Number(rollWidth.value) : paper.value === '5x8' ? 127 : mm.value.w;
    // 640 px is the room inside the popup; a phone has less.
    const room = Math.min(640, (globalThis.innerWidth || 800) - 90);
    return Math.min(2.4, Math.max(0.3, room / ((widthMm || 100) * 96 / 25.4)));
});
const printLabels = () => {
    if (!settingsReady.value || savingPrinter.value || !labels.value.length || !fitsPaper.value || datesWrong.value) return;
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
                    <p v-if="zeroPrice" class="mrp-missing">{{ zeroPrice === 1 && chosen.length === 1 ? 'This product has no selling price' : `${zeroPrice} product(s) have no selling price` }}: the label will print without a price.</p>
                </div>

                <button
                    type="button"
                    class="icon-button"
                    aria-label="Close"
                    @click="close"
                >
                    ×
                </button>
            </header>

            <main class="modal-body">
                <section class="card">
                    <div class="fields">
                        <label>Date type<select v-model="madeWord"><option value="PKD">Packed (PKD)</option><option value="MFD">Made (MFD)</option></select></label>
                        <label>{{ madeWord }} date<input v-model="madeDate" type="date" /></label>
                        <label>Expiry date<input v-model="expiryDate" type="date" /></label>
                        <label>Batch<input v-model="batchNumber" type="text" maxlength="60" placeholder="Optional" /></label>
                    </div>
                    <p v-if="datesWrong" class="date-wrong" role="alert">The expiry date is not after the {{ madeWord }} date. Please check.</p>
                </section>

                <section class="card">
                    <div class="card-head">
                        <div>
                            <h4>Label paper</h4>
                            <p v-if="settingsReady">{{ printerSummary }}</p>
                            <p v-else-if="!printerMessage" role="status">Loading printer settings…</p>
                        </div>
                        <button v-if="canManagePrinter" type="button" class="secondary-button" :disabled="savingPrinter"
                            :aria-expanded="editingPrinter" @click="editingPrinter = !editingPrinter">{{ editingPrinter ? 'Hide setup' : 'Printer setup' }}</button>
                    </div>
                    <template v-if="editingPrinter">
                        <div class="fields">
                            <label>Label size<select v-model="size"><option v-for="[value, name] in sizes" :key="value" :value="value">{{ name }}</option></select></label>
                            <label v-if="size !== 'sheet'">Paper<select v-model="paper"><option value="label">One label per page</option><option value="roll3">Thermal roll (stickers side by side)</option><option value="5x8">5 × 8 in sheet</option></select></label>
                            <label v-if="size === 'custom'">Sticker width (mm)<input v-model="width" type="number" min="20" max="150" step="any" /></label>
                            <label v-if="size === 'custom'">Sticker height (mm)<input v-model="height" type="number" min="15" max="150" step="any" /></label>
                            <template v-if="sideBySide">
                                <label>Stickers in one row<select v-model.number="across"><option :value="2">2</option><option :value="3">3</option><option :value="4">4</option></select></label>
                                <label>Roll width (mm)<input v-model.number="rollWidth" type="number" min="1" step="any" /></label>
                                <label>Gap across (mm)<input v-model.number="columnGap" type="number" min="0" step="any" /></label>
                                <label>Left offset (mm)<input v-model.number="leftOffset" type="number" min="0" step="any" /></label>
                            </template>
                        </div>
                        <p v-if="sideBySide" class="help">Match the printer paper size to the roll width and sticker height. Print at 100% scale with no margins, headers or footers.</p>
                        <p v-else-if="size !== 'sheet' && paper === 'label'" class="help">If your roll has 2, 3 or 4 stickers side by side, choose “Thermal roll (stickers side by side)” in Paper.</p>
                        <button type="button" class="secondary-button" :disabled="savingPrinter || !fitsPaper"
                            @click="savePrinterSettings">{{ savingPrinter ? 'Saving…' : 'Save company default' }}</button>
                    </template>
                    <p v-if="printerMessage" class="help" role="status">{{ printerMessage }}</p>
                    <p v-if="!fitsPaper" class="date-wrong" role="alert">{{ sideBySide ? `Enter measurements that fit ${across} stickers, the gaps between them and the left offset.` : 'The label is too large for the selected paper.' }}</p>
                </section>

                <p v-if="withoutCode.length" class="no-code" role="status">
                    Add a valid barcode or SKU in Product Master to scan these labels: {{ withoutCode.map((product) => product.name).join(', ') }}.
                </p>
                <p v-if="!chosen.length" class="no-code">All labels were removed. Close and choose the products again.</p>

                <section v-if="chosen.length" class="card">
                    <h4>Products ({{ chosen.length }})</h4>
                    <div class="label-selection">
                        <button v-for="(product, index) in chosen" :key="index" type="button" class="chip" :title="`Remove ${chipName(product)}`"
                            :aria-label="`Remove ${chipName(product)}`" @click="remove(product)"><span>{{ chipName(product) }}</span><b aria-hidden="true">×</b></button>
                    </div>
                </section>

                <section v-if="settingsReady && chosen.length && fitsPaper" class="card">
                    <h4>Preview</h4>
                    <div class="preview-box">
                        <iframe :srcdoc="printHtml()" title="Barcode print preview" class="print-preview" sandbox
                            :style="{ width: `${100 / previewScale}%`, height: `${320 / previewScale}px`, transform: `scale(${previewScale})` }"></iframe>
                    </div>
                </section>
            </main>

            <footer class="modal-footer">
                <label class="copies-field">Copies of each <input v-model="copies" type="number" min="1" max="200" /></label>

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
                    :disabled="!settingsReady || savingPrinter || !labels.length || !fitsPaper || datesWrong"
                    @click="printLabels"
                >
                    Print {{ labels.length }} label{{ labels.length === 1 ? '' : 's' }}
                </button>
            </footer>
        </section>
    </div>
    </Teleport>
</template>

<style scoped>
.label-selection { display: flex; flex-wrap: wrap; gap: 6px; max-height: 96px; overflow-y: auto; }
.chip { display: inline-flex; align-items: center; gap: 8px; max-width: 100%; padding: 4px 10px; color: #344158; background: #f1f5f9; border: 1px solid #dce3ec; border-radius: 999px; cursor: pointer; font-size: 11px; font-weight: 700; }
.chip span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.chip b { color: #94a3b8; font-size: 14px; line-height: 1; }
.chip:hover { background: #fee2e2; border-color: #fecaca; }
.preview-box { height: 320px; overflow: hidden; background: #edf0f4; border-radius: 8px; }
.print-preview { border: 0; display: block; transform-origin: top left; }
.card { flex: 0 0 auto; display: grid; gap: 10px; padding: 14px; background: #ffffff; border: 1px solid #e5eaf2; border-radius: 10px; }
.card h4 { margin: 0; color: #142038; font-size: 13px; font-weight: 800; }
.card-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
.card-head p { margin: 3px 0 0; color: #64748b; font-size: 12px; }
.fields { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 10px; }
.fields label { display: grid; gap: 3px; min-width: 0; color: #475569; font-size: 11px; font-weight: 800; }
.fields select, .fields input { width: 100%; min-width: 0; min-height: 34px; box-sizing: border-box; padding: 4px 8px; background: #ffffff; border: 1px solid #d8e0eb; border-radius: 8px; font-size: 13px; }
.card > .secondary-button { justify-self: start; }
.help { margin: 0; color: #64748b; font-size: 12px; }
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
    display: flex;
    flex-direction: column;
    gap: 12px;
    overflow: auto;
    padding: 16px 22px;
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

.no-code { margin: 0; color: #b42318; font-size: 12px; }
.copies-field { display: inline-flex; align-items: center; gap: 6px; margin-right: auto; color: #475569; font-size: 12px; font-weight: 700; }
.copies-field input { width: 64px; min-height: 34px; padding: 4px 8px; border: 1px solid #d8e0eb; border-radius: 8px; }
.date-wrong { margin: 0; color: #b42318; font-size: 12px; font-weight: 700; }
.primary-button:disabled { opacity: .5; cursor: default; }
@media (max-width: 600px) {
    .modal-backdrop { padding: 8px; }
    .modal-header, .modal-footer { padding: 12px; }
    .modal-footer { flex-wrap: wrap; gap: 8px; }
    .modal-body { padding: 10px; }
    .fields { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .modal-header p { font-size: 11px; }
}
</style>
