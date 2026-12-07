// Mirrors Laravel SalesCalculationService for offline checkout. Keep the
// parity test alongside changes to either implementation.
function round(value, places = 2) {
    const scale = 10 ** places;
    const shifted = Math.abs(value) * scale;
    return Math.sign(value) * Math.round(shifted + Number.EPSILON * shifted) / scale;
}

function discount(amount, type, value) {
    if (!type || !(Number(value) > 0)) return 0;
    return round(type === 'percentage' ? amount * Math.min(value, 100) / 100 : Math.min(amount, value));
}

export function calculateOfflineLine(item, taxType, invoiceType) {
    const gross = round(Number(item.quantity || 0) * Number(item.selling_rate || 0));
    const reduction = discount(gross, item.discount_type, item.discount_value);
    const net = Math.max(0, gross - reduction);
    const exempt = ['exempt', 'nil_rated'].includes(taxType) || invoiceType === 'bill_of_supply';
    const gstRate = exempt ? 0 : Number(item.gst_rate || 0);
    const cessRate = exempt ? 0 : Number(item.cess_rate || 0);
    const combined = gstRate + cessRate;
    const taxable = item.tax_inclusive && combined > 0 ? round(net * 100 / (100 + combined)) : round(net);
    const tax = item.tax_inclusive ? round(net - taxable) : round(taxable * combined / 100);
    const gst = combined > 0 ? round(tax * gstRate / combined) : 0;
    const cgst = taxType === 'intrastate' ? round(gst / 2) : 0;
    const sgst = taxType === 'intrastate' ? round(gst - cgst) : 0;
    const igst = taxType === 'interstate' ? gst : 0;
    const cess = round(tax - gst);
    return {
        gross_amount: gross, discount_amount: reduction, taxable_amount: taxable,
        gst_rate: gstRate, cess_rate: cessRate,
        cgst_amount: cgst, sgst_amount: sgst, igst_amount: igst, cess_amount: cess,
        line_total: round(taxable + cgst + sgst + igst + cess),
    };
}

export function calculateOfflineSale(data) {
    const items = data.items.map((item) => ({ ...item, ...calculateOfflineLine(item, data.tax_type, data.invoice_type) }));
    const sum = (field) => items.reduce((total, item) => total + item[field], 0);
    const taxable = sum('taxable_amount');
    const voucherDiscount = discount(taxable, data.voucher_discount_type, data.voucher_discount_value);
    const net = Math.max(0, round(taxable - voucherDiscount));
    const ratio = taxable > 0 ? net / taxable : 1;
    const cgst = round(sum('cgst_amount') * ratio);
    const sgst = round(sum('sgst_amount') * ratio);
    const igst = round(sum('igst_amount') * ratio);
    const cess = round(sum('cess_amount') * ratio);
    const beforeRound = round(net + cgst + sgst + igst + cess + Number(data.shipping_amount || 0) + Number(data.other_charges || 0));
    const roundOff = round(round(beforeRound, 0) - beforeRound);
    const grand = round(beforeRound + roundOff);
    const paid = data.payments.reduce((total, payment) => total + Number(payment.amount || 0), 0);
    return {
        items, subtotal: round(sum('gross_amount')), item_discount_amount: round(sum('discount_amount')),
        voucher_discount_amount: voucherDiscount, taxable_amount: net,
        cgst_amount: cgst, sgst_amount: sgst, igst_amount: igst, cess_amount: cess,
        round_off: roundOff, grand_total: grand, paid_amount: Math.min(paid, grand),
        balance_amount: round(Math.max(0, grand - paid)), change_returned: round(Math.max(0, paid - grand)),
        payment_status: paid <= 0 ? 'unpaid' : (paid >= grand ? 'paid' : 'partial'),
    };
}
