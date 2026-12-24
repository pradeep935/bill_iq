<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every purchase and sale of one product, with the party, rate and amount, newest first.
 */
class ProductHistoryService
{
    private const LIMIT = 1000;

    /**
     * @param array{from?: ?string, to?: ?string, purchases?: bool, sales?: bool, stock?: bool} $options
     */
    public function history(int $businessId, int $productId, array $options = []): array
    {
        $from = $options['from'] ?? null;
        $to = $options['to'] ?? null;
        $rows = collect();

        if ($options['purchases'] ?? true) {
            $rows = $rows->concat($this->purchases($businessId, $productId, $from, $to))
                ->concat($this->purchaseReturns($businessId, $productId, $from, $to));
        }
        if ($options['sales'] ?? true) {
            $rows = $rows->concat($this->sales($businessId, $productId, $from, $to))
                ->concat($this->salesReturns($businessId, $productId, $from, $to));
        }

        if ($options['stock'] ?? true) {
            $rows = $rows->concat($this->otherMovements($businessId, $productId, $from, $to));
        }

        $rows = $rows->sortByDesc(fn ($row) => $row['date'] . sprintf('%012d', $row['sort']))->values();
        $sum = fn (string $type, string $field) => round((float) $rows->where('type', $type)->sum($field), 3);

        return [
            'rows' => $rows->take(self::LIMIT)->map(fn ($row) => collect($row)->except('sort')->all())->values(),
            'truncated' => $rows->count() > self::LIMIT,
            'totals' => [
                'purchased_quantity' => $sum('purchase', 'quantity'),
                'purchased_amount' => round($sum('purchase', 'amount'), 2),
                'purchase_returned_quantity' => $sum('purchase_return', 'quantity'),
                'sold_quantity' => $sum('sale', 'quantity'),
                'sold_amount' => round($sum('sale', 'amount'), 2),
                'sales_returned_quantity' => $sum('sales_return', 'quantity'),
                'other_in_quantity' => round((float) $rows->where('type', 'stock')->where('direction', 'in')->sum('quantity'), 3),
                'other_out_quantity' => round((float) $rows->where('type', 'stock')->where('direction', 'out')->sum('quantity'), 3),
                'last_purchase' => $rows->firstWhere('type', 'purchase'),
                'last_sale' => $rows->firstWhere('type', 'sale'),
            ],
            'shows' => ['purchases' => (bool) ($options['purchases'] ?? true), 'sales' => (bool) ($options['sales'] ?? true), 'stock' => (bool) ($options['stock'] ?? true)],
        ];
    }

    private function dated($query, string $column, ?string $from, ?string $to)
    {
        return $query->when($from, fn ($q) => $q->whereDate($column, '>=', $from))->when($to, fn ($q) => $q->whereDate($column, '<=', $to));
    }

