// Dispatch details of a B2B invoice (Tally's "Dispatch Details" box). The same names are saved on the server
// (App\Support\DispatchDetails::FIELDS); the transport fields also feed the e-Way Bill.
export const DISPATCH_FIELDS = [
    'delivery_note_no', 'dispatch_doc_no', 'dispatched_through', 'destination', 'carrier_name', 'transporter_id',
    'lr_rr_no', 'lr_rr_date', 'vehicle_no', 'transport_distance_km',
];

export const DISPATCH_MODES = ['Road', 'Rail', 'Air', 'Ship', 'Courier', 'By Hand'];

export const blankDispatch = () => Object.fromEntries(DISPATCH_FIELDS.map((field) => [field, '']));

/** The dispatch fields of a saved invoice, ready for a form (blank instead of null). */
export const dispatchFrom = (sale = {}) => Object.fromEntries(DISPATCH_FIELDS.map((field) => [field, sale?.[field] ?? '']));

/** Only the fields that were filled in. */
export const filledDispatch = (data = {}) => Object.fromEntries(DISPATCH_FIELDS
    .map((field) => [field, typeof data[field] === 'string' ? data[field].trim() : data[field]])
    .filter(([, value]) => value !== '' && value !== null && value !== undefined));

export const hasDispatch = (data = {}) => Object.keys(filledDispatch(data)).length > 0;
