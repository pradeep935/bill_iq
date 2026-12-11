<?php

namespace Tests\Unit;

use App\Services\SalesCalculationService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class OfflineSaleCalculationTest extends TestCase
{
    public function test_browser_totals_match_laravel_at_line_and_voucher_level(): void
    {
        $cases = [];
        foreach (['intrastate', 'interstate', 'exempt', 'nil_rated'] as $tax) {
            foreach (['retail_invoice', 'tax_invoice', 'bill_of_supply'] as $invoice) {
                foreach ([null, 'amount', 'percentage'] as $discount) {
                    $cases[] = [
                        'tax_type' => $tax, 'invoice_type' => $invoice,
                        'voucher_discount_type' => $discount, 'voucher_discount_value' => 10.17,
                        'shipping_amount' => 1.005, 'other_charges' => 0.495,
                        'payments' => $tax === 'nil_rated' ? [] : [['amount' => $tax === 'exempt' ? 10 : 200]],
                        'items' => [
                            ['quantity' => 1.005, 'selling_rate' => 100.5, 'tax_inclusive' => true, 'gst_rate' => 18, 'cess_rate' => 1.5,
                                'discount_type' => 'amount', 'discount_value' => 11.005],
                            ['quantity' => 0.25, 'selling_rate' => 88.75, 'tax_inclusive' => false, 'gst_rate' => 5, 'cess_rate' => 0,
                                'discount_type' => 'percentage', 'discount_value' => 18.2],
                            ['quantity' => 1, 'selling_rate' => 0.1, 'tax_inclusive' => false, 'gst_rate' => 5, 'cess_rate' => 0],
                        ],
                    ];
                }
            }
        }
        // Fixed packs (count x pack price) and loose weights whose halves fall between two paise.
        foreach (range(1, 300) as $i) {
            $factor = [0.1, 0.15, 0.25, 0.3, 0.45, 0.75, 1.5, 3][$i % 8];
            $count = 1 + $i % 29;
            $price = 10 + ($i * 37) % 990;
            $cases[] = [
                'tax_type' => 'intrastate', 'invoice_type' => 'retail_invoice', 'payments' => [],
                'items' => [
                    ['quantity' => round($count * $factor, 3), 'selling_rate' => round($price / $factor, 2), 'gst_rate' => [0, 5, 18][$i % 3],
                        'tax_inclusive' => (bool) ($i % 2), 'pack_snapshot' => ['factor' => $factor, 'count' => $count, 'price' => $price]],
                    ['quantity' => 1 + $i / 1000, 'selling_rate' => 45, 'gst_rate' => 5, 'tax_inclusive' => (bool) ($i % 3)],
                ],
            ];
        }
        $process = new Process(['node', '--input-type=module', '-e', <<<'JS'
            import { readFileSync } from 'node:fs';
            import { calculateOfflineSale } from './resources/js/Support/offlineSaleCalculation.js';
            const cases = JSON.parse(readFileSync(0, 'utf8'));
            process.stdout.write(JSON.stringify(cases.map(calculateOfflineSale)));
            JS], dirname(__DIR__, 2), input: json_encode($cases, JSON_THROW_ON_ERROR));
        $process->mustRun();
        $actual = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $calculator = new SalesCalculationService;
        $fields = array_fill_keys([
            'subtotal', 'item_discount_amount', 'voucher_discount_amount', 'taxable_amount', 'cgst_amount', 'sgst_amount',
            'igst_amount', 'cess_amount', 'round_off', 'grand_total', 'paid_amount', 'balance_amount', 'change_returned', 'payment_status',
        ], true);
        $lineFields = $fields + array_fill_keys(['gross_amount', 'discount_amount', 'line_total', 'gst_rate', 'cess_rate'], true);
        foreach ($cases as $index => $data) {
            $expected = $calculator->calculateVoucherTotals($data);
            $this->assertEquals(array_intersect_key($expected, $fields), array_intersect_key($actual[$index], $fields), "Voucher $index");
            foreach ($expected['items'] as $line => $item) {
                $this->assertEquals(array_intersect_key($item, $lineFields), array_intersect_key($actual[$index]['items'][$line], $lineFields), "Voucher $index line $line");
            }
        }
    }
}
