<?php

namespace Tests\MySql;

use App\Models\Product;
use App\Models\SalesVoucher;
use App\Models\StockLedger;
use App\Services\SalesReturnService;
use App\Services\SalesService;
use App\Services\StockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class PackingPostingTest extends TestCase
{
    use InteractsWithCompanyAccess;

    private int $business;
    private int $branch;
    private int $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $connection = DB::connection();
        self::assertSame('mysql', $connection->getDriverName());
        self::assertStringStartsWith('billiq_packing_test_', $connection->getDatabaseName());
        $this->business = DB::table('companies')->insertGetId(['name' => 'Packing concurrency']);
        $user = $this->createAccessibleUser($this->business);
        $this->branch = DB::table('branches')->insertGetId(['business_id' => $this->business, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active']);
        $this->warehouse = DB::table('warehouses')->insertGetId(['business_id' => $this->business, 'branch_id' => $this->branch, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active']);
        $this->actingAs($user)->withSession(['business_id' => $this->business]);
    }

    public function test_overlapping_posts_return_current_status_and_consume_the_last_pouch_once(): void
    {
        $pouch = $this->product('Pouch', 1, true);
        $winner = $this->draftSale($this->product('Almonds', 5), $pouch);
        $competitor = $this->draftSale($this->product('Cashews', 5), $pouch);
        $workers = [];
        DB::beginTransaction();
        try {
            self::assertSame('approved', app(SalesService::class)->post($winner)->status);
            // Both other connections take a snapshot while the approval is still uncommitted.
            $workers[] = $retry = $this->worker('post', $winner->id, 'hold');
            $workers[] = $shortage = $this->worker('post', $competitor->id, 'hold');
            DB::commit();

            self::assertSame(['status' => 'approved'], $this->workerResult($retry));
            self::assertArrayHasKey('packing_stock', $this->workerResult($shortage)['errors']);
            self::assertSame('approved', $winner->fresh()->status);
            self::assertSame('hold', $competitor->fresh()->status);
            self::assertSame(1, StockLedger::where('product_id', $pouch->id)->where('transaction_type', 'packing_consumption')->count());
            self::assertSame(0.0, app(StockService::class)->getCurrentStock($this->scope($pouch)));
        } finally {
            $this->cleanUpWorkers($workers);
        }
    }

    public function test_return_approval_waits_for_reversal_and_rechecks_invoice(): void
    {
        $pouch = $this->product('Pouch', 1, true);
        $goods = $this->product('Almonds', 5);
        $sale = app(SalesService::class)->post($this->draftSale($goods, $pouch));
        $return = $this->draftReturn($sale, $goods);

        $workers = [];
        DB::beginTransaction();
        try {
            app(SalesService::class)->reverse($sale);
            $workers[] = $approval = $this->worker('return', $sale->id, 'approved', $return->id);
            DB::commit();

            self::assertArrayHasKey('sales_voucher_id', $this->workerResult($approval)['errors']);
            self::assertSame('draft', $return->fresh()->status);
            self::assertSame(5.0, app(StockService::class)->getCurrentStock($this->scope($goods)));
            self::assertSame(1.0, app(StockService::class)->getCurrentStock($this->scope($pouch)));
        } finally {
            $this->cleanUpWorkers($workers);
        }
    }

    public function test_reversal_waits_for_return_approval_and_sees_the_posted_return(): void
    {
        $pouch = $this->product('Pouch', 1, true);
        $goods = $this->product('Almonds', 5);
        $sale = app(SalesService::class)->post($this->draftSale($goods, $pouch));
        $return = $this->draftReturn($sale, $goods);

        $workers = [];
        DB::beginTransaction();
        try {
            self::assertSame('approved', app(SalesReturnService::class)->post($return)->status);
            $workers[] = $reversal = $this->worker('reverse', $sale->id, 'approved');
            DB::commit();

            self::assertSame(['Reverse posted returns before reversing this invoice.'], $this->workerResult($reversal)['errors']['status']);
            self::assertSame('approved', $sale->fresh()->status);
            self::assertSame(5.0, app(StockService::class)->getCurrentStock($this->scope($goods)));
            self::assertSame(0.0, app(StockService::class)->getCurrentStock($this->scope($pouch)));
        } finally {
            $this->cleanUpWorkers($workers);
        }
    }

    private function draftReturn(SalesVoucher $sale, Product $goods): \App\Models\SalesReturnVoucher
    {
        return app(SalesReturnService::class)->create([
            'branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'sales_voucher_id' => $sale->id,
            'customer_id' => $sale->customer_id, 'return_date' => now()->toDateString(),
            'return_type' => 'against_sale', 'tax_type' => 'intrastate', 'settlement_type' => 'customer_credit',
            'reason' => 'Draft return', 'status' => 'draft',
            'items' => [[
                'sales_item_id' => $sale->items->first()->id, 'product_id' => $goods->id, 'quantity' => 1,
                'selling_rate' => 10, 'gst_rate' => 0, 'return_reason' => 'Draft return',
                'condition_status' => 'good', 'restock_status' => 'restock',
            ]],
        ]);

    }

    private function worker(string $operation, int $saleId, string $snapshot, ?int $returnId = null): Process
    {
        $process = new Process([
            PHP_BINARY, base_path('tests/Support/packing-post-worker.php'), $operation,
            (string) auth()->id(), (string) $this->business, (string) $saleId, (string) $returnId,
        ], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => DB::connection()->getDatabaseName(),
            'SESSION_DRIVER' => 'array',
        ], timeout: 20);
        $process->start();

        $output = '';
        $ready = $process->waitUntil(function ($type, $chunk) use (&$output) {
            $output .= $chunk;
            return preg_match('/READY:\w+\r?\n/', $output) === 1;
        });

        try {
            self::assertTrue($ready, $output);
            self::assertStringContainsString("READY:$snapshot", $output);
        } catch (\Throwable $exception) {
            $process->stop();
            throw $exception;
        }

        return $process;
    }

    private function workerResult(Process $process): array
    {
        self::assertSame(0, $process->wait(), $process->getErrorOutput());
        $lines = explode("\n", trim($process->getOutput()));
        return json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
    }

    private function cleanUpWorkers(array $workers): void
    {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        foreach ($workers as $worker) {
            $worker->stop();
        }
    }

    private function product(string $name, int $stock, bool $packing = false): Product
    {
        $product = Product::create([
            'business_id' => $this->business, 'company_id' => $this->business, 'name' => $name, 'sku' => strtoupper($name),
            'unit' => 'PCS', 'product_type' => 'goods', 'item_type' => 'stock', 'track_inventory' => true,
            'tracking_type' => 'none', 'status' => 'active', 'selling_price' => $packing ? 0 : 10,
            'is_packing_material' => $packing,
        ]);
        app(StockService::class)->increaseStock($this->scope($product) + [
            'transaction_type' => 'opening_stock', 'reference_type' => Product::class, 'reference_id' => $product->id,
            'quantity' => $stock, 'unit_cost' => 2,
        ]);
        return $product;
    }

    private function draftSale(Product $product, Product $pouch): SalesVoucher
    {
        $product->packingRules()->create(['material_id' => $pouch->id, 'quantity' => 1, 'enabled' => true]);
        return app(SalesService::class)->create([
            'branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'invoice_date' => now()->toDateString(),
            'sale_type' => 'cash', 'invoice_type' => 'retail_invoice', 'tax_type' => 'intrastate', 'status' => 'hold',
            'submission_key' => (string) Str::uuid(),
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'selling_rate' => 10, 'gst_rate' => 0]],
        ]);
    }

    private function scope(Product $product): array
    {
        return ['business_id' => $this->business, 'branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'product_id' => $product->id];
    }
}
