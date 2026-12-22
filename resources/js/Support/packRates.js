// Rates for smaller quantities (packets). A pack row means: up to this quantity, charge this rate per unit.

const kinds = [
    { unit: /^(kg|kgs|kilo|kilogram|kilograms)$/i, small: 'g', per: 1000 },
    { unit: /^(l|lt|ltr|litre|litres|liter|liters)$/i, small: 'ml', per: 1000 },
    { unit: /^(m|mtr|meter|meters|metre|metres)$/i, small: 'cm', per: 100 },
];
const kindOf = (unit) => kinds.find((kind) => kind.unit.test(String(unit || '').trim())) || null;
const number = (value) => Number(value || 0);

// Units that can be sold in parts (half a kilo). Counted units stay whole unless the product has packs below 1.
export const allowsFraction = (item) => Boolean(kindOf(item.unit)) || (item.sale_packs || []).some((pack) => !Number.isInteger(number(pack.quantity)));
export const smallUnit = (unit) => kindOf(unit);

export const packName = (pack, unit) => {
    if (pack.label) return pack.label;
    const kind = kindOf(unit);
    const quantity = number(pack.quantity);
    return kind && quantity < 1 ? `${Math.round(quantity * kind.per * 1000) / 1000} ${kind.small}` : `${quantity} ${unit || ''}`.trim();
};

export const isFixedPack = (pack) => pack.pack_price !== undefined && pack.pack_price !== null && pack.pack_price !== '';

export const stockPackOptions = (packs, available, unit) => {
    const stock = Math.max(0, Math.round(available * 1000));
    return packs.flatMap(pack => {
        const factor = Math.round(Number(pack.quantity) * 1000);
        // Fixed packs and quantity rates (500ML, 1LTR...) both take stock, so every size is listed.
        if (!Number.isFinite(factor) || factor <= 0) return [];
        return [{ name: packName(pack, unit), deduction: factor / 1000, count: Math.floor(stock / factor) }];
    });
};

export const hasFixedPackPricing = (packs) => packs.length > 0 && packs.every(pack =>
    pack.fixed && Number.isFinite(Number(pack.quantity)) && Number(pack.quantity) >= 0.001
    && Number.isFinite(Number(pack.pack_price)) && Number(pack.pack_price) > 0
);

export const selectFixedPack = (pack, unit) => ({
    factor: number(pack.quantity),
    count: 1,
    price: number(pack.pack_price),
    label: packName(pack, unit),
});

export const syncFixedPack = (item) => {
    const { count, factor, price } = item.pack_snapshot;
    item.quantity = Math.round(number(count) * factor * 1000) / 1000;
    item.selling_rate = Math.round(number(price) / factor * 100) / 100;
};

export const packProfit = (price, cost) => {
    const profit = number(price) - number(cost);
    return { profit, margin: number(price) > 0 ? profit / number(price) * 100 : null };
};

// Each fixed packet has its own barcode, made from the product and the packet size, so nothing extra is stored and
// printed labels keep working when a price changes: 21, then the product number, then the size in thousandths.
export const packBarcode = (productId, quantity) => {
    const id = number(productId);
    const size = Math.round(number(quantity) * 1000);
    if (!(id > 0 && id <= 999999 && size > 0 && size <= 999999)) return '';
    return `21${String(id).padStart(6, '0')}${String(size).padStart(6, '0')}`;
};
export const readPackBarcode = (code) => {
    const found = /^21(\d{6})(\d{6})$/.exec(String(code || '').trim());
    return found ? { productId: Number(found[1]), quantity: Number(found[2]) / 1000 } : null;
};
// A printed size code contains only the product and quantity, not the pack label.
export const hasAmbiguousPackSize = (packs, quantity) =>
    (packs || []).filter(pack => isFixedPack(pack) && number(pack.quantity) === number(quantity)).length > 1;

// Packs of one size (a bottle and its refill) share a label barcode; their name tells them apart.
export const fixedPacksOfSize = (packs, quantity) => (packs || []).filter((pack) => isFixedPack(pack) && number(pack.quantity) === number(quantity));

export const fixedPackOf = (packs, quantity, label = '', unit = '') => {
    const same = fixedPacksOfSize(packs, quantity);
    return (label ? same.find((pack) => packName(pack, unit) === label) : same[0]) || null;
};

export const rateFor = (packs, quantity, usualRate) => {
    const amount = number(quantity);
    const pack = (packs || []).find((row) => !isFixedPack(row) && number(row.quantity) >= amount - 0.0000001);
    return pack && number(pack.rate) > 0 ? number(pack.rate) : usualRate;
};

export const mrpFor = (packs, quantity, usualMrp) => {
    const amount = number(quantity);
    const pack = (packs || []).find((row) => !isFixedPack(row) && number(row.quantity) >= amount - 0.0000001);
    return pack && number(pack.mrp) > 0 ? number(pack.mrp) : usualMrp;
};

// Keeps MRP in step with the quantity, and the rate too until someone types a rate by hand.
export const applyPackRate = (item, rateKey = 'selling_rate') => {
    if (item.pack_snapshot) return;
    if (!item.sale_packs?.length || number(item.quantity) <= 0) return;
    if (item.sale_packs.some((pack) => !isFixedPack(pack) && number(pack.mrp) > 0)) item.mrp = mrpFor(item.sale_packs, item.quantity, item.usual_mrp);
    if (!item.rate_auto) return;
    item[rateKey] = rateFor(item.sale_packs, item.quantity, item.usual_rate);
};

export const packFields = (product, priceType = 'retail') => {
    const packs = priceType === 'retail' ? (product.sale_packs || []) : [];
    // The wholesale rate matters only on the normal price list; other lists already have their own rate.
    const bulk = priceType === 'retail' && number(product.wholesale_rate) > 0
        ? { retail_rate: number(product.selling_rate), wholesale_rate: number(product.wholesale_rate) } : {};
    return { sale_packs: packs, usual_rate: number(product.selling_rate), usual_mrp: product.mrp || '', rate_auto: packs.length > 0, ...bulk };
};

// A B2B bill takes the wholesale rate, a retail bill the normal one. A rate typed by hand is left alone,
// and so is a fixed packet, which has its own price.
export const applyBillRate = (item, invoiceType) => {
    if (!item.wholesale_rate || item.pack_snapshot) return;
    if (invoiceType === 'tax_invoice') {
        if (!item.rate_auto && number(item.selling_rate) !== item.retail_rate) return;
        item.selling_rate = item.wholesale_rate;
        item.rate_auto = false;
        item.bulk_rate = true;
    } else if (item.bulk_rate) {
        item.bulk_rate = false;
        if (number(item.selling_rate) !== item.wholesale_rate) return;
        item.selling_rate = item.retail_rate;
        item.rate_auto = (item.sale_packs?.length || 0) > 0;
        applyPackRate(item);
    }
};
