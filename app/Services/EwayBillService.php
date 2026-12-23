<?php

namespace App\Services;

use App\Models\SalesVoucher;
use App\Support\DispatchDetails;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Makes the JSON file the e-Way Bill portal (ewaybillgst.gov.in > e-Waybill > Generate Bulk) takes, for a posted
 * sales invoice. Every problem the portal would reject is listed first, in words the person can act on.
 * The number the portal gives back is then recorded on the invoice (DispatchDetails::EWAY_FIELDS).
 */
class EwayBillService
{
    public const VERSION = '1.0.0621';
    private const MAX_ITEMS = 250;

    /** Units the portal knows (UQC). Anything else is sent as OTH. */
    private const UQC = ['BAG', 'BAL', 'BDL', 'BKL', 'BOU', 'BOX', 'BTL', 'BUN', 'CAN', 'CBM', 'CCM', 'CMS', 'CTN', 'DOZ', 'DRM', 'GGK', 'GMS', 'GRS', 'GYD', 'KGS', 'KLR', 'KME', 'LTR', 'MLT', 'MTR', 'MTS', 'NOS', 'OTH', 'PAC', 'PCS', 'PRS', 'QTL', 'ROL', 'SET', 'SQF', 'SQM', 'SQY', 'TBS', 'TGM', 'THD', 'TON', 'TUB', 'UGS', 'UNT', 'YDS'];
    private const UNIT_ALIASES = [
        'PKT' => 'PAC', 'PACK' => 'PAC', 'PACKET' => 'PAC', 'KG' => 'KGS', 'KGM' => 'KGS', 'G' => 'GMS', 'GM' => 'GMS', 'GRAM' => 'GMS',
        'L' => 'LTR', 'LT' => 'LTR', 'LITRE' => 'LTR', 'ML' => 'MLT', 'MT' => 'MTS', 'TONNE' => 'TON', 'M' => 'MTR', 'METER' => 'MTR',
        'PC' => 'PCS', 'PIECE' => 'PCS', 'PIECES' => 'PCS', 'NO' => 'NOS', 'NUMBERS' => 'NOS', 'DZ' => 'DOZ', 'DOZEN' => 'DOZ',
        'PAIR' => 'PRS', 'CARTON' => 'CTN', 'BOTTLE' => 'BTL', 'ROLL' => 'ROL', 'TUBE' => 'TUB', 'BUNDLE' => 'BDL',
    ];

