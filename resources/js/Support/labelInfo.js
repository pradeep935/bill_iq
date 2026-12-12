import { isFixedPack, packBarcode, packName } from './packRates.js';

// What a barcode label says about a product.

// The pack size written in the product name: "Little Millet Noodles 250gm" gives "250 g".
export const packSize = (name) => {
    const found = [...String(name || '').replace(/_/g, ' ').matchAll(/(\d+(?:\.\d+)?)\s*(mg|kgs?|ml|ltrs?|litres?|liters?|grams?|gms?|g|l)(?![a-z0-9])/gi)].pop();
    if (!found) return '';
    const unit = found[2].toLowerCase();
    const short = unit === 'mg' || unit === 'ml' ? unit : unit.startsWith('k') ? 'kg' : unit.startsWith('g') ? 'g' : 'L';
    return `${found[1]} ${short}`;
};

export const rupees = (value) => {
    const amount = Math.round(Number(value || 0) * 100) / 100;
    return `Rs. ${amount.toLocaleString('en-IN', { minimumFractionDigits: Number.isInteger(amount) ? 0 : 2, maximumFractionDigits: 2 })}`;
};

// What the buyer pays for one: the selling price, with GST added when the price is kept without it.
export const priceWithTax = (product) => {
    const price = Number(product?.selling_price || 0);
    const rate = product?.tax_inclusive ? 0 : Number(product?.gst_rate || 0) + Number(product?.cess_rate || 0);
    const total = Math.round(price * (100 + rate)) / 100;
    // A price saved without GST can come back a paisa or two off the whole rupee it was meant to be.
    return Math.abs(total - Math.round(total)) < 0.025 ? Math.round(total) : total;
};

// A product sold in fixed packets (500 g, 1 kg) keeps each price and MRP on the packet, so it gets
// one label per packet. The product's own label is kept only when it has a price of its own.
export const labelEntries = (product) => {
    const packs = (product.sale_packs || []).filter((pack) => isFixedPack(pack) && Number(pack.pack_price) > 0);
    if (!packs.length) return [product];
    const own = Number(product.selling_price) > 0 ? [product] : [];

    return [...own, ...packs.map((pack) => ({
        ...product,
        primary_barcode: packBarcode(product.id, pack.quantity) || product.primary_barcode,
        selling_price: pack.pack_price,
        mrp: Number(pack.mrp) > 0 ? pack.mrp : null,
        net_qty: packName(pack, typeof product.unit === 'string' ? product.unit : product.unit?.code),
    }))];
};
