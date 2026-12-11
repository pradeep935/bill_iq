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
// Torch and zoom, shown only where the phone's camera offers them.
const torchAvailable = ref(false);
const torchOn = ref(false);
const zoomLevels = ref([]);
const zoom = ref(1);
// Shown under the picture, so a screenshot from a phone that cannot scan tells why.
const device = ref('');
const picture = ref('');
const engine = ref('');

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
let backup = null;

// Some phones have a built-in reader that finds nothing and reports no error. After this long, a second reader joins.
const BACKUP_AFTER_MS = 4000;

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
    } catch {
        if (!closed) result.value = { code, ok: false, text: 'Could not look up this barcode. Move it away and try again.' };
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
    backup = null;
};

const startBackup = (activeStream) => {
    backup = backup || readWithZxing(activeStream);
    return backup;
};

const readWithZxing = async (activeStream) => {
    const { BrowserMultiFormatReader } = await import('@zxing/browser');
    const { BarcodeFormat, DecodeHintType } = await import('@zxing/library');
    if (closed || stream !== activeStream) return;

    const hints = new Map([
        [DecodeHintType.POSSIBLE_FORMATS, [BarcodeFormat.CODE_128, BarcodeFormat.EAN_13, BarcodeFormat.EAN_8, BarcodeFormat.UPC_A, BarcodeFormat.UPC_E, BarcodeFormat.QR_CODE]],
        [DecodeHintType.TRY_HARDER, true],
    ]);
    const zxing = new BrowserMultiFormatReader(hints, { delayBetweenScanAttempts: 150, delayBetweenScanSuccess: 150 });
    const controls = await zxing.decodeFromVideoElement(video.value, (scan) => {
        if (scan && !closed && stream === activeStream) found(scan.getText());
    });
    if (closed || stream !== activeStream) controls.stop();
    else reader = controls;
};

const read = async (activeStream) => {
    const wanted = ['code_128', 'ean_13', 'ean_8', 'upc_a', 'upc_e', 'qr_code'];
    let detector;
    try {
        const formats = await window.BarcodeDetector?.getSupportedFormats();
        if (wanted.every((format) => formats?.includes(format))) {
            detector = new window.BarcodeDetector({ formats: wanted });
        }
    } catch {
        // A browser can expose BarcodeDetector without a working implementation.
    }
    if (closed || stream !== activeStream) return;
    if (!detector) {
        engine.value = 'backup';
        return startBackup(activeStream);
    }
    engine.value = 'phone';

    let failures = 0;
    let readSomething = false;
    const startedAt = Date.now();
    const look = async () => {
        if (closed || stream !== activeStream) return;
        let matches;
        try {
            matches = await detector.detect(video.value);
            failures = 0;
        } catch {
            failures++;
        }
        if (closed || stream !== activeStream) return;
        if (failures >= 3) {
            engine.value = 'backup';
            try {
                await startBackup(activeStream);
            } catch {
                if (closed || stream !== activeStream) return;
                stop();
                error.value = 'Could not read barcodes from this camera. Press Try again.';
            }
            return;
        }
        if (matches?.[0]?.rawValue) {
            readSomething = true;
            await found(matches[0].rawValue);
        } else if (!readSomething && !backup && Date.now() - startedAt >= BACKUP_AFTER_MS) {
            engine.value = 'phone + backup';
            // The phone's own reader keeps running if the second one cannot start.
            startBackup(activeStream).catch(() => { engine.value = 'phone'; });
        }
        if (!closed && stream === activeStream) timer = setTimeout(look, 150);
    };
    look();
};

