import { isFixedPack, packName } from './packRates.js';

// Fixed packs (250GM jar, 250GM refill) on a delivery challan.
export { packName };
export const fixedPacksOf = (product) => (Array.isArray(product?.sale_packs) ? product.sale_packs : []).filter(isFixedPack);
// Two packs may share a size, so the name is part of the key.
export const packKey = (pack) => `${Number(pack.quantity)}|${pack.label || ''}`;

/** One challan line as the server takes it. Throws the message to show when no size is chosen. */
export const challanPackPayload = (item, product) => {
    const { pack: key, ...line } = item;
    const packs = fixedPacksOf(product);
    if (!packs.length || key === 'loose') return line;
    const pack = packs.find((row) => packKey(row) === key);
    if (!pack) throw new Error(`Choose the pack size of ${product.name}, or “Loose”.`);
    const count = Number(line.dispatch_quantity);
    if (!Number.isInteger(count) || count < 1) throw new Error(`Type how many packs of ${product.name} are going, for example 3.`);
    return { ...line, pack: { quantity: Number(pack.quantity), label: pack.label || '', count } };
};
