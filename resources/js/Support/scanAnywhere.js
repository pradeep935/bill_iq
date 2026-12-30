import { onMounted, onUnmounted } from 'vue';
import { closeStockHelp } from './stockHelp.js';

// A barcode scanner types like a keyboard, only much faster, and ends with Enter. These helpers tell its typing
// from a person's, so a scan is taken wherever the cursor is and never lands in a quantity or a customer name.
const LONGEST_GAP = 80;
const AVERAGE_GAP = 40;
const SHORTEST_CODE = 4;
// When no field is being typed in (or the cursor is in the screen's own scan box) a person is not typing, so a slower
// scanner, such as a Bluetooth one, is still taken as a scan.
const LOOSE_GAP = 250;
const LOOSE_AVERAGE = 150;

/** Feed it key presses; it returns the code when an Enter ends a scan. `at` is the time of the key in ms. */
export const createScanReader = () => {
    let keys = '';
    let first = 0;
    let last = 0;
    const reset = () => { keys = ''; };

    return {
        /** True while the next key would begin a new burst. */
        isIdle: (at, loose = false) => !keys || at - last > (loose ? LOOSE_GAP : LONGEST_GAP),
        key(key, at, loose = false) {
            if (keys && at - last > (loose ? LOOSE_GAP : LONGEST_GAP)) reset();
            if (key === 'Enter') {
                const code = keys;
                const quick = code.length >= SHORTEST_CODE && (last - first) / (code.length - 1) <= (loose ? LOOSE_AVERAGE : AVERAGE_GAP);
                reset();
                return quick ? code.trim() : '';
            }
            if (key.length !== 1) return '';
            if (!keys) first = at;
            keys += key;
            last = at;
            return '';
        },
        reset,
    };
};

const typesInto = (element) => element instanceof HTMLElement && element.matches('input, textarea, select');

/**
 * Sends every scan on this screen to `onCode`, one after another. `box` returns the screen's own scan input, which
 * gets the cursor back. Fields inside [data-own-scan] (serial numbers) and passwords keep what is scanned into them.
 */
export const useScanAnywhere = (onCode, box) => {
    const reader = createScanReader();
    let field = null;
    let before = '';
    let helpWasOpen = false;
    let queue = Promise.resolve();

    const listen = (event) => {
        if (event.isComposing || event.ctrlKey || event.altKey || event.metaKey || event.key === 'Shift') return;
        // A key held down repeats as fast as a scanner types.
        if (event.repeat) { reader.reset(); return; }
        const target = event.target;
        if (target instanceof HTMLElement && (target.isContentEditable || target.closest('[data-own-scan]') || target.matches('input[type="password"]'))) { reader.reset(); return; }
        const loose = !typesInto(target) || target === box();
        if (reader.isIdle(event.timeStamp, loose)) {
            field = typesInto(target) ? target : null;
            before = field?.value ?? '';
            helpWasOpen = Boolean(document.querySelector('.stock-help'));
        }
        const code = reader.key(event.key, event.timeStamp, loose);
        if (!code) return;

        // The Enter of a scan must not press a button, send a form or choose a customer.
        event.preventDefault();
        event.stopImmediatePropagation();
        const input = box();
        if (field?.isConnected && field.value !== before) {
            field.value = field === input ? '' : before;
            field.dispatchEvent(new Event(field.matches('select') ? 'change' : 'input', { bubbles: true }));
            // The barcode's digits looked like a huge quantity for a moment.
            if (field !== input && !helpWasOpen) closeStockHelp();
        }
        input?.focus({ preventScroll: true });
        queue = queue.then(() => onCode(code)).catch(() => {});
    };

    onMounted(() => window.addEventListener('keydown', listen, true));
    onUnmounted(() => window.removeEventListener('keydown', listen, true));
};

/** Puts the cursor in the scan box, but not on a phone, where that would open the keyboard. */
export const focusScanBox = (input) => {
    if (input && window.matchMedia('(pointer: fine)').matches) input.focus({ preventScroll: true });
};