    private function purchases(int $businessId, int $productId, ?string $from, ?string $to): array
    {
        $query = DB::table('purchase_items as i')
            ->join('purchase_vouchers as v', 'v.id', '=', 'i.purchase_voucher_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'v.supplier_id')
            ->where('v.business_id', $businessId)->where('i.product_id', $productId)
            ->whereIn('v.status', ['approved', 'confirmed'])
            ->select('v.id', 'v.purchase_date as date', 'v.voucher_number', 'v.supplier_invoice_number', 's.supplier_name as party',
                'i.quantity', 'i.free_quantity', 'i.purchase_rate as rate', 'i.line_total as amount', 'i.id as line_id');

        return $this->dated($query, 'v.purchase_date', $from, $to)->orderByDesc('v.purchase_date')->limit(self::LIMIT)->get()
            ->map(fn ($r) => $this->row('purchase', 'Purchase', $r, $r->voucher_number . ($r->supplier_invoice_number ? ' (Bill ' . $r->supplier_invoice_number . ')' : ''), 'purchase', $r->id))
            ->all();
    }

    private function sales(int $businessId, int $productId, ?string $from, ?string $to): array
    {
        $query = DB::table('sales_items as i')
            ->join('sales_vouchers as v', 'v.id', '=', 'i.sales_voucher_id')
            ->leftJoin('customers as c', 'c.id', '=', 'v.customer_id')
            ->where('v.business_id', $businessId)->where('i.product_id', $productId)
            ->whereIn('v.status', ['approved', 'confirmed'])
            ->select('v.id', 'v.invoice_date as date', 'v.invoice_number', DB::raw("COALESCE(NULLIF(v.customer_name_snapshot, ''), c.customer_name) as party"),
                'i.quantity', 'i.free_quantity', 'i.selling_rate as rate', 'i.line_total as amount', 'i.id as line_id');

        return $this->dated($query, 'v.invoice_date', $from, $to)->orderByDesc('v.invoice_date')->limit(self::LIMIT)->get()
            ->map(fn ($r) => $this->row('sale', 'Sale', $r, $r->invoice_number, 'sale', $r->id, $r->party ?: 'Walk-in Customer'))
            ->all();
    }

    private function salesReturns(int $businessId, int $productId, ?string $from, ?string $to): array
    {
        if (!Schema::hasTable('sales_return_items')) {
            return [];
        }
        $query = DB::table('sales_return_items as i')
            ->join('sales_return_vouchers as v', 'v.id', '=', 'i.sales_return_voucher_id')
            ->leftJoin('customers as c', 'c.id', '=', 'v.customer_id')
            ->where('v.business_id', $businessId)->where('i.product_id', $productId)
            ->whereIn('v.status', ['approved', 'confirmed'])->where('i.quantity', '>', 0)
            ->select('v.id', 'v.return_date as date', DB::raw("COALESCE(NULLIF(v.credit_note_number, ''), v.voucher_number) as number"), 'c.customer_name as party',
                'i.quantity', DB::raw('0 as free_quantity'), 'i.selling_rate as rate', 'i.line_total as amount', 'i.id as line_id');

        return $this->dated($query, 'v.return_date', $from, $to)->orderByDesc('v.return_date')->limit(self::LIMIT)->get()
            ->map(fn ($r) => $this->row('sales_return', 'Sales Return', $r, $r->number, 'sales_return', $r->id))
            ->all();
    }

    private function purchaseReturns(int $businessId, int $productId, ?string $from, ?string $to): array
    {
        if (!Schema::hasTable('purchase_return_items')) {
            return [];
        }
        $query = DB::table('purchase_return_items as i')
            ->join('purchase_return_vouchers as v', 'v.id', '=', 'i.purchase_return_voucher_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'v.supplier_id')
            ->where('v.business_id', $businessId)->where('i.product_id', $productId)
            ->whereIn('v.status', ['approved', 'confirmed'])
            ->select('v.id', 'v.return_date as date', 'v.voucher_number', 's.supplier_name as party',
                'i.quantity', DB::raw('0 as free_quantity'), 'i.purchase_rate as rate', 'i.line_total as amount', 'i.id as line_id');

        return $this->dated($query, 'v.return_date', $from, $to)->orderByDesc('v.return_date')->limit(self::LIMIT)->get()
            ->map(fn ($r) => $this->row('purchase_return', 'Purchase Return', $r, $r->voucher_number, 'purchase_return', $r->id))
            ->all();
    }

    /** Ledger movements that are not a purchase, sale or return bill: opening stock, adjustments, damage, counts, production, unbilled challans. */
    private function otherMovements(int $businessId, int $productId, ?string $from, ?string $to): array
    {
        $labels = [
            'opening_stock' => 'Opening Stock', 'opening_stock_reversal' => 'Opening Stock Reversed',
            'stock_adjustment_in' => 'Stock Adjustment', 'stock_adjustment_out' => 'Stock Adjustment',
            'damaged_stock' => 'Damaged', 'expired_stock' => 'Expired',
            'physical_count_gain' => 'Physical Count', 'physical_count_shortage' => 'Physical Count',
            'manufacturing_consumption' => 'Used in Production', 'manufacturing_output' => 'Produced',
            'delivery_challan' => 'Delivery Challan (not billed)', 'delivery_challan_reversal' => 'Delivery Challan Returned',
        ];
        $query = DB::table('stock_ledgers')->where('business_id', $businessId)->where('product_id', $productId)
            ->whereIn('transaction_type', array_keys($labels))
            ->select('id', 'transaction_date', 'created_at', 'transaction_type', 'reference_type', 'reference_id', 'quantity_in', 'quantity_out', 'unit_cost', 'remarks');
        $query->when($from, fn ($q) => $q->whereRaw('DATE(COALESCE(transaction_date, created_at)) >= ?', [$from]))
            ->when($to, fn ($q) => $q->whereRaw('DATE(COALESCE(transaction_date, created_at)) <= ?', [$to]));
        $lines = $query->orderByDesc('id')->limit(self::LIMIT)->get();

        // Document numbers for the movements, one query per kind of document.
        $numbers = [];
        $tables = [
            'App\\Models\\StockAdjustmentVoucher' => ['stock_adjustment_vouchers', 'voucher_number'],
            'App\\Models\\OpeningStockVoucher' => ['opening_stock_vouchers', 'voucher_number'],
            'App\\Models\\ProductionOrder' => ['production_orders', 'order_number'],
            'App\\Models\\StockCountSession' => ['stock_count_sessions', 'session_number'],
            'App\\Models\\DeliveryChallan' => ['delivery_challans', 'challan_number'],
        ];
        foreach ($tables as $class => [$table, $column]) {
            $ids = $lines->where('reference_type', $class)->pluck('reference_id')->filter()->unique()->values();
            if ($ids->isNotEmpty() && Schema::hasTable($table)) {
                $numbers[$class] = DB::table($table)->whereIn('id', $ids)->pluck($column, 'id')->all();
            }
        }
        // A billed challan's goods already show on its invoice, so only unbilled challans are listed.
        $challans = collect();
        $challanIds = $lines->where('reference_type', 'App\\Models\\DeliveryChallan')->pluck('reference_id')->filter()->unique();
        if ($challanIds->isNotEmpty() && Schema::hasTable('delivery_challans')) {
            $challans = DB::table('delivery_challans as d')->leftJoin('customers as c', 'c.id', '=', 'd.customer_id')
                ->whereIn('d.id', $challanIds)->get(['d.id', 'd.billed_voucher_id', 'c.customer_name'])->keyBy('id');
        }

        return $lines->filter(function ($line) use ($challans) {
            return $line->reference_type !== 'App\\Models\\DeliveryChallan' || empty(optional($challans->get($line->reference_id))->billed_voucher_id);
        })->map(function ($line) use ($labels, $numbers, $challans) {
            $in = (float) $line->quantity_in > 0;
            $qty = $in ? (float) $line->quantity_in : (float) $line->quantity_out;
            $number = $numbers[$line->reference_type][$line->reference_id] ?? null;
            $party = $line->reference_type === 'App\\Models\\DeliveryChallan' ? optional($challans->get($line->reference_id))->customer_name : null;

            return [
                'type' => 'stock',
                'type_label' => $labels[$line->transaction_type] ?? ucwords(str_replace('_', ' ', $line->transaction_type)),
                'direction' => $in ? 'in' : 'out',
                'date' => substr((string) ($line->transaction_date ?: $line->created_at), 0, 10),
                'document' => trim(($number ?: '') . ($line->remarks ? ($number ? ' · ' : '') . $line->remarks : '')) ?: '-',
                'document_id' => (int) $line->reference_id,
                'document_kind' => 'stock',
                'party' => $party ?: '-',
                'quantity' => round($qty, 3),
                'free_quantity' => 0.0,
                'rate' => round((float) $line->unit_cost, 2),
                'amount' => round($qty * (float) $line->unit_cost, 2),
                'sort' => (int) $line->id,
            ];
        })->values()->all();
    }

    private function row(string $type, string $label, object $r, ?string $document, string $kind, int $id, ?string $party = null): array
    {
        return [
            'type' => $type,
            'direction' => in_array($type, ['purchase', 'sales_return'], true) ? 'in' : 'out',
            'type_label' => $label,
            'date' => substr((string) $r->date, 0, 10),
            'document' => $document ?: '-',
            'document_id' => $id,
            'document_kind' => $kind,
            'party' => $party ?? ($r->party ?: '-'),
            'quantity' => round((float) $r->quantity, 3),
            'free_quantity' => round((float) ($r->free_quantity ?? 0), 3),
            'rate' => round((float) $r->rate, 2),
            'amount' => round((float) $r->amount, 2),
            'sort' => (int) $r->line_id,
        ];
    }
}