    /**
     * @return array{ready: bool, errors: list<string>, warnings: list<string>, payload: array|null, filename: string}
     */
    public function prepare(SalesVoucher $voucher): array
    {
        $voucher->loadMissing(['items.unit', 'items.product', 'customer', 'branch']);
        $errors = [];
        $warnings = [];

        if (! in_array($voucher->status, ['approved', 'confirmed'], true)) {
            $errors[] = 'Post the invoice first. An e-Way Bill is made only for a posted invoice.';
        }
        if ($voucher->eway_bill_no) {
            $warnings[] = 'e-Way Bill ' . $voucher->eway_bill_no . ' is already recorded for this invoice. Make a new one only if the old one was cancelled on the portal.';
        }

        $company = DB::table('companies')->where('id', $voucher->business_id)->first();
        $branch = $voucher->branch;
        $customer = $voucher->customer;

        // Seller (consignor)
        $fromGstin = strtoupper(trim((string) ($company->gstin ?? '')));
        if (! $this->validGstin($fromGstin)) {
            $errors[] = 'Your business GSTIN is missing or wrong. Add it in Settings > Business Profile.';
        }
        $fromAddress = (string) (($branch->address ?? null) ?: ($company->address ?? ''));
        $fromPincode = $this->pincode($company->pincode ?? null, $fromAddress);
        if (! $fromPincode) {
            $errors[] = 'Your business PIN code is missing. Add it in Settings > Business Profile.';
        }
        $fromPlace = $this->text(($branch->city ?? null) ?: ($company->city ?? null) ?: ($company->state ?? ''), 50);
        if ($fromPlace === '') {
            $errors[] = 'Your business city is missing. Add it in Settings > Business Profile.';
        }
        $fromState = $fromGstin !== '' ? (int) substr($fromGstin, 0, 2) : 0;
        $actualFromState = $this->stateCode($branch->state_id ?? null, $branch->state ?? null) ?: $fromState;

        // Buyer (consignee)
        $toGstin = strtoupper(trim((string) ($voucher->customer_gstin_snapshot ?: ($customer->gstin ?? ''))));
        if ($toGstin !== '' && ! $this->validGstin($toGstin)) {
            $errors[] = "Customer GSTIN {$toGstin} is not a valid GSTIN. Correct it in the customer master.";
        }
        $toName = $this->text($voucher->customer_name_snapshot ?: ($customer->customer_name ?? ''), 100);
        if ($toName === '' || ($customer && $customer->customer_type === 'walk_in')) {
            $errors[] = 'Choose the customer on the invoice. An e-Way Bill needs the buyer\'s name and address.';
        }
        $toAddress = (string) ($voucher->shipping_address_snapshot ?: $voucher->billing_address_snapshot ?: ($customer->shipping_address ?? null) ?: ($customer->billing_address ?? ''));
        if (trim($toAddress) === '') {
            $errors[] = 'Customer address is missing. Add the billing or shipping address in the customer master.';
        }
        $toPincode = $this->pincode($customer->pincode ?? null, $toAddress);
        if (! $toPincode) {
            $errors[] = 'Customer PIN code is missing. Add it in the customer master.';
        }
        $customerState = $this->stateCode($customer->state_id ?? null);
        $toState = $toGstin !== '' ? (int) substr($toGstin, 0, 2) : ($customerState ?: ($voucher->tax_type === 'interstate' ? 0 : $fromState));
        if (! $toState) {
            $errors[] = 'Customer state is missing. Add it in the customer master.';
        }
        $toPlace = $this->text($voucher->destination ?: ($customer->city ?? ''), 50);
        if ($toPlace === '') {
            $errors[] = 'Destination is missing. Fill Destination in Dispatch Details, or the customer\'s city.';
        }
        if ($fromState && $toState && $voucher->invoice_type !== 'bill_of_supply') {
            if ($voucher->tax_type === 'interstate' && $fromState === $toState) {
                $errors[] = 'The invoice charges IGST but the buyer is in your own state. Correct the tax type or the customer\'s state/GSTIN.';
            }
            if ($voucher->tax_type === 'intrastate' && $fromState !== $toState) {
                $errors[] = 'The invoice charges CGST + SGST but the buyer is in another state. Correct the tax type or the customer\'s state/GSTIN.';
            }
        }

        // Document
        $docNo = (string) $voucher->invoice_number;
        if (! preg_match('/^[A-Za-z1-9][A-Za-z0-9\/-]{0,15}$/', $docNo)) {
            $errors[] = "Invoice number {$docNo} cannot go on an e-Way Bill: the portal allows up to 16 letters, digits, / and -, not starting with 0, / or -.";
        }

        // Transport (Part-B)
        $mode = DispatchDetails::transportMode($voucher->dispatched_through);
        $vehicle = (string) $voucher->vehicle_no;
        $transporterId = strtoupper((string) $voucher->transporter_id);
        $transDocNo = (string) $voucher->lr_rr_no;
        $transDocDate = $voucher->lr_rr_date ? Carbon::parse($voucher->lr_rr_date) : null;
        $partAOnly = false;
        if ($transporterId !== '' && ! $this->validGstin($transporterId) && ! preg_match('/^[0-9]{2}[0-9A-Z]{13}$/', $transporterId)) {
            $errors[] = 'Transporter ID must be the transporter\'s 15-character GSTIN or TRANSIN.';
        }
        if ($mode === 1) {
            if ($vehicle === '' && $transporterId === '') {
                $errors[] = 'Enter the Motor Vehicle No. in Dispatch Details (or the Transporter ID, if the transporter will add the vehicle).';
            } elseif ($vehicle === '') {
                $partAOnly = true;
                $warnings[] = 'No vehicle number: the e-Way Bill is made as Part-A only. The transporter must add the vehicle on the portal before the goods move.';
            } elseif (! preg_match('/^([A-Z]{2}[0-9]{1,2}[A-Z]{0,3}[0-9]{1,4}|[0-9]{2}BH[0-9]{4}[A-Z]{1,2}|TR[0-9A-Z]{5,13}|TM[0-9A-Z]{4,13}|DF[0-9A-Z]{4,13}|TC[0-9A-Z]{4,13})$/', $vehicle)) {
                $errors[] = "Vehicle number {$vehicle} does not look right. Write it like UK07AB1234.";
            }
        } elseif ($transDocNo === '' || ! $transDocDate) {
            $errors[] = 'For transport by ' . ($voucher->dispatched_through ?: 'rail, air or ship') . ', fill the Bill of Lading/LR-RR No. and its date in Dispatch Details.';
        }
        if ($transDocNo !== '' && ! preg_match('/^[A-Za-z0-9\/-]{1,15}$/', $transDocNo)) {
            $errors[] = "LR/RR No. {$transDocNo} cannot go on an e-Way Bill: the portal allows up to 15 letters, digits, / and -.";
        }
        if ($transDocDate && $voucher->invoice_date && $transDocDate->lt($voucher->invoice_date)) {
            $errors[] = 'The LR/RR date is before the invoice date. The portal does not accept that.';
        }
        $distance = (int) ($voucher->transport_distance_km ?? 0);
        if ($distance === 0) {
            $warnings[] = 'Distance is left blank: the portal works it out from the two PIN codes.';
        }

        // Items
        $items = [];
        foreach ($voucher->items->values() as $index => $item) {
            $name = $this->text($item->product_name_snapshot ?: ($item->product->name ?? 'Item'), 100);
            $hsn = preg_replace('/\D/', '', (string) ($item->hsn_code_snapshot ?: ($item->product?->getAttributes()['hsn_code'] ?? '')));
            if (strlen($hsn) < 4 || strlen($hsn) > 8) {
                $errors[] = "Line " . ($index + 1) . " ({$name}): HSN code is missing. Add it to the product or the invoice line.";
            } elseif (str_starts_with($hsn, '99')) {
                $errors[] = "Line " . ($index + 1) . " ({$name}): {$hsn} is a service (SAC) code. An e-Way Bill is only for goods.";
            }
            $gst = (float) $item->gst_rate;
            $interstate = $voucher->tax_type === 'interstate';
            $taxFree = $voucher->invoice_type === 'bill_of_supply' || in_array($voucher->tax_type, ['exempt', 'nil_rated'], true);
            $items[] = [
                'itemNo' => $index + 1,
                'productName' => $name,
                'productDesc' => $this->text(trim($name . ' ' . (string) $item->remarks), 100),
                'hsnCode' => (int) $hsn,
                'quantity' => round((float) $item->quantity + (float) $item->free_quantity, 3),
                'qtyUnit' => $this->unit($item->unit),
                'taxableAmount' => round((float) $item->taxable_amount, 2),
                'sgstRate' => $taxFree || $interstate ? 0 : round($gst / 2, 3),
                'cgstRate' => $taxFree || $interstate ? 0 : round($gst / 2, 3),
                'igstRate' => $taxFree || ! $interstate ? 0 : round($gst, 3),
                'cessRate' => round((float) $item->cess_rate, 3),
                'cessNonAdvol' => 0,
            ];
        }
        if (! $items) {
            $errors[] = 'The invoice has no items.';
        }
        if (count($items) > self::MAX_ITEMS) {
            $errors[] = 'The portal takes at most ' . self::MAX_ITEMS . ' lines on one e-Way Bill. This invoice has ' . count($items) . '.';
        }

        // Amounts: shipping, other charges, bill discount and round off go in "other value".
        $taxable = round((float) $voucher->taxable_amount, 2);
        $taxes = round((float) $voucher->cgst_amount + (float) $voucher->sgst_amount + (float) $voucher->igst_amount + (float) $voucher->cess_amount, 2);
        $total = round((float) $voucher->grand_total, 2);
        $other = round($total - $taxable - $taxes, 2);
        if ($total < 50000) {
            $warnings[] = 'Invoice value is below Rs. 50,000. An e-Way Bill is usually not needed, but you can still make one (some states have their own limit for movement within the state).';
        }

        $main = collect($items)->sortByDesc('taxableAmount')->first();
        [$fromAddr1, $fromAddr2] = $this->addressLines($fromAddress);
        [$toAddr1, $toAddr2] = $this->addressLines($toAddress);

        $bill = [
            'userGstin' => $fromGstin,
            'supplyType' => 'O',
            'subSupplyType' => 1,
            'subSupplyDesc' => '',
            'docType' => $voucher->invoice_type === 'bill_of_supply' ? 'BIL' : 'INV',
            'docNo' => $docNo,
            'docDate' => optional($voucher->invoice_date)->format('d/m/Y'),
            'transType' => 1,
            'fromGstin' => $fromGstin,
            'fromTrdName' => $this->text($company->name ?? '', 100),
            'fromAddr1' => $fromAddr1,
            'fromAddr2' => $fromAddr2,
            'fromPlace' => $fromPlace,
            'fromPincode' => (int) $fromPincode,
            'fromStateCode' => $fromState,
            'actualFromStateCode' => $actualFromState,
            'toGstin' => $toGstin !== '' ? $toGstin : 'URP',
            'toTrdName' => $toName,
            'toAddr1' => $toAddr1,
            'toAddr2' => $toAddr2,
            'toPlace' => $toPlace,
            'toPincode' => (int) $toPincode,
            'toStateCode' => $toState,
            'actualToStateCode' => $customerState ?: $toState,
            'totalValue' => $taxable,
            'cgstValue' => round((float) $voucher->cgst_amount, 2),
            'sgstValue' => round((float) $voucher->sgst_amount, 2),
            'igstValue' => round((float) $voucher->igst_amount, 2),
            'cessValue' => round((float) $voucher->cess_amount, 2),
            'TotNonAdvolVal' => 0,
            'OthValue' => $other,
            'totInvValue' => $total,
            'transMode' => $partAOnly ? '' : $mode,
            'transDistance' => $distance,
            'transporterName' => $this->text((string) $voucher->carrier_name, 100),
            'transporterId' => $transporterId,
            'transDocNo' => $mode === 1 && $transDocNo === '' ? '' : $transDocNo,
            'transDocDate' => $transDocDate && $transDocNo !== '' ? $transDocDate->format('d/m/Y') : '',
            'vehicleNo' => $mode === 1 ? $vehicle : '',
            'vehicleType' => $mode === 1 && ! $partAOnly ? 'R' : '',
            'mainHsnCode' => (int) ($main['hsnCode'] ?? 0),
            'itemList' => $items,
        ];

        return [
            'ready' => $errors === [],
            'errors' => array_values(array_unique($errors)),
            'warnings' => $warnings,
            'payload' => $errors === [] ? ['version' => self::VERSION, 'billLists' => [$bill]] : null,
            'filename' => 'eway-bill-' . preg_replace('/[^A-Za-z0-9-]+/', '-', $docNo) . '.json',
        ];
    }