const describeDevice = async () => {
    const agent = navigator.userAgent || '';
    const ios = agent.match(/(iPhone|iPad).*?OS (\d+)[_.](\d+)/);
    const android = agent.match(/Android (\d+)/);
    let system = ios ? `${ios[1]} iOS ${ios[2]}.${ios[3]}` : android ? `Android ${android[1]}` : /Windows/.test(agent) ? 'Windows' : /Mac OS/.test(agent) ? 'Mac' : 'Other device';
    const browser = /FBAN|FBAV|Instagram|; wv\)/.test(agent) ? 'inside another app'
        : /SamsungBrowser/.test(agent) ? 'Samsung Internet' : /EdgA?\//.test(agent) ? 'Edge'
        : /Firefox|FxiOS/.test(agent) ? 'Firefox' : /Chrome|CriOS/.test(agent) ? 'Chrome' : /Safari/.test(agent) ? 'Safari' : 'other browser';
    // Chrome on Android hides the model and version in the user agent and gives them only on request.
    const hints = await navigator.userAgentData?.getHighEntropyValues?.(['model', 'platformVersion']).catch(() => null);
    if (android && hints?.model) system = `${hints.model}, Android ${parseInt(hints.platformVersion, 10) || android[1]}`;
    device.value = `${system} · ${browser}`;
};

const videoTrack = () => stream?.getVideoTracks()[0];

const readControls = () => {
    const track = videoTrack();
    if (!track) return;
    const able = track.getCapabilities?.() || {};
    const settings = track.getSettings?.() || {};
    torchAvailable.value = Boolean(able.torch);
    zoomLevels.value = able.zoom ? [1, 2, 3].filter((level) => level >= able.zoom.min && level <= able.zoom.max) : [];
    picture.value = [track.label, settings.width && `${settings.width}×${settings.height}`].filter(Boolean).join(' ');
};

// Each setting is its own set: one the camera does not know must not cancel the others.
const adjust = (setting) => videoTrack()?.applyConstraints?.({ advanced: [{ focusMode: 'continuous' }, setting] });

const toggleTorch = async () => {
    const wanted = !torchOn.value;
    try {
        await adjust({ torch: wanted });
        torchOn.value = wanted;
    } catch {
        torchAvailable.value = false;
    }
};

const nextZoom = async () => {
    const level = zoomLevels.value[(zoomLevels.value.indexOf(zoom.value) + 1) % zoomLevels.value.length];
    try {
        await adjust({ zoom: level });
        zoom.value = level;
    } catch {
        zoomLevels.value = [];
    }
};

const start = async () => {
    stop();
    error.value = '';
    starting.value = true;
    torchAvailable.value = false;
    torchOn.value = false;
    zoomLevels.value = [];
    zoom.value = 1;
    picture.value = '';
    engine.value = '';
    describeDevice();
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
        const devices = await navigator.mediaDevices.enumerateDevices?.().catch(() => []);
        if (closed || stream !== opened) return;
        cameras.value = (devices || []).filter((device) => device.kind === 'videoinput');
        cameraId.value = opened.getVideoTracks()[0]?.getSettings().deviceId || cameraId.value;
        readControls();
        // Some phones report torch and zoom only a moment after the picture starts.
        setTimeout(() => { if (!closed && stream === opened) readControls(); }, 1000);
        await read(opened);
    } catch (e) {
        if (closed) return;
        stop();
        picture.value = e?.name || '';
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
                    <button v-if="torchAvailable" type="button" :aria-pressed="torchOn" :class="{ on: torchOn }" @click="toggleTorch">{{ torchOn ? 'Torch off' : 'Torch on' }}</button>
                    <button v-if="zoomLevels.length > 1" type="button" aria-label="Change zoom" @click="nextZoom">Zoom {{ zoom }}×</button>
                    <select v-if="cameras.length > 1" v-model="cameraId" aria-label="Camera" @change="start">
                        <option v-for="(camera, index) in cameras" :key="camera.deviceId" :value="camera.deviceId">{{ camera.label || `Camera ${index + 1}` }}</option>
                    </select>
                </div>
                <p class="cs-info">{{ [device, picture, engine && `reader: ${engine}`].filter(Boolean).join(' · ') }}</p>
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
.cs-foot button.on{color:#fff;background:#142139;border-color:#142139}
.cs-info{margin:0;color:#8a95a8;font-size:11px;overflow-wrap:anywhere}
</style>
