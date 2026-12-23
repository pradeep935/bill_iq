export const offlinePrintFormats = [
    { value: '58mm', label: 'Print 58 mm' },
    { value: '80mm', label: 'Print 80 mm' },
    { value: 'a4', label: 'Print A4' },
];

const escape = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => `&#${char.charCodeAt(0)};`);
const currency = new Intl.NumberFormat('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const quantity = new Intl.NumberFormat('en-US', { maximumFractionDigits: 3 });
const dateText = (value) => /^\d{4}-\d{2}-\d{2}$/.test(value || '') ? value.split('-').reverse().join('-') : '';
const timeText = (value, timeZone) => {
    const date = new Date(value);
    if (!Number.isFinite(date.getTime())) return '';
    const options = { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit', timeZoneName: 'short' };
    try {
        return new Intl.DateTimeFormat('en-GB', { ...options, timeZone }).format(date);
    } catch {
        return new Intl.DateTimeFormat('en-GB', options).format(date);
    }
};

export function preferredOfflinePrintFormat(settings = {}) {
    if (settings.default_print_format === 'thermal') return settings.thermal_paper_width === '58mm' ? '58mm' : '80mm';
    return 'a4';
}

function documentStyle(thermal, width) {
    return `
        * { box-sizing: border-box; }
        html, body { margin: 0; color: #151515; background: white; }
        body { font: ${thermal ? '11px "Courier New", monospace' : '12px Arial, sans-serif'}; line-height: 1.3; }
        main { width: ${thermal ? width - 4 : 192}mm; margin: 0 auto; overflow-wrap: anywhere; }
        h1, h2, p { margin: 0; }
        h1 { font-size: ${thermal ? 14 : 18}px; line-height: 1.22; }
        h2 { font-size: 13px; margin-bottom: 4px; }
        .actions { padding: 10px; text-align: center; }
        .actions button { padding: 6px 12px; border: 1px solid; background: white; font: inherit; cursor: pointer; }
        header { border-bottom: 1px ${thermal ? 'dashed' : 'solid'} #555; padding: 4px 0 7px; }
        .seller { margin-bottom: 6px; }
        .seller img { max-width: 28mm; max-height: 18mm; object-fit: contain; }
        .row { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 4px 8px; margin: 2px 0; }
        .row strong { text-align: right; }
        .reference { grid-template-columns: minmax(35px, auto) minmax(0, 1fr); }
        .reference strong { word-break: break-all; }
        .party { padding: 5px 0; }
        .address, .notes { white-space: pre-line; }
        .item-name { font-weight: bold; }
        .line-detail { font-size: .9em; }
        .line-detail strong { white-space: nowrap; }
        .receipt-item { padding: 4px 0; border-top: 1px dashed #999; break-inside: avoid; }
        table { width: 100%; table-layout: fixed; border-collapse: collapse; margin-top: 6px; }
        thead { display: table-header-group; }
        th, td { padding: 4px; border: 1px solid #777; text-align: left; vertical-align: top; }
        tr { break-inside: avoid; }
        .numeric { text-align: right; font-variant-numeric: tabular-nums; }
        .totals { border-top: 1px ${thermal ? 'dashed' : 'solid'} #555; margin: 6px 0 0; padding-top: 4px; break-inside: avoid; }
        .total { font-size: 1.2em; font-weight: bold; }
        .totals-reference { font-size: .9em; margin-bottom: 3px; }
        .terms { margin-top: 8px; }
        footer { margin-top: 6px; text-align: center; break-inside: avoid; }
        @media screen { main { margin-bottom: 12px; } }
        @media screen and (max-width: 760px) { main.a4 { width: 100%; padding: 0 6px; } }
        @media print { main { margin: 0; } main.a4 { width: 100%; } .actions { display: none; } }
    `;
}

function paperStyle(size) {
    if (size !== 'A5') return '@page { size: A4 portrait; margin: 9mm; }';
    return '@page { size: A5 portrait; margin: 5mm; } main.a4 { width: 138mm; font-size: 10px; } main.a4 h1 { font-size: 14px; } main.a4 th, main.a4 td { padding: 2px; } @media screen and (max-width: 760px) { main.a4 { width: 100%; } } @media print { main.a4 { width: 100%; } }';
}

export function offlineBillHtml(bill, profile, format) {
    if (!offlinePrintFormats.some((option) => option.value === format)) throw new Error('Choose a supported print format.');
    const thermal = format !== 'a4';
    const width = format === '58mm' ? 58 : 80;
    const info = profile || {};
    const options = (thermal ? info.thermal_print_options : info.a4_print_options) || {};
    const official = bill.status === 'synced' && Number.isSafeInteger(bill.server_invoice_id) && bill.server_invoice_id > 0
        ? bill.server_invoice_number : '';
    const title = official ? 'Synced invoice copy' : 'Offline receipt · Pending synchronization';
    const seller = info.name || bill.business?.name || 'Bill IQ';
    const customer = bill.customer?.customer_name || 'Walk-in Customer';
    const logo = (thermal ? info.show_logo_on_thermal_receipt : info.show_logo_on_invoice)
        && /^data:image\/(?:png|jpeg|gif);base64,[A-Za-z0-9+/]+={0,2}$/.test(info.logo_data || '');
    const money = (value) => `${thermal ? '' : 'Rs. '}${currency.format(Number(value) || 0)}`;
    const row = (label, value, className = '') => `<div class="row ${className}"><span>${escape(label)}</span><strong>${escape(value)}</strong></div>`;
    const field = (label, value) => value ? row(label, value) : '';
    const amount = (label, value, className) => row(label, money(value), className);
    const optionalAmount = (label, value) => Number(value) ? amount(label, value) : '';
    const totals = bill.totals;
    const payload = bill.payload || {};
    const party = (thermal ? options.show_customer : options.show_customer_info) !== false
        ? `<section class="party" aria-label="Customer"><strong>${escape(customer)}</strong>${field('GSTIN', bill.customer?.gstin)}</section>` : '';
    // Dispatch details of a B2B bill, printed on A4 only (as on the server's invoice).
    const dispatchRows = thermal ? '' : [
        ['Delivery Note No(s)', payload.delivery_note_no], ['Dispatch Doc No.', payload.dispatch_doc_no],
        ['Dispatched through', payload.dispatched_through], ['Destination', payload.destination],
        ['Carrier Name/Agent', payload.carrier_name], ['Transporter ID', payload.transporter_id],
        ['Bill of Lading/LR-RR No.', [payload.lr_rr_no, payload.lr_rr_date ? `dt. ${payload.lr_rr_date}` : ''].filter(Boolean).join(' ')],
        ['Motor Vehicle No.', payload.vehicle_no], ['Distance', Number(payload.transport_distance_km) ? `${payload.transport_distance_km} km` : ''],
    ].map(([label, value]) => field(label, String(value || '').trim())).join('');
    const dispatch = dispatchRows ? `<section class="party" aria-label="Dispatch details"><strong>Dispatch Details</strong>${dispatchRows}</section>` : '';
    const company = options.show_business_info !== false ? `<div class="seller">
        ${logo ? `<img alt="Company logo" src="${escape(info.logo_data)}">` : ''}
        <h1>${escape(seller)}</h1>
        ${info.address || bill.branch?.address ? `<p class="address">${escape(info.address || bill.branch.address)}</p>` : ''}
        ${field('Phone', info.phone)}${field('Email', info.email)}
        ${(!thermal || options.show_gstin !== false) ? field('GSTIN', info.gstin) : ''}
    </div>` : '';

    const showTax = (thermal ? options.show_tax_breakup : options.show_tax_summary) !== false;
    const showPayment = !thermal || options.show_payment_details !== false;
    const items = totals.items.map((item, index) => {
        const itemPrint = bill.print_items?.[index] || {};
        const description = [
            itemPrint.variant_sku ? `Variant ${itemPrint.variant_sku}` : (item.product_variant_id ? `Variant #${item.product_variant_id}` : ''),
            item.sku ? `SKU ${item.sku}` : '',
            itemPrint.barcode ? `Barcode ${itemPrint.barcode}` : '',
            item.hsn_code && (thermal ? showTax : options.show_hsn !== false) ? `HSN ${item.hsn_code}` : '',
        ].filter(Boolean).join(' · ');
        const name = `<div class="item-name">${escape(item.product || 'Item')}</div>
            ${description ? `<div class="line-detail">${escape(description)}</div>` : ''}
            ${item.remarks ? `<div class="line-detail notes">${escape(item.remarks)}</div>` : ''}`;
        const pack = item.pack_snapshot;
        const count = pack ? `${quantity.format(pack.count)} x ${pack.label}` : `${quantity.format(Number(item.quantity) || 0)} ${item.unit || 'PCS'}`;
        const unitPrice = pack ? pack.price : item.selling_rate;
        const free = Number(item.free_quantity) ? ` + ${quantity.format(item.free_quantity)} free` : '';
        const tax = showTax
            ? `<div class="line-detail">GST ${escape(item.gst_rate)}%${Number(item.cess_rate) ? ` · Cess ${escape(item.cess_rate)}%` : ''}</div>` : '';
        const mrp = Number(item.mrp) > Number(unitPrice) && (!thermal || options.show_item_savings !== false)
            ? `<div class="line-detail">MRP ${money(item.mrp)}</div>` : '';
        const rate = `${money(unitPrice)}<div class="line-detail">${item.tax_inclusive ? 'Tax incl.' : 'Tax excl.'}</div>${mrp}`;
        if (thermal) {
            return `<article class="receipt-item">${name}
                ${row(`${count}${free} × ${money(unitPrice)}`, money(item.line_total))}
                <div class="line-detail">${item.tax_inclusive ? 'Tax incl.' : 'Tax excl.'}</div>${mrp}${tax}
                ${optionalAmount('Item discount', item.discount_amount)}</article>`;
        }
        return `<tr><td>${name}${tax}</td><td class="numeric">${escape(count + free)}</td>
            <td class="numeric">${rate}</td><td class="numeric">${money(item.discount_amount)}</td>
            <td class="numeric">${money(item.line_total)}</td></tr>`;
    }).join('');
    const itemSection = thermal ? `<section aria-label="Items">${items}</section>`
        : `<table aria-label="Items"><colgroup><col style="width:43%"><col style="width:14%"><col style="width:15%"><col style="width:12%"><col style="width:16%"></colgroup>
        <thead><tr><th>Item</th><th class="numeric">Quantity</th><th class="numeric">Rate</th><th class="numeric">Discount</th><th class="numeric">Line total</th></tr></thead><tbody>${items}</tbody></table>`;
    const taxRows = showTax ? amount('Taxable value', totals.taxable_amount)
        + (payload.tax_type === 'interstate' ? amount('IGST', totals.igst_amount)
            : amount('CGST', totals.cgst_amount) + amount('SGST', totals.sgst_amount))
        + optionalAmount('Cess', totals.cess_amount) : '';
    const cash = payload.payments?.[0];
    const payment = field('Payment', bill.payment_method) + amount('Amount paid', totals.paid_amount)
        + (showPayment ? (cash ? amount('Cash received', cash.amount) : '')
            + optionalAmount('Change returned', totals.change_returned) + optionalAmount('Balance due', totals.balance_amount) : '');
    const terms = payload.terms_and_conditions || (payload.invoice_type === 'tax_invoice' && info.b2b_terms) || info.terms;
    const footer = thermal && info.thermal_footer_text !== undefined
        ? `<footer>${escape(info.thermal_footer_text || 'Thank You')}</footer>`
        : (!thermal && options.show_terms !== false && terms ? `<p class="terms notes">${escape(terms)}</p>` : '');
    // User data is text, and the only permitted resource is the captured raster logo.
    return `<!doctype html><html lang="en"><head><meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
        <title>${escape(official || bill.temporary_reference)} · Bill IQ</title>
        <style>${documentStyle(thermal, width)}</style><style id="paper-size">${thermal ? '' : paperStyle(info.a4_print_options?.paper_size)}</style>
        </head><body><div class="actions"><button type="button" id="print-offline-bill">Print / Save PDF</button></div>
        <main class="${thermal ? 'thermal' : 'a4'}" data-format="${format}">
        <header>${company}<h2>${title}</h2>
            ${field('Invoice No.', official)}
            ${row('OFF reference', bill.temporary_reference, 'reference')}
            ${field('Bill date', dateText(payload.invoice_date))}
            ${field('Saved at', timeText(bill.created_at, bill.print_time_zone))}
            ${field('Branch', [bill.branch?.name, bill.branch?.code, bill.branch?.city, bill.branch?.state].filter(Boolean).join(' · '))}
        </header>
        ${party}${dispatch}${itemSection}
        <section class="totals" aria-label="Totals">
            ${thermal ? '' : `<p class="totals-reference">Totals for ${official ? `invoice ${escape(official)} · ` : ''}OFF reference ${escape(bill.temporary_reference)}</p>`}
            ${amount('Subtotal', totals.subtotal)}
            ${optionalAmount('Item discounts', totals.item_discount_amount)}
            ${optionalAmount('Bill discount', totals.voucher_discount_amount)}
            ${taxRows}${optionalAmount('Shipping', payload.shipping_amount)}${optionalAmount('Other charges', payload.other_charges)}
            ${optionalAmount('Round off', totals.round_off)}${amount('Total', totals.grand_total, 'total')}
            ${payment}
        </section>${footer}</main></body></html>`;
}

export async function renderOfflineBill(popup, bill, profile, format, autoPrint = false) {
    const doc = popup.document;
    doc.open();
    doc.write(offlineBillHtml(bill, profile, format));
    doc.close();

    const thermal = format !== 'a4';
    const measurePaper = () => {
        if (!thermal) return;
        const height = doc.querySelector('main').getBoundingClientRect().height;
        // CSS paged media needs a concrete height for a custom paper size.
        // Cap the roll segment so unusually long receipts can flow onto more pages.
        const millimetres = Math.min(1000, Math.max(24, Math.ceil(height * 25.4 / 96 + 5)));
        doc.getElementById('paper-size').textContent = `@page { size: ${format} ${millimetres}mm; margin: 2mm; }`;
    };
    const print = () => {
        measurePaper();
        popup.focus();
        popup.print();
    };
    const button = doc.getElementById('print-offline-bill');
    button.addEventListener('click', print);
    const logo = doc.querySelector('img');
    if (logo?.decode) await logo.decode().catch(() => {});
    if (popup.closed) return;
    measurePaper();
    if (autoPrint) print();
}
