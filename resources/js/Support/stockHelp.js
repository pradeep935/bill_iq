// One explanation for "not enough stock" on every screen, with the places to add stock opening in a new tab,
// so the bill being made stays as it is.
const STOCK_ERROR = /not enough stock|insufficient (stock|eligible batch stock|available)/i;
const PLACES = [
    ['The goods were bought', 'Enter a Purchase', '/app/purchases?action=create'],
    ['They were already in the shop', 'Opening Stock', '/app/inventory/add'],
    ['The count is wrong', 'Stock Operations', '/app/inventory/vouchers'],
];

let base = '';
let box = null;

const element = (tag, style, text) => {
    const node = document.createElement(tag);
    if (style) node.style.cssText = style;
    if (text) node.textContent = text;
    return node;
};

export const closeStockHelp = () => {
    box?.remove();
    box = null;
    document.removeEventListener('keydown', onKey, true);
};

function onKey(event) {
    if (event.key !== 'Escape') return;
    event.stopPropagation();
    closeStockHelp();
}

export const showStockHelp = (message) => {
    // The camera window shows its own message while items are being scanned.
    if (typeof document === 'undefined' || document.querySelector('.cs-box')) return;
    closeStockHelp();

    box = element('div', 'position:fixed;inset:0;z-index:2000;display:flex;align-items:center;justify-content:center;padding:12px;background:rgba(15,23,42,.5)');
    box.className = 'stock-help';
    const card = element('div', 'width:min(460px,100%);max-height:94vh;overflow:auto;display:grid;gap:10px;padding:18px;background:#fff;border-radius:14px;box-shadow:0 24px 60px rgba(15,23,42,.28);color:#26344d;font-size:13px;line-height:1.45');
    card.setAttribute('role', 'alertdialog');
    card.setAttribute('aria-label', 'Not enough stock');

    card.append(
        element('strong', 'color:#142139;font-size:17px', 'Not enough stock'),
        element('div', 'padding:10px 12px;background:#fff3f4;border:1px solid #ffd4d8;border-radius:8px;color:#96333a;font-weight:700', String(message).replace(/ Add its stock with.*$/, '')),
        element('div', '', 'This is not a fault. BillIQ has less of this item than the quantity you are selling, so nothing was saved. Your bill is still open.'),
        element('div', 'font-weight:800', 'Add the stock (opens in a new tab):'),
    );

    PLACES.forEach(([when, label, path]) => {
        const link = element('a', 'display:flex;justify-content:space-between;align-items:center;gap:10px;min-height:44px;padding:8px 12px;border:1px solid #cfe0ff;border-radius:8px;text-decoration:none;color:#26344d');
        link.href = base + path;
        link.target = '_blank';
        link.rel = 'noopener';
        link.append(element('span', '', when), element('span', 'color:#2457d6;font-weight:800;white-space:nowrap', `${label} ↗`));
        card.append(link);
    });

    card.append(element('div', 'color:#69758a;font-size:12px', 'Then come back to this tab and try again. In POS, remove the item and add it again so the new stock is read. If a page does not open for you, ask the admin to add the stock.'));
    const close = element('button', 'min-height:42px;border:1px solid #2457d6;border-radius:8px;background:#2457d6;color:#fff;font-weight:800;cursor:pointer', 'OK');
    close.type = 'button';
    close.addEventListener('click', closeStockHelp);
    card.append(close);

    box.append(card);
    box.addEventListener('click', (event) => { if (event.target === box) closeStockHelp(); });
    document.body.append(box);
    document.addEventListener('keydown', onKey, true);
    close.focus();
};

export const installStockHelp = (axios) => {
    base = axios.defaults.baseURL || '';
    axios.interceptors.response.use(
        (response) => response,
        (error) => {
            const data = error?.response?.data;
            const messages = [...Object.values(data?.errors || {}).flat(), data?.message].filter(Boolean);
            const short = messages.find((text) => STOCK_ERROR.test(String(text)));
            if (short) showStockHelp(short);
            return Promise.reject(error);
        },
    );
};
