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
    return { sale_packs: packs, usual_rate: number(product.selling_rate), usual_mrp: product.mrp || '', rate_auto: packs.length > 0 };
};
