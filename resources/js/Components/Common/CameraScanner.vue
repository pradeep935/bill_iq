<script setup>
import { nextTick, onMounted, onUnmounted, ref } from 'vue';

// Reads barcodes with the camera of a phone or computer. Stays open, so one item after another can be scanned.
// onCode gets each barcode and answers { ok, text } to show the person what happened.
const props = defineProps({ onCode: { type: Function, required: true } });
const emit = defineEmits(['close']);

const video = ref(null);
const error = ref('');
const result = ref(null);
const starting = ref(true);
const cameras = ref([]);
const cameraId = ref('');

let stream = null;
let reader = null;
let timer = null;
let closed = false;
let busy = false;
let lastCode = '';
let lastSeen = 0;
let audio = null;
let candidate = '';
let candidateAt = 0;

// A blurred or half-seen barcode can be read as a wrong number, so one reading is not trusted:
// the same number must be read twice in a row.
const sure = (code) => {
    const now = Date.now();
    const same = code === candidate && now - candidateAt < 1500;
    candidate = code;
    candidateAt = now;
    return same;
};

const beep = (ok) => {
    try {
        audio = audio || new (window.AudioContext || window.webkitAudioContext)();
        const tone = audio.createOscillator();
        tone.frequency.value = ok ? 1200 : 300;
        tone.connect(audio.destination);
        tone.start();
        tone.stop(audio.currentTime + (ok ? 0.1 : 0.3));
    } catch (e) { /* no sound on this device */ }
    navigator.vibrate?.(ok ? 80 : 250);
};

const found = async (code) => {
    if (!sure(code)) return;
    const now = Date.now();
    // The same label held in front of the camera counts once; take it away and show it again to add one more.
    const repeat = code === lastCode && now - lastSeen < 1500;
    if (code === lastCode) lastSeen = now;
    if (repeat || busy || closed) return;
    lastCode = code;
    lastSeen = now;
    busy = true;
    try {
        const answer = await props.onCode(code);
        result.value = { code, ...answer };
        beep(answer.ok);
    } finally {
        busy = false;
        lastSeen = Date.now();
    }
};

const stop = () => {
    clearTimeout(timer);
    reader?.stop?.();
    reader = null;
    stream?.getTracks().forEach((track) => track.stop());
    stream = null;
};

// Android and Mac Chrome read barcodes themselves. Others (iPhone, Windows, Firefox) use the ZXing library.
const read = async () => {
    // ITF and Code 39 are left out: they have no check digit and "read" numbers from shadows and patterns.
    const wanted = ['code_128', 'ean_13', 'ean_8', 'upc_a', 'upc_e', 'qr_code'];
    let formats = [];
    try { formats = window.BarcodeDetector ? await window.BarcodeDetector.getSupportedFormats() : []; } catch (e) { formats = []; }
    if (formats.includes('code_128') && formats.includes('ean_13')) {
        const detector = new window.BarcodeDetector({ formats: wanted.filter((format) => formats.includes(format)) });
        const mine = stream;
        const look = async () => {
            if (closed || stream !== mine) return;
            try {
                const [first] = await detector.detect(video.value);
                if (first?.rawValue) await found(first.rawValue);
            } catch (e) { /* frame not ready yet */ }
            if (!closed && stream === mine) timer = setTimeout(look, 150);
        };
        look();
        return;
    }
    const { BrowserMultiFormatReader } = await import('@zxing/browser');
    const { BarcodeFormat, DecodeHintType } = await import('@zxing/library');
    const hints = new Map([[DecodeHintType.POSSIBLE_FORMATS, [BarcodeFormat.CODE_128, BarcodeFormat.EAN_13, BarcodeFormat.EAN_8, BarcodeFormat.UPC_A, BarcodeFormat.UPC_E, BarcodeFormat.QR_CODE]]]);
    const zxing = new BrowserMultiFormatReader(hints, { delayBetweenScanAttempts: 150, delayBetweenScanSuccess: 150 });
    if (closed || !stream) return;
    reader = await zxing.decodeFromVideoElement(video.value, (scan) => { if (scan) found(scan.getText()); });
};