    private function validGstin(string $gstin): bool
    {
        return (bool) preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $gstin);
    }

    /** The saved PIN code, else a 6-digit PIN written in the address. */
    private function pincode($saved, string $address): ?string
    {
        $saved = preg_replace('/\D/', '', (string) $saved);
        if (preg_match('/^[1-9][0-9]{5}$/', $saved)) {
            return $saved;
        }

        return preg_match_all('/(?<!\d)([1-9][0-9]{2})\s?([0-9]{3})(?!\d)/', $address, $found) ? end($found[1]) . end($found[2]) : null;
    }

    /** GST state code (states.lgd_code) of a state, by id or name. */
    private function stateCode($stateId, ?string $name = null): int
    {
        $query = DB::table('states');
        if ($stateId) {
            return (int) $query->where('id', $stateId)->value('lgd_code');
        }

        return $name ? (int) $query->where('name', $name)->value('lgd_code') : 0;
    }

    private function unit($unit): string
    {
        $code = strtoupper(trim((string) ($unit->code ?? '')));
        $name = strtoupper(trim((string) ($unit->name ?? '')));
        foreach ([$code, $name] as $value) {
            if (in_array($value, self::UQC, true)) {
                return $value;
            }
            if (isset(self::UNIT_ALIASES[$value])) {
                return self::UNIT_ALIASES[$value];
            }
        }

        return $code === '' && $name === '' ? 'NOS' : 'OTH';
    }

    /** One line of text the portal accepts: no line breaks or unusual symbols, cut to its length. */
    private function text(?string $value, int $max): string
    {
        $value = preg_replace('/[^\p{L}\p{N} ,.\/#&()\'\-]+/u', ' ', (string) $value);

        return mb_substr(trim(preg_replace('/\s+/', ' ', $value)), 0, $max);
    }

    /** An address split over the portal's two 120-character lines, at a comma or space where possible. */
    private function addressLines(string $address): array
    {
        $address = $this->text($address, 240);
        if (mb_strlen($address) <= 120) {
            return [$address, ''];
        }
        $cut = 120;
        foreach ([', ', ' '] as $mark) {
            $at = mb_strrpos(mb_substr($address, 0, 120), $mark);
            if ($at !== false && $at > 40) {
                $cut = $at + mb_strlen($mark);
                break;
            }
        }

        return [trim(mb_substr($address, 0, $cut), ' ,'), $this->text(mb_substr($address, $cut), 120)];
    }
}
