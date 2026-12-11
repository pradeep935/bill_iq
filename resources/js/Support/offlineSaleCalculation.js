// Offline bills are counted by the same functions as the billing screen (saleTotals.js, which mirrors Laravel's
// SalesCalculationService, fixed packs included). This only names the fields the way the server does.
// Keep the parity test alongside changes to either implementation.
import { round2, saleLine, saleSums } from './saleTotals.js';

export function calculateOfflineLine(item, taxType, invoiceType) {
    const line = saleLine(item, taxType, invoiceType);
    const exempt = ['exempt', 'nil_rated'].includes(taxType) || invoiceType === 'bill_of_supply';
    return {
        gross_amount: line.gross, discount_amount: line.discount, taxable_amount: line.taxable,
        gst_rate: exempt ? 0 : Number(item.gst_rate || 0), cess_rate: exempt ? 0 : Number(item.cess_rate || 0),
        cgst_amount: line.cgst, sgst_amount: line.sgst, igst_amount: line.igst, cess_amount: line.cess,
        line_total: line.total,
    };
}

export function calculateOfflineSale(data) {
    const items = data.items.map((item) => ({ ...item, ...calculateOfflineLine(item, data.tax_type, data.invoice_type) }));
    const sum = (field) => items.reduce((total, item) => total + item[field], 0);
    const sums = saleSums(data);
    const taxableBefore = sum('taxable_amount');
    const ratio = taxableBefore > 0 ? sums.taxable / taxableBefore : 1;
    const paid = data.payments.reduce((total, payment) => total + Number(payment.amount || 0), 0);
    return {
        items, subtotal: sums.subtotal, item_discount_amount: sums.lineDiscount,
        voucher_discount_amount: sums.voucherDiscount, taxable_amount: sums.taxable,
        cgst_amount: round2(sum('cgst_amount') * ratio), sgst_amount: round2(sum('sgst_amount') * ratio),
        igst_amount: round2(sum('igst_amount') * ratio), cess_amount: round2(sum('cess_amount') * ratio),
        round_off: sums.roundOff, grand_total: sums.grand, paid_amount: Math.min(paid, sums.grand),
        balance_amount: round2(Math.max(0, sums.grand - paid)), change_returned: round2(Math.max(0, paid - sums.grand)),
        payment_status: paid <= 0 ? 'unpaid' : (paid >= sums.grand ? 'paid' : 'partial'),
    };
}
