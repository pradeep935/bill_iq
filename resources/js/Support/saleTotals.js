// Mirrors app/Services/SalesCalculationService.php, rounding at the same steps, so the total on the screen is the
// total that gets saved. Otherwise a loose-weight bill can be saved a rupee higher than the money collected.

const number = (value) => Number(value || 0);

// Same two steps as money() on the server: settle float noise at 6 decimals, then 2 decimals (64.285 gives 64.29).
export const round2 = (value) => {
    const settled = Math.round(Math.abs(value) * 1000000);
    return (Math.sign(value) * Math.round(settled / 10000)) / 100;
};

const discountOn = (amount, type, value) => {
    if (number(value) <= 0) return 0;
    return round2(type === 'percentage' ? amount * Math.min(number(value), 100) / 100 : Math.min(amount, number(value)));
};

export const saleLine = (item, taxType, invoiceType) => {
    const pack = item.pack_snapshot;
    const gross = round2(pack ? number(pack.count) * number(pack.price) : number(item.quantity) * number(item.selling_rate));
    const discount = discountOn(gross, item.discount_type, item.discount_value);
    const net = Math.max(0, gross - discount);
    const taxFree = ['exempt', 'nil_rated'].includes(taxType) || invoiceType === 'bill_of_supply';
    const gstRate = taxFree ? 0 : number(item.gst_rate);
    const rate = taxFree ? 0 : gstRate + number(item.cess_rate);
    const inclusive = Boolean(item.tax_inclusive) && rate > 0;
    const taxable = round2(inclusive ? net * 100 / (100 + rate) : net);
    const tax = round2(inclusive ? net - taxable : taxable * rate / 100);
    const gst = rate > 0 ? round2(tax * (gstRate / rate)) : 0;
    const cess = round2(tax - gst);
    const cgst = taxType === 'intrastate' ? round2(gst / 2) : 0;
    const sgst = taxType === 'intrastate' ? round2(gst - cgst) : 0;
    const igst = taxType === 'interstate' ? gst : 0;
    return { gross, discount, taxable, tax: round2(cgst + sgst + igst + cess), cgst, sgst, igst, cess, total: round2(taxable + cgst + sgst + igst + cess) };
};

// sale: the form being billed (items, tax and invoice type, bill discount, shipping and other charges).
export const saleSums = (sale) => {
    const lines = (sale.items || []).map((item) => saleLine(item, sale.tax_type, sale.invoice_type));
    const sum = (key) => lines.reduce((total, line) => total + line[key], 0);
    const taxableBefore = sum('taxable');
    const voucherDiscount = discountOn(taxableBefore, sale.voucher_discount_type, sale.voucher_discount_value);
    const taxable = Math.max(0, round2(taxableBefore - voucherDiscount));
    const ratio = taxableBefore > 0 ? taxable / taxableBefore : 1;
    const tax = round2(['cgst', 'sgst', 'igst', 'cess'].reduce((total, key) => total + round2(sum(key) * ratio), 0));
    const beforeRound = round2(taxable + tax + number(sale.shipping_amount) + number(sale.other_charges));
    const grand = Math.round(beforeRound);
    return { subtotal: round2(sum('gross')), lineDiscount: round2(sum('discount')), voucherDiscount, taxable, tax, roundOff: round2(grand - beforeRound), grand };
};

// "You saved", counted as the printed bill counts it: MRP less what is paid for those goods, GST included, plus
// the bill discount. A line without an MRP saves nothing. See savedAmount() in InvoiceDocumentRenderer.php.
export const lineSaving = (item, line) => {
    const units = number(item.pack_snapshot ? item.pack_snapshot.count : item.quantity);
    const mrp = number(item.mrp) * units;
    return { mrp: mrp > 0 ? mrp : line.total, saved: mrp > 0 ? Math.max(0, mrp - line.total) : 0 };
};

export const saleSaving = (sale) => {
    const lines = (sale.items || []).map((item) => saleLine(item, sale.tax_type, sale.invoice_type));
    const savings = lines.map((line, index) => lineSaving(sale.items[index], line));
    const sums = saleSums(sale);
    const billDiscount = sums.voucherDiscount > 0
        ? Math.max(0, round2(lines.reduce((total, line) => total + line.total, 0) - sums.taxable - sums.tax))
        : 0;
    return {
        mrpTotal: round2(savings.reduce((total, row) => total + row.mrp, 0)),
        saved: round2(savings.reduce((total, row) => total + row.saved, 0) + billDiscount),
    };
};