const start = async () => {
    stop();
    error.value = '';
    starting.value = true;
    if (!navigator.mediaDevices?.getUserMedia) {
        error.value = 'This browser cannot open the camera. Open BillIQ with https in Chrome or Safari.';
        starting.value = false;
        return;
    }
    try {
        const size = { width: { ideal: 1280 }, height: { ideal: 720 } };
        const opened = await navigator.mediaDevices.getUserMedia({ audio: false, video: cameraId.value ? { ...size, deviceId: { exact: cameraId.value } } : { ...size, facingMode: { ideal: 'environment' } } });
        if (closed) { opened.getTracks().forEach((track) => track.stop()); return; }
        stream = opened;
        await nextTick();
        video.value.srcObject = stream;
        await video.value.play();
        // Keep a close-up label sharp where the camera allows it.
        stream.getVideoTracks()[0]?.applyConstraints?.({ advanced: [{ focusMode: 'continuous' }] }).catch(() => {});
        // Camera names are known only after permission is given.
        cameras.value = (await navigator.mediaDevices.enumerateDevices()).filter((device) => device.kind === 'videoinput');
        cameraId.value = stream.getVideoTracks()[0]?.getSettings().deviceId || cameraId.value;
        await read();
    } catch (e) {
        error.value = {
            NotAllowedError: 'Camera permission is blocked. Allow the camera for this site (lock icon in the address bar), then press Try again.',
            NotFoundError: 'No camera was found on this device.',
            NotReadableError: 'The camera is being used by another app. Close it, then press Try again.',
        }[e?.name] || 'Could not start the camera. Press Try again.';
    } finally {
        starting.value = false;
    }
};

const close = () => emit('close');
const onKey = (event) => { if (event.key === 'Escape') close(); };

onMounted(() => { window.addEventListener('keydown', onKey); start(); });
onUnmounted(() => { closed = true; window.removeEventListener('keydown', onKey); stop(); audio?.close?.(); });
</script>

<template>
    <teleport to="body">
        <div class="cs-backdrop" @click.self="close">
            <div class="cs-box" role="dialog" aria-modal="true" aria-label="Scan with camera">
                <div class="cs-head"><h2>Scan with camera</h2><button type="button" @click="close">Done</button></div>
                <div class="cs-view">
                    <video ref="video" muted playsinline autoplay></video>
                    <span v-if="!error" class="cs-line" aria-hidden="true"></span>
                    <p v-if="starting" class="cs-wait">Opening camera…</p>
                </div>
                <p v-if="error" class="cs-result bad" role="alert">{{ error }}</p>
                <p v-else-if="result" class="cs-result" :class="result.ok ? 'good' : 'bad'" role="status"><strong>{{ result.text }}</strong><small>{{ result.code }}</small></p>
                <p v-else class="cs-help">Bring the barcode close, so that it fills most of the width, along the red line. Each item is added by itself.</p>
                <div class="cs-foot">
                    <button v-if="error" type="button" @click="start">Try again</button>
                    <select v-if="cameras.length > 1" v-model="cameraId" aria-label="Camera" @change="start">
                        <option v-for="(camera, index) in cameras" :key="camera.deviceId" :value="camera.deviceId">{{ camera.label || `Camera ${index + 1}` }}</option>
                    </select>
                </div>
            </div>
        </div>
    </teleport>
</template>

<style scoped>
.cs-backdrop{position:fixed;inset:0;z-index:1400;display:flex;align-items:center;justify-content:center;padding:12px;background:rgba(15,23,42,.6)}
.cs-box{display:grid;gap:10px;width:min(520px,100%);max-height:96dvh;overflow:auto;padding:14px;background:#fff;border-radius:14px}
.cs-head{display:flex;justify-content:space-between;align-items:center;gap:10px}.cs-head h2{margin:0;color:#142139;font-size:16px}
button,select{min-height:42px;min-width:0;padding:8px 16px;color:#142139;background:#fff;border:1px solid #d8e0eb;border-radius:8px;font-size:14px;font-weight:750}
.cs-head button{color:#fff;background:#2457d6;border-color:#2457d6;cursor:pointer}
.cs-view{position:relative;aspect-ratio:4/3;overflow:hidden;background:#0f172a;border-radius:10px}.cs-view video{width:100%;height:100%;object-fit:cover}
.cs-line{position:absolute;left:8%;right:8%;top:50%;height:2px;background:#ef4444;box-shadow:0 0 8px #ef4444}
.cs-wait{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;margin:0;color:#fff;font-size:13px}
.cs-help,.cs-result{margin:0;padding:10px 12px;border-radius:8px;font-size:13px}.cs-help{color:#5f6d82;background:#f8fafc}
.cs-result{display:grid;gap:2px}.cs-result.good{color:#116645;background:#eaf8f1}.cs-result.bad{color:#96333a;background:#fff3f4}.cs-result small{opacity:.7}
.cs-foot{display:flex;gap:8px;flex-wrap:wrap}.cs-foot select{flex:1}
</style>
