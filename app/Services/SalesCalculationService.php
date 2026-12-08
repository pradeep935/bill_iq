<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class SalesCalculationService
{
    public function calculateLineSubtotal(array $item): float
    {
        if (!empty($item['pack_snapshot'])) {
            return $this->money((float) $item['pack_snapshot']['count'] * (float) $item['pack_snapshot']['price']);
        }

        return $this->money((float) ($item['quantity'] ?? 0) * (float) ($item['selling_rate'] ?? 0));
    }

    public function calculateLineDiscount(float $amount, ?string $type, float $value): float
    {
        if ($value <= 0) {
            return 0.0;
        }

        // No type means a rupee discount: the billing screens show it that way.

        if ($type === 'percentage') {
            return $this->money($amount * min($value, 100) / 100);
        }

        return $this->money(min($amount, $value));
    }

    public function calculateInclusiveTax(float $amount, float $rate): array
    {
        if ($rate <= 0) {
            return ['taxable_amount' => $this->money($amount), 'tax_amount' => 0.0];
        }

        $taxable = $this->money($amount * 100 / (100 + $rate));

        return ['taxable_amount' => $taxable, 'tax_amount' => $this->money($amount - $taxable)];
    }

    public function calculateExclusiveTax(float $amount, float $rate): float
    {
        return $this->money($amount * $rate / 100);
    }

    public function calculateLineTax(array $item, string $taxType, string $invoiceType = 'tax_invoice'): array
    {
        $gross = $this->calculateLineSubtotal($item);
        $discount = $this->calculateLineDiscount($gross, $item['discount_type'] ?? null, (float) ($item['discount_value'] ?? 0));
        $afterDiscount = max(0, $gross - $discount);
        $taxInclusive = (bool) ($item['tax_inclusive'] ?? false);
        $taxSuppressed = in_array($taxType, ['exempt', 'nil_rated'], true) || $invoiceType === 'bill_of_supply';

        if (!$taxSuppressed && (!array_key_exists('gst_rate', $item) || $item['gst_rate'] === null || $item['gst_rate'] === '')) {
            throw ValidationException::withMessages(['gst_rate' => 'GST rate must be resolved or manually confirmed before billing.']);
        }

        $gstRate = $taxSuppressed ? 0 : (float) $item['gst_rate'];
        $cessRate = $taxSuppressed ? 0 : (float) ($item['cess_rate'] ?? 0);
        $combinedRate = $gstRate + $cessRate;
        $inclusive = $taxInclusive ? $this->calculateInclusiveTax($afterDiscount, $combinedRate) : null;
        $taxable = $inclusive ? $inclusive['taxable_amount'] : $afterDiscount;
        $tax = $inclusive ? $inclusive['tax_amount'] : $this->calculateExclusiveTax($taxable, $combinedRate);
        $gstAmount = $combinedRate > 0 ? $this->money($tax * ($gstRate / $combinedRate)) : 0;
        $cessAmount = $this->money($tax - $gstAmount);

        return [
            'gross_amount' => $gross,
            'discount_amount' => $discount,
            'taxable_amount' => $this->money($taxable),
            'gst_rate' => $gstRate,
            'cgst_rate' => $taxType === 'intrastate' ? $this->money($gstRate / 2) : 0,
            'sgst_rate' => $taxType === 'intrastate' ? $this->money($gstRate / 2) : 0,
            'igst_rate' => $taxType === 'interstate' ? $gstRate : 0,
            'cgst_amount' => $taxType === 'intrastate' ? $this->money($gstAmount / 2) : 0,
            // SGST takes what CGST left, so the two halves always add up to the line's GST to the paisa.
            'sgst_amount' => $taxType === 'intrastate' ? $this->money($gstAmount - $this->money($gstAmount / 2)) : 0,
            'igst_amount' => $taxType === 'interstate' ? $gstAmount : 0,
            'cess_rate' => $cessRate,
            'cess_amount' => $cessAmount,
            'line_total' => $this->money($taxable + ($taxType === 'intrastate' ? $gstAmount : 0) + ($taxType === 'interstate' ? $gstAmount : 0) + $cessAmount),
        ];
    }

    public function calculateVoucherDiscount(float $taxable, ?string $type, float $value): float
    {
        return $this->calculateLineDiscount($taxable, $type, $value);
    }

    public function calculateVoucherTotals(array $data): array
    {
        $items = [];
        $subtotal = $itemDiscount = $taxable = $cgst = $sgst = $igst = $cess = 0.0;

        foreach ($data['items'] as $item) {
            $line = $this->calculateLineTax($item, $data['tax_type'], $data['invoice_type']);
            $subtotal += $line['gross_amount'];
            $itemDiscount += $line['discount_amount'];
            $taxable += $line['taxable_amount'];
            $cgst += $line['cgst_amount'];
            $sgst += $line['sgst_amount'];
            $igst += $line['igst_amount'];
            $cess += $line['cess_amount'];
            $items[] = array_merge($item, $line);
        }

        $voucherDiscount = $this->calculateVoucherDiscount($taxable, $data['voucher_discount_type'] ?? null, (float) ($data['voucher_discount_value'] ?? 0));
        $taxableAfterDiscount = max(0, $this->money($taxable - $voucherDiscount));
        $taxRatio = $taxable > 0 ? $taxableAfterDiscount / $taxable : 1;
        $cgst = $this->money($cgst * $taxRatio);
        $sgst = $this->money($sgst * $taxRatio);
        $igst = $this->money($igst * $taxRatio);
        $cess = $this->money($cess * $taxRatio);
        $beforeRound = $this->money($taxableAfterDiscount + $cgst + $sgst + $igst + $cess + (float) ($data['shipping_amount'] ?? 0) + (float) ($data['other_charges'] ?? 0));
        $roundOff = $this->calculateRoundOff($beforeRound);
        $grand = $this->money($beforeRound + $roundOff);
        $paid = collect($data['payments'] ?? [])->sum(fn ($payment) => (float) ($payment['amount'] ?? 0));
        $change = $this->calculateChangeReturned($grand, $paid);
        $paidForInvoice = min($paid, $grand);

        return [
            'items' => $items,
            'subtotal' => $this->money($subtotal),
            'item_discount_amount' => $this->money($itemDiscount),
            'voucher_discount_amount' => $this->money($voucherDiscount),
            'taxable_amount' => $taxableAfterDiscount,
            'cgst_amount' => $this->money($cgst),
            'sgst_amount' => $this->money($sgst),
            'igst_amount' => $this->money($igst),
            'cess_amount' => $this->money($cess),
            'round_off' => $roundOff,
            'grand_total' => $grand,
            'paid_amount' => $paidForInvoice,
            'balance_amount' => $this->money(max(0, $grand - $paid)),
            'change_returned' => $change,
            'payment_status' => $this->paymentStatus($grand, $paid),
        ];
    }

    public function determineTaxType(?int $businessStateId, ?int $placeOfSupplyStateId): string
    {
        if (!$businessStateId || !$placeOfSupplyStateId) {
            return 'intrastate';
        }

        return (int) $businessStateId === (int) $placeOfSupplyStateId ? 'intrastate' : 'interstate';
    }

    public function calculateRoundOff(float $amount): float
    {
        return $this->money(round($amount) - $amount);
    }

    public function validateSaleTotals(array $totals): void
    {
        if ((float) $totals['grand_total'] < 0) {
            throw ValidationException::withMessages(['grand_total' => 'Invoice total cannot be negative.']);
        }
    }

    public function calculateChangeReturned(float $grandTotal, float $paidAmount): float
    {
        return $this->money(max(0, $paidAmount - $grandTotal));
    }

    private function paymentStatus(float $grandTotal, float $paidAmount): string
    {
        if ($paidAmount <= 0) {
            return 'unpaid';
        }

        return $paidAmount >= $grandTotal ? 'paid' : 'partial';
    }

    // Money to 2 decimals. Settling float noise first makes 56.475 (1.255 x 45) round up on every PHP version,
    // the same as resources/js/Support/saleTotals.js does on the billing screens.
    private function money(float $value): float
    {
        return round(round($value, 6), 2);
    }
}
