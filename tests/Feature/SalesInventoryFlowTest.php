<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesReturnVoucher;
use App\Models\SalesVoucher;
use App\Models\StockLedger;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\GstReturnService;
use App\Services\InventoryControlService;
use App\Services\OrderManagementService;
use App\Services\SalesReturnService;
use App\Services\SalesService;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class SalesInventoryFlowTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    protected function beforeRefreshingDatabase(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        }
    }

    public function test_reservation_uses_available_to_sell_without_stock_ledger_movement(): void
    {
        [$businessId, $user, $product, $branch, $warehouse, $customer] = $this->fixture();
        $this->loginBusiness($user, $businessId);
        $this->openingStock($businessId, $branch, $warehouse, $product->id, 100);
        $this->order($businessId, $branch, $warehouse, $customer, $product->id, 90);

        $order = $this->order($businessId, $branch, $warehouse, $customer, $product->id, 20);
        app(OrderManagementService::class)->approveSalesOrder($order->id);

        $this->assertSame(10.0, (float) StockReservation::query()->where('reference_id', $order->id)->value('reserved_quantity'));
        $this->assertSame(100.0, app(StockService::class)->getCurrentStock(['business_id' => $businessId, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'product_id' => $product->id]));
        $this->assertSame(0, StockLedger::query()->where('transaction_type', 'stock_reservation')->count());
    }

    public function test_sale_consumes_customer_reservation_and_only_sale_reduces_stock(): void
    {
        [$businessId, $user, $product, $branch, $warehouse, $customer] = $this->fixture();
        $this->loginBusiness($user, $businessId);
        $this->openingStock($businessId, $branch, $warehouse, $product->id, 100);
        $this->order($businessId, $branch, $warehouse, $customer, $product->id, 20);

        $sale = $this->sale($businessId, $branch, $warehouse, $customer, $product->id, 15);
        app(SalesService::class)->post($sale);

        $this->assertSame(85.0, app(StockService::class)->getCurrentStock(['business_id' => $businessId, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'product_id' => $product->id]));
        $this->assertSame(15.0, (float) StockReservation::query()->value('fulfilled_quantity'));
        $this->assertSame(1, StockLedger::query()->where('reference_type', SalesVoucher::class)->where('reference_id', $sale->id)->where('transaction_type', 'sale')->count());
    }

    public function test_duplicate_sales_return_approval_posts_stock_once(): void
    {
        [$businessId, $user, $product, $branch, $warehouse, $customer] = $this->fixture();
        $this->loginBusiness($user, $businessId);
        $sale = $this->sale($businessId, $branch, $warehouse, $customer, $product->id, 5, 'approved');
        $return = $this->salesReturn($businessId, $branch, $warehouse, $customer, $sale);

        app(SalesReturnService::class)->post($return);
        app(SalesReturnService::class)->post($return->fresh());

        $this->assertSame(1, StockLedger::query()->where('reference_type', SalesReturnVoucher::class)->where('reference_id', $return->id)->where('transaction_type', 'sales_return')->count());
    }

    public function test_sales_return_uses_original_invoice_values_and_blocks_over_return(): void
    {
        [$businessId, $user, $product, $branch, $warehouse, $customer] = $this->fixture();
        $this->loginBusiness($user, $businessId);
        $sale = $this->taxedSale($businessId, $branch, $warehouse, $customer, $product->id, 10, 100, 100, 900, 45, 45);

        $first = app(SalesReturnService::class)->create($this->returnPayload($sale, 4));

        $this->assertSame(396.0, (float) $first->grand_total);
        $this->assertSame(360.0, (float) $first->taxable_amount);
        $this->assertSame(40.0, (float) $first->discount_amount);
        $this->assertSame(18.0, (float) $first->cgst_amount);
        $this->assertSame(18.0, (float) $first->sgst_amount);

        app(SalesReturnService::class)->post($first);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(SalesReturnService::class)->create($this->returnPayload($sale, 7));
    }

    public function test_sales_return_rejects_decimal_quantity_for_whole_unit(): void
    {
        [$businessId, $user, $product, $branch, $warehouse, $customer] = $this->fixture();
        $unit = DB::table('units')->insertGetId(['code' => 'BTL', 'name' => 'Bottle', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $product->update(['unit_id' => $unit]);
        $this->loginBusiness($user, $businessId);
        $sale = $this->sale($businessId, $branch, $warehouse, $customer, $product->id, 10, 'approved');
        $sale->items()->update(['unit_id' => $unit]);
        $sale = $sale->fresh(['items.product']);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(SalesReturnService::class)->create($this->returnPayload($sale, 4.5));
    }

    public function test_invoice_adjustment_reduces_original_invoice_balance(): void
    {
        [$businessId, $user, $product, $branch, $warehouse, $customer] = $this->fixture();
        $this->loginBusiness($user, $businessId);
        $sale = $this->sale($businessId, $branch, $warehouse, $customer, $product->id, 10, 'approved');
        $sale->update(['grand_total' => 100, 'paid_amount' => 50, 'balance_amount' => 50, 'payment_status' => 'partial']);

        $return = app(SalesReturnService::class)->create(array_merge($this->returnPayload($sale->fresh(['items.product']), 3), [
            'settlement_type' => 'invoice_adjustment',
        ]));

        app(SalesReturnService::class)->post($return);

        $sale->refresh();
        $this->assertSame(20.0, (float) $sale->balance_amount);
        $this->assertSame('partial', $sale->payment_status);
    }

    /** Invoice ₹360, received ₹200, outstanding ₹160 — same shape as INV-2026-00025. */
    protected function partlyPaidInvoice(): array
    {
        [$businessId, $user, $product, $branch, $warehouse, $customer] = $this->fixture();
        $this->loginBusiness($user, $businessId);
        $sale = $this->sale($businessId, $branch, $warehouse, $customer, $product->id, 36, 'approved');
        $sale->update(['paid_amount' => 200, 'balance_amount' => 160, 'payment_status' => 'partial']);

        return [$businessId, $customer, $sale->fresh(['items.product'])];
    }

    protected function postReturn(SalesVoucher $sale, float $quantity, string $settlement = 'invoice_adjustment', bool $post = true): SalesReturnVoucher
    {
        $return = app(SalesReturnService::class)->create(array_merge($this->returnPayload($sale, $quantity), ['settlement_type' => $settlement]));

        return $post ? app(SalesReturnService::class)->post($return) : $return;
    }

    protected function outstandingRow(int $customer, SalesVoucher $sale): array
    {
        return app(\App\Services\AccountingService::class)->customerOutstanding($customer)->firstWhere('invoice_id', $sale->id);
    }

    public function test_credit_note_larger_than_outstanding_closes_invoice_and_keeps_excess_as_customer_credit(): void
    {
        [$businessId, $customer, $sale] = $this->partlyPaidInvoice();
        $return = $this->postReturn($sale, 36);

        $this->assertSame(160.0, (float) $return->adjustment_amount);
        $this->assertSame(200.0, (float) $return->balance_amount, 'Excess ₹200 stays as customer credit.');
        $row = $this->outstandingRow($customer, $sale);
        $this->assertSame(0.0, (float) $row['outstanding_amount']);
        $this->assertSame(200.0, (float) $row['received_amount'], 'Credit note is not treated as a cash receipt.');
        $this->assertSame(160.0, (float) $row['credit_note_amount']);
        $this->assertSame(0.0, (float) $sale->fresh()->balance_amount);

        $cash = \App\Models\Account::create(['business_id' => $businessId, 'account_code' => 'CASH', 'account_name' => 'Cash', 'name' => 'Cash', 'account_type' => 'cash', 'status' => 'active']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(\App\Services\AccountingService::class)->createReceipt(['customer_id' => $customer, 'receipt_date' => now()->toDateString(), 'receipt_mode' => 'cash', 'cash_bank_account_id' => $cash->id, 'amount' => 1, 'status' => 'approved', 'allocations' => [['reference_type' => SalesVoucher::class, 'reference_id' => $sale->id, 'allocated_amount' => 1]]]);
    }

    public function test_credit_note_smaller_than_outstanding_leaves_remaining_outstanding_and_receipt_keeps_it(): void
    {
        [$businessId, $customer, $sale] = $this->partlyPaidInvoice();
        $this->postReturn($sale, 6);

        $row = $this->outstandingRow($customer, $sale);
        $this->assertSame(100.0, (float) $row['outstanding_amount']);
        $this->assertSame(60.0, (float) $row['credit_note_amount']);
        $this->assertSame(200.0, (float) $row['received_amount']);

        // Settling the remaining ₹100 must close the invoice without re-opening the credit note amount.
        $cash = \App\Models\Account::create(['business_id' => $businessId, 'account_code' => 'CASH', 'account_name' => 'Cash', 'name' => 'Cash', 'account_type' => 'cash', 'status' => 'active']);
        app(\App\Services\AccountingService::class)->createReceipt(['customer_id' => $customer, 'receipt_date' => now()->toDateString(), 'receipt_mode' => 'cash', 'cash_bank_account_id' => $cash->id, 'amount' => 100, 'status' => 'approved', 'allocations' => [['reference_type' => SalesVoucher::class, 'reference_id' => $sale->id, 'allocated_amount' => 100]]]);
        $sale->refresh();
        $this->assertSame(0.0, (float) $sale->balance_amount);
        $this->assertSame('paid', $sale->payment_status);
        $row = $this->outstandingRow($customer, $sale);
        $this->assertSame(0.0, (float) $row['outstanding_amount']);
        $this->assertSame(300.0, (float) $row['received_amount']);
    }

    public function test_reversing_a_return_also_reverses_its_accounting_entry(): void
    {
        [, , $sale] = $this->partlyPaidInvoice();
        $return = $this->postReturn($sale, 6);
        $journals = fn () => \App\Models\JournalVoucher::query()->where('reference_type', SalesReturnVoucher::class)->where('reference_id', $return->id);
        $this->assertSame(1, $journals()->count());

        app(SalesReturnService::class)->reverse($return, 'Entered by mistake');

        $this->assertSame('reversed', $journals()->first()->status);
        $this->assertNotNull($journals()->first()->reversed_by_id);
    }

    public function test_draft_customer_credit_and_reversed_returns_do_not_reduce_invoice_outstanding(): void
    {
        [, $customer, $sale] = $this->partlyPaidInvoice();

        $this->postReturn($sale, 5, 'invoice_adjustment', false);
        $this->assertSame(160.0, (float) $this->outstandingRow($customer, $sale)['outstanding_amount'], 'Draft return');

        $this->postReturn($sale->fresh(['items.product']), 2, 'customer_credit');
        $this->assertSame(160.0, (float) $this->outstandingRow($customer, $sale)['outstanding_amount'], 'Customer-credit settlement leaves the invoice open');

        $adjusted = $this->postReturn($sale->fresh(['items.product']), 10);
        $this->assertSame(60.0, (float) $this->outstandingRow($customer, $sale)['outstanding_amount']);
        app(SalesReturnService::class)->reverse($adjusted, 'Test reversal');
        $this->assertSame(160.0, (float) $this->outstandingRow($customer, $sale)['outstanding_amount'], 'Reversed return');
        $this->assertSame(0.0, (float) $this->outstandingRow($customer, $sale)['credit_note_amount']);
        $this->assertSame(160.0, (float) $sale->fresh()->balance_amount);
        $this->assertSame('partial', $sale->fresh()->payment_status);
    }

    public function test_fefo_sale_reconciles_all_batches_and_preserves_invoice_allocations(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-09-07'));
        [$businessId, $user, $product, $branch, $warehouse, $customer] = $this->fixture();
        $this->loginBusiness($user, $businessId);
        $product->update(['name' => 'Mustard Oil 1L', 'tracking_type' => 'batch_expiry', 'batch_required' => true]);
        $scope = ['business_id' => $businessId, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'product_id' => $product->id];
        $batches = [];
        foreach ([['MO-BATCH-001', '2026-12-31', 10], ['MO-BATCH-002', '2026-11-30', 5]] as [$number, $expiry, $quantity]) {
            $batch = \App\Models\ProductBatch::create(['business_id' => $businessId, 'product_id' => $product->id, 'batch_no' => $number, 'batch_number' => $number, 'expiry_date' => $expiry, 'status' => 'active', 'condition_status' => 'saleable']);
            app(StockService::class)->increaseStock(array_merge($scope, ['batch_id' => $batch->id, 'quantity' => $quantity, 'unit_cost' => 10, 'transaction_type' => 'opening_stock', 'reference_type' => Product::class, 'reference_id' => $product->id]));
            $batches[] = $batch;
        }
        $allocator = app(\App\Services\SalesBatchAllocator::class);
        $this->assertSame(15.0, (float) $allocator->eligible($scope)->sum('available_stock'));
        $this->assertSame(15.0, (float) app(SalesService::class)->searchProducts('Mustard Oil', $scope)->first()['available_stock']);
        $expected = [['batch_id' => $batches[1]->id, 'quantity' => 5.0], ['batch_id' => $batches[0]->id, 'quantity' => 2.0]];
        $this->assertSame($expected, $allocator->allocate($scope, 7));
        $sale = $this->sale($businessId, $branch, $warehouse, $customer, $product->id, 7);
        app(SalesService::class)->post($sale);
        app(SalesService::class)->post($sale);
        $movements = StockLedger::where('transaction_type', 'sale')->where('reference_id', $sale->id)->orderBy('id')->get();
        $this->assertCount(2, $movements);
        $this->assertEquals($expected, $sale->items()->first()->batch_allocations);
        $this->assertSame([5.0, 2.0], $movements->map(fn ($row) => (float) $row->quantity_out)->all());
        $this->assertSame(0.0, app(StockService::class)->getCurrentStock(array_merge($scope, ['batch_id' => $batches[1]->id])));
        $this->assertSame(8.0, app(StockService::class)->getAvailableToSell($scope));
        $this->assertSame(8.0, (float) app(SalesService::class)->searchProducts('Mustard Oil', $scope)->first()['available_stock']);
        $this->assertSame(8.0, (float) $allocator->eligible($scope)->sum('available_stock'));
        $this->assertSame($batches[0]->id, $allocator->eligible($scope)->first()['id']);

        $failedSale = $this->sale($businessId, $branch, $warehouse, $customer, $product->id, 9);
        try {
            app(SalesService::class)->post($failedSale);
            $this->fail('Insufficient stock must fail posting.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertSame('draft', $failedSale->fresh()->status);
            $this->assertSame(0, StockLedger::where('reference_type', SalesVoucher::class)->where('reference_id', $failedSale->id)->count());
        }
        $manual = $this->sale($businessId, $branch, $warehouse, $customer, $product->id, 1);
        $manual->items()->update(['batch_id' => $batches[1]->id]);
        try {
            app(SalesService::class)->post($manual);
            $this->fail('An explicit depleted batch must not switch batches.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertSame(8.0, app(StockService::class)->getAvailableToSell($scope));
        }
    }


    public function test_fixed_pack_invoice_returns_and_reversal_use_saved_base_quantities(): void
    {
        $this->addPackSnapshotToSqliteFixture();
        [$businessId, $user, $product, $branch, $warehouse, $customer] = $this->fixture();
        $this->loginBusiness($user, $businessId);
        $packs = [
            ['quantity' => 0.5, 'pack_price' => 215, 'pack_cost' => 199],
            ['quantity' => 1, 'pack_price' => 400, 'pack_cost' => 300],
        ];
        $product->update(['unit' => 'LTR', 'tax_inclusive' => true, 'sale_packs' => $packs]);
        $stock = app(StockService::class);
        $sales = app(SalesService::class);
        $scope = ['business_id' => $businessId, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'product_id' => $product->id];
        $otherBranch = DB::table('branches')->insertGetId(['business_id' => $businessId, 'name' => 'Other', 'code' => 'OTHER', 'status' => 'active']);
        $otherWarehouse = DB::table('warehouses')->insertGetId(['business_id' => $businessId, 'branch_id' => $otherBranch, 'name' => 'Other Store', 'code' => 'OTHER', 'status' => 'active']);
        $otherScope = array_replace($scope, ['branch_id' => $otherBranch, 'warehouse_id' => $otherWarehouse]);
        $this->openingStock($businessId, $branch, $warehouse, $product->id, 10);
        $this->openingStock($businessId, $otherBranch, $otherWarehouse, $product->id, 20);

        $payload = $this->fixedPackPayload($scope, $customer);
        $response = $this->postJson('/app/sales/invoices', $payload)->assertCreated()
            ->assertJsonPath('sale.items.0.pack_snapshot.factor', 0.5)
            ->assertJsonPath('sale.items.0.pack_snapshot.price', 215);
        $sale = SalesVoucher::query()->with('items')->findOrFail($response->json('sale.id'));
        $this->assertSame([0.5, 1.0], $sale->items->sortBy('id')->map(fn ($item) => (float) $item->quantity)->values()->all());
        $this->assertSame([215.0, 400.0], $sale->items->sortBy('id')->map(fn ($item) => (float) $item->line_total)->values()->all());
        $this->assertSame(585.71, (float) $sale->taxable_amount);
        $this->assertSame(8.5, $stock->getCurrentStock($scope));
        $this->assertSame(20.0, $stock->getCurrentStock($otherScope));
        $movements = StockLedger::where('transaction_type', 'sale')->where('reference_type', SalesVoucher::class)->where('reference_id', $sale->id)->get();
        $this->assertCount(2, $movements);
        $this->assertSame(1.5, (float) $movements->sum('quantity_out'));
        $this->assertSame(15.0, (float) $movements->sum(fn ($entry) => (float) $entry->unit_cost * (float) $entry->quantity_out));

        $valuation = app(InventoryControlService::class)->valuation($scope);
        $this->assertSame(8.5, $valuation['quantity']);
        $this->assertSame(85.0, $valuation['stock_value']);
        $summary = $sales->reports()['summary'];
        $this->assertSame(585.71, $summary['taxable_sales']);
        $this->assertSame(29.29, $summary['tax']);
        $from = now()->startOfDay()->toDateTimeString();
        $to = now()->endOfDay()->toDateTimeString();
        $gstReports = app(GstReturnService::class);
        $gst = $gstReports->build($businessId, $from, $to);
        $this->assertSame(1.5, $gst['gstr1']['hsn'][0]['quantity']);
        $this->assertSame(585.71, $gst['gstr3b']['outward']['taxable']);
        $this->assertEqualsWithDelta(29.29, $gst['gstr3b']['outward']['cgst'] + $gst['gstr3b']['outward']['sgst'], 0.0001);

        $product->update(['sale_packs' => json_encode([['quantity' => 0.7, 'pack_price' => 300, 'pack_cost' => 275]])]);
        $returns = app(SalesReturnService::class);
        foreach ($sale->items->sortBy('id') as $item) {
            $line = clone $sale;
            $line->setRelation('items', collect([$item]));
            $data = $this->returnPayload($line, (float) $item->quantity);
            $data['items'][0]['condition_status'] = 'good';
            $data['items'][0]['restock_status'] = 'restock';
            $return = $returns->create($data);
            $this->assertSame((float) $item->line_total, (float) $return->grand_total);
            $returns->post($return);
            $expectedStock = (float) $item->quantity === 0.5 ? 9.0 : 10.0;
            $this->assertSame($expectedStock, $stock->getCurrentStock($scope));
        }

        $product->update(['sale_packs' => $packs]);
        $draft = $sales->create(array_replace($payload, ['status' => 'hold']));
        $this->assertSame('cancelled', $sales->cancel($draft)->status);
        $this->assertSame(10.0, $stock->getCurrentStock($scope));
        $posted = $sales->create($payload);
        $this->assertSame(8.5, $stock->getCurrentStock($scope));
        $sales->reverse($posted);
        $this->assertSame(10.0, $stock->getCurrentStock($scope));
        $this->assertSame(100.0, app(InventoryControlService::class)->valuation($scope)['stock_value']);
        $this->assertSame(585.71, $sales->reports()['summary']['taxable_sales']);
        $adjustedGst = $gstReports->build($businessId, $from, $to);
        $this->assertSame(0.0, $adjustedGst['gstr3b']['net_outward']['taxable']);
        $this->assertSame(0.0, $adjustedGst['gstr3b']['net_outward']['cgst']);
        $this->assertSame(0.0, $adjustedGst['gstr3b']['net_outward']['sgst']);
    }

    public function test_mixed_fixed_packs_allocate_fefo_in_base_units(): void
    {
        $this->addPackSnapshotToSqliteFixture();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-09-07'));
        [$businessId, $user, $product, $branch, $warehouse, $customer] = $this->fixture();
        $this->loginBusiness($user, $businessId);
        $product->update([
            'unit' => 'LTR', 'tax_inclusive' => true, 'tracking_type' => 'batch_expiry', 'batch_required' => true,
            'sale_packs' => [['quantity' => 0.5, 'pack_price' => 215], ['quantity' => 1, 'pack_price' => 400]],
        ]);
        $scope = ['business_id' => $businessId, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'product_id' => $product->id];
        $stock = app(StockService::class);
        $batches = [];
        foreach ([['LATE', '2026-12-31', 3], ['EARLY', '2026-11-30', 0.75]] as [$number, $expiry, $quantity]) {
            $batch = \App\Models\ProductBatch::create(['business_id' => $businessId, 'product_id' => $product->id, 'batch_no' => $number, 'batch_number' => $number, 'expiry_date' => $expiry, 'status' => 'active', 'condition_status' => 'saleable']);
            $stock->increaseStock($scope + ['batch_id' => $batch->id, 'quantity' => $quantity, 'unit_cost' => 10, 'transaction_type' => 'opening_stock', 'reference_type' => Product::class, 'reference_id' => $product->id]);
            $batches[$number] = $batch->id;
        }

        $sale = app(SalesService::class)->create($this->fixedPackPayload($scope, $customer));
        $lines = $sale->items->sortBy('id')->values();
        $this->assertEquals([['batch_id' => $batches['EARLY'], 'quantity' => 0.5]], $lines[0]->batch_allocations);
        $this->assertEquals([
            ['batch_id' => $batches['EARLY'], 'quantity' => 0.25],
            ['batch_id' => $batches['LATE'], 'quantity' => 0.75],
        ], $lines[1]->batch_allocations);
        $this->assertSame(2.25, $stock->getAvailableToSell($scope));
    }

    private function addPackSnapshotToSqliteFixture(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('The fixed-pack integration exercises require an in-memory SQLite fixture.');
        }
        \Illuminate\Support\Facades\Schema::table('sales_items', function ($table) {
            $table->json('pack_snapshot')->nullable();
        });
    }

    private function fixedPackPayload(array $scope, int $customer): array
    {
        return [
            'branch_id' => $scope['branch_id'], 'warehouse_id' => $scope['warehouse_id'],
            'customer_id' => $customer, 'invoice_date' => now()->toDateString(), 'sale_type' => 'cash',
            'invoice_type' => 'retail_invoice', 'tax_type' => 'intrastate', 'status' => 'approved',
            'items' => array_map(fn ($pack) => [
                'product_id' => $scope['product_id'], 'quantity' => 1, 'selling_rate' => 0,
                'gst_rate' => 5, 'tax_inclusive' => true, 'pack_snapshot' => $pack,
            ], [
                ['factor' => 0.5, 'count' => 1, 'price' => 215, 'label' => '500 ml'],
                ['factor' => 1, 'count' => 1, 'price' => 400, 'label' => '1 L'],
            ]),
        ];
    }

    protected function fixture(): array
    {
        $businessId = DB::table('companies')->insertGetId(['name' => 'Bill IQ Test', 'created_at' => now(), 'updated_at' => now()]);
        $user = $this->createAccessibleUser($businessId, ['role_id' => 1, 'is_active' => 1, 'status' => 'active']);
        $branch = DB::table('branches')->insertGetId(['business_id' => $businessId, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $warehouse = DB::table('warehouses')->insertGetId(['business_id' => $businessId, 'branch_id' => $branch, 'name' => 'Store', 'code' => 'ST', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $customer = DB::table('customers')->insertGetId(['company_id' => $businessId, 'name' => 'Acme Customer', 'business_id' => $businessId, 'customer_name' => 'Acme Customer', 'mobile' => '9999999999', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $product = Product::query()->create(['business_id' => $businessId, 'company_id' => $businessId, 'name' => 'Inventory Item', 'sku' => 'INV-1', 'product_type' => 'goods', 'item_type' => 'stock', 'track_inventory' => true, 'tracking_type' => 'none', 'status' => 'active']);

        return [$businessId, $user, $product, $branch, $warehouse, $customer];
    }

    protected function loginBusiness(User $user, int $businessId): void
    {
        $this->grantCompanyAccess($user, $businessId, 'owner');
        Auth::login($user);
        session(['business_id' => $businessId]);
    }

    protected function openingStock(int $businessId, int $branch, int $warehouse, int $productId, float $quantity): void
    {
        StockLedger::query()->create(['business_id' => $businessId, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'product_id' => $productId, 'transaction_type' => 'opening_stock', 'reference_type' => Product::class, 'reference_id' => $productId, 'quantity_in' => $quantity, 'quantity_out' => 0, 'unit_cost' => 10, 'stock_value' => $quantity * 10]);
    }

    protected function order(int $businessId, int $branch, int $warehouse, int $customer, int $productId, float $quantity): SalesOrder
    {
        $order = SalesOrder::query()->create(['business_id' => $businessId, 'order_number' => 'SO-' . uniqid(), 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'customer_id' => $customer, 'order_date' => now()->toDateString(), 'order_status' => 'draft', 'reservation_status' => 'none', 'dispatch_status' => 'pending', 'invoice_status' => 'not_invoiced']);
        SalesOrderItem::query()->create(['sales_order_id' => $order->id, 'product_id' => $productId, 'ordered_quantity' => $quantity, 'unit_price' => 10, 'line_total' => $quantity * 10]);
        app(OrderManagementService::class)->approveSalesOrder($order->id);

        return $order->fresh();
    }

    protected function sale(int $businessId, int $branch, int $warehouse, int $customer, int $productId, float $quantity, string $status = 'draft'): SalesVoucher
    {
        $sale = SalesVoucher::query()->create(['business_id' => $businessId, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'customer_id' => $customer, 'voucher_number' => 'SV-' . uniqid(), 'invoice_number' => 'INV-' . uniqid(), 'invoice_date' => now()->toDateString(), 'sale_type' => 'cash', 'invoice_type' => 'tax_invoice', 'tax_type' => 'intrastate', 'subtotal' => $quantity * 10, 'taxable_amount' => $quantity * 10, 'grand_total' => $quantity * 10, 'paid_amount' => $quantity * 10, 'balance_amount' => 0, 'payment_status' => 'paid', 'status' => $status]);
        $sale->items()->create(['product_id' => $productId, 'product_name_snapshot' => 'Inventory Item', 'sku_snapshot' => 'INV-1', 'quantity' => $quantity, 'free_quantity' => 0, 'selling_rate' => 10, 'discount_amount' => 0, 'taxable_amount' => $quantity * 10, 'gst_rate' => 0, 'cgst_rate' => 0, 'sgst_rate' => 0, 'igst_rate' => 0, 'cgst_amount' => 0, 'sgst_amount' => 0, 'igst_amount' => 0, 'cess_rate' => 0, 'cess_amount' => 0, 'line_total' => $quantity * 10, 'cost_rate' => 10]);

        return $sale->fresh(['items.product']);
    }

    protected function salesReturn(int $businessId, int $branch, int $warehouse, int $customer, SalesVoucher $sale): SalesReturnVoucher
    {
        $return = SalesReturnVoucher::query()->create(['business_id' => $businessId, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'customer_id' => $customer, 'sales_voucher_id' => $sale->id, 'voucher_number' => 'SR-' . uniqid(), 'credit_note_number' => 'CN-' . uniqid(), 'return_date' => now()->toDateString(), 'return_type' => 'against_sale', 'tax_type' => 'intrastate', 'subtotal' => 10, 'taxable_amount' => 10, 'grand_total' => 10, 'settlement_type' => 'customer_credit', 'balance_amount' => 10, 'status' => 'draft']);
        $return->items()->create(['sales_item_id' => $sale->items->first()->id, 'product_id' => $sale->items->first()->product_id, 'product_name_snapshot' => 'Inventory Item', 'sku_snapshot' => 'INV-1', 'quantity' => 1, 'selling_rate' => 10, 'discount_amount' => 0, 'taxable_amount' => 10, 'gst_rate' => 0, 'cgst_rate' => 0, 'sgst_rate' => 0, 'igst_rate' => 0, 'cgst_amount' => 0, 'sgst_amount' => 0, 'igst_amount' => 0, 'cess_rate' => 0, 'cess_amount' => 0, 'line_total' => 10, 'restock_status' => 'restock']);

        return $return->fresh(['items.product']);
    }

    protected function taxedSale(int $businessId, int $branch, int $warehouse, int $customer, int $productId, float $quantity, float $rate, float $discount, float $taxable, float $cgst, float $sgst): SalesVoucher
    {
        $sale = SalesVoucher::query()->create(['business_id' => $businessId, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'customer_id' => $customer, 'voucher_number' => 'SV-' . uniqid(), 'invoice_number' => 'INV-' . uniqid(), 'invoice_date' => now()->toDateString(), 'sale_type' => 'cash', 'invoice_type' => 'tax_invoice', 'tax_type' => 'intrastate', 'subtotal' => $quantity * $rate, 'item_discount_amount' => $discount, 'taxable_amount' => $taxable, 'cgst_amount' => $cgst, 'sgst_amount' => $sgst, 'grand_total' => $taxable + $cgst + $sgst, 'paid_amount' => $taxable + $cgst + $sgst, 'balance_amount' => 0, 'payment_status' => 'paid', 'status' => 'approved']);
        $sale->items()->create(['product_id' => $productId, 'product_name_snapshot' => 'Inventory Item', 'sku_snapshot' => 'INV-1', 'quantity' => $quantity, 'free_quantity' => 0, 'selling_rate' => $rate, 'discount_amount' => $discount, 'taxable_amount' => $taxable, 'gst_rate' => 10, 'cgst_rate' => 5, 'sgst_rate' => 5, 'igst_rate' => 0, 'cgst_amount' => $cgst, 'sgst_amount' => $sgst, 'igst_amount' => 0, 'cess_rate' => 0, 'cess_amount' => 0, 'line_total' => $taxable + $cgst + $sgst, 'cost_rate' => 10]);

        return $sale->fresh(['items.product']);
    }

    protected function returnPayload(SalesVoucher $sale, float $quantity): array
    {
        $item = $sale->items->first();

        return [
            'branch_id' => $sale->branch_id,
            'warehouse_id' => $sale->warehouse_id,
            'customer_id' => $sale->customer_id,
            'sales_voucher_id' => $sale->id,
            'return_date' => now()->toDateString(),
            'return_type' => 'against_sale',
            'tax_type' => $sale->tax_type ?: 'intrastate',
            'settlement_type' => 'customer_credit',
            'reason' => 'Damaged',
            'status' => 'draft',
            'items' => [[
                'sales_item_id' => $item->id,
                'product_id' => $item->product_id,
                'product_variant_id' => $item->product_variant_id,
                'batch_id' => $item->batch_id,
                'unit_id' => $item->unit_id,
                'quantity' => $quantity,
                'selling_rate' => $item->selling_rate,
                'discount_amount' => 0,
                'gst_rate' => $item->gst_rate,
                'cess_rate' => $item->cess_rate,
                'return_reason' => 'Damaged',
                'condition_status' => 'damaged',
                'restock_status' => 'damaged_stock',
            ]],
            'refunds' => [],
        ];
    }
}
