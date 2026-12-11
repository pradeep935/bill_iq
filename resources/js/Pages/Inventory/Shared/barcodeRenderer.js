const CODE128_PATTERNS = [
    '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
    '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
    '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
    '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
    '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
    '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
    '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
    '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
    '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
    '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
    '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
];

// EAN-13 bar widths of each digit; the first digit is not drawn, it picks which left digits are mirrored.
const EAN_WIDTHS = ['3211', '2221', '2122', '1411', '1132', '1231', '1114', '1312', '1213', '3112'];
const EAN_PARITY = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'];

const SWITCH_TO_B = 100;
const START_CODE_B = 104;
const START_CODE_C = 105;
const STOP_CODE = 106;

const code128Values = (value) => {
    const text = String(value || '');

    if (!text) {
        return [];
    }

    // All digits (like 890064031102): Code C packs two digits per symbol. The bars come out about a third
    // shorter, so they can be wider on a small label and a phone camera reads them easily.
    // With an odd count, the last digit alone is sent in Code B.
    if (/^\d{4,}$/.test(text)) {
        const pairs = [START_CODE_C];
        for (let i = 0; i + 1 < text.length; i += 2) pairs.push(Number(text.slice(i, i + 2)));
        if (text.length % 2) pairs.push(SWITCH_TO_B, text.charCodeAt(text.length - 1) - 32);
        pairs.push(pairs.reduce((sum, code, index) => sum + (index === 0 ? code : code * index), 0) % 103, STOP_CODE);

        return pairs;
    }

    const values = [START_CODE_B];
    for (const char of text) {
        const code = char.charCodeAt(0);
        if (code < 32 || code > 126) {
            throw new Error('CODE128 supports printable ASCII barcode values only.');
        }
        values.push(code - 32);
    }

    const checksum = values.reduce((sum, code, index) => sum + (index === 0 ? code : code * index), 0) % 103;
    values.push(checksum, STOP_CODE);

    return values;
};

// A company packet barcode: 13 digits with a correct check digit. A leading 0 is left to Code 128,
// because many scanners report such an EAN-13 as 12 digits and the product would not be found.
const isEan13 = (text) => /^[1-9]\d{12}$/.test(text)
    && [...text].reduce((sum, digit, index) => sum + Number(digit) * (index % 2 ? 3 : 1), 0) % 10 === 0;

const ean13Widths = (text) => {
    const digits = [...text].map(Number);
    const left = digits.slice(1, 7).map((digit, index) => (EAN_PARITY[digits[0]][index] === 'G'
        ? [...EAN_WIDTHS[digit]].reverse().join('')
        : EAN_WIDTHS[digit]));

    return ['111', ...left, '11111', ...digits.slice(7).map((digit) => EAN_WIDTHS[digit]), '111'].join('');
};

// Widths of bar, space, bar, space... EAN-13 where the code is one (the widest bars), else Code 128.
const barWidths = (value) => {
    const text = String(value || '');

    return isEan13(text) ? ean13Widths(text) : code128Values(text).map((code) => CODE128_PATTERNS[code]).join('');
};

export const code128SvgMarkup = (value, options = {}) => {
    const moduleWidth = Number(options.moduleWidth || 2);
    const height = Number(options.height || 58);
    const requestedQuietZone = Number(options.quietZone || 24);
    // EAN-13 needs at least 11 blank bar widths beside it.
    const quietZone = isEan13(String(value || '')) ? Math.max(requestedQuietZone, 11 * moduleWidth) : requestedQuietZone;
    const widths = barWidths(value);

    if (!widths) {
        return '';
    }

    let x = quietZone;
    const bars = [];

    [...widths].forEach((units, index) => {
        const width = Number(units) * moduleWidth;
        if (index % 2 === 0) {
            bars.push(`<rect x="${x}" y="0" width="${width}" height="${height}" />`);
        }
        x += width;
    });

    const width = x + quietZone;

    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${width} ${height}" width="${width}" height="${height}" preserveAspectRatio="none" shape-rendering="crispEdges" aria-label="Barcode ${String(value).replaceAll('"', '&quot;')}"><rect width="100%" height="100%" fill="#fff"/>${bars.join('')}</svg>`;
};

export const code128DataUri = (value, options = {}) => {
    const markup = code128SvgMarkup(value, options);
    return markup ? `data:image/svg+xml;charset=utf-8,${encodeURIComponent(markup)}` : '';
};

export const code128BarsHtml = (value) => [...barWidths(value)]
    .map((units, index) => `<i style="flex:${units} 0 0;background:${index % 2 === 0 ? '#000' : '#fff'};height:100%;display:block"></i>`)
    .join('');
