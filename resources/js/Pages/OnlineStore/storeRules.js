// What the owner must fix before the online store can be saved or opened, in plain words.
// The same rules the server checks, so a mistake is caught on the screen with a clear message instead of an error after saving.

export const FIELD_LABELS = {
    name: 'Store name', slug: 'Store link', branch_id: 'Branch', warehouse_id: 'Sell stock from', whatsapp: 'WhatsApp number', email: 'Email',
    fssai: 'FSSAI number', primary_color: 'Main colour', delivery_charge: 'Delivery charge', minimum_order: 'Minimum order',
    free_delivery_above: 'Free delivery from', cod_enabled: 'Payment', upi_enabled: 'UPI QR', analytics_id: 'Google Analytics ID',
    search_console: 'Search Console code', image: 'Picture', is_published: 'Store open', highlights: 'Your promises',
};

// The part of the settings screen each field lives in, so the screen can scroll to it.
export const SECTION_OF = {
    name: 'os-store', slug: 'os-store', branch_id: 'os-store', warehouse_id: 'os-store', whatsapp: 'os-store', email: 'os-store', fssai: 'os-store',
    primary_color: 'os-look', image: 'os-look', highlights: 'os-look', delivery_charge: 'os-pay', minimum_order: 'os-pay', free_delivery_above: 'os-pay', cod_enabled: 'os-pay',
    upi_enabled: 'os-pay', analytics_id: 'os-google', search_console: 'os-google', is_published: 'os-store',
};

const blank = (v) => v === null || v === undefined || String(v).trim() === '';
const number = (v) => !blank(v) && Number.isFinite(Number(v));

export const paymentOn = (form) => Boolean(form.cod_enabled || form.upi_enabled);

// Returns { field: message } for everything wrong. Empty when the form can be saved.
export function validateStore(form, { branches = [], warehouses = [] } = {}) {
    const bad = {};
    if (blank(form.name)) bad.name = 'Write the name of your shop.';
    if (blank(form.slug)) bad.slug = 'Write a link for your store, like my-shop.';
    else if (String(form.slug).length < 3) bad.slug = 'The link needs at least 3 letters.';
    else if (!/^[a-z0-9]+(-[a-z0-9]+)*$/.test(form.slug)) bad.slug = 'Use small letters, numbers and single dashes only, like my-shop.';
    if (!branches.length) bad.branch_id = 'No branch found. Add a branch in Setup first.';
    else if (blank(form.branch_id)) bad.branch_id = 'Choose the branch the store sells from.';
    const stores = warehouses.filter((w) => Number(w.branch_id) === Number(form.branch_id));
    if (!warehouses.length) bad.warehouse_id = 'No warehouse found. Add a warehouse in Setup first.';
    else if (blank(form.warehouse_id) || !stores.some((w) => Number(w.id) === Number(form.warehouse_id))) bad.warehouse_id = 'Choose a warehouse of the selected branch. Orders take stock from it.';
    if (!blank(form.whatsapp) && !/^[6-9]\d{9}$/.test(String(form.whatsapp))) bad.whatsapp = 'Enter a 10 digit mobile number, without +91.';
    if (!blank(form.email) && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(form.email))) bad.email = 'This email does not look right. Example: shop@gmail.com';
    if (!blank(form.fssai) && !/^\d{14}$/.test(String(form.fssai))) bad.fssai = 'An FSSAI number has exactly 14 digits.';
    if (!/^#[0-9a-fA-F]{6}$/.test(String(form.primary_color || ''))) bad.primary_color = 'Pick a colour from the box, or write it like #2e7d32.';
    if (!number(form.delivery_charge) || Number(form.delivery_charge) < 0) bad.delivery_charge = 'Write the delivery charge. Write 0 if delivery is free.';
    if (!number(form.minimum_order) || Number(form.minimum_order) < 0) bad.minimum_order = 'Write the smallest order amount. Write 0 for no minimum.';
    if (!blank(form.free_delivery_above) && (!number(form.free_delivery_above) || Number(form.free_delivery_above) < 0)) bad.free_delivery_above = 'Write an amount, or leave it empty.';
    if (!blank(form.analytics_id) && !/^G-[A-Z0-9]{4,16}$/.test(String(form.analytics_id))) bad.analytics_id = 'It looks like G-XXXXXXXXXX.';
    const promises = String(form.highlights || '').split(/\r?\n/).map((l) => l.trim()).filter(Boolean);
    for (const line of promises) {
        const at = line.indexOf('|');
        const title = (at < 0 ? line : line.slice(0, at)).trim();
        if (!title) { bad.highlights = 'Write a short heading for each promise, like “Easy returns”.'; break; }
        if (title.length > 30 || (at >= 0 && line.slice(at + 1).trim().length > 60)) { bad.highlights = 'Keep each promise short: heading up to 30 letters, detail up to 60.'; break; }
    }
    if (promises.length > 4) bad.highlights = 'Use at most 4 promises.';
    if (form.is_published && !paymentOn(form)) bad.cod_enabled = 'Turn on Cash on delivery or UPI QR before opening the store.';
    return bad;
}

// What is still missing before customers can see the store. Each item says where to fix it.
export function openBlockers(form, ctx = {}) {
    const bad = validateStore({ ...form, is_published: true }, ctx);
    const list = [];
    for (const key of ['branch_id', 'warehouse_id', 'cod_enabled', 'name', 'slug']) if (bad[key]) list.push({ key, text: bad[key] });
    return list;
}
