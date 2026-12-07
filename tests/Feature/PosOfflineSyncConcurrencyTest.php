<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\StockLedger;
use App\Models\Warehouse;
use App\Services\PosOfflineSync;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class PosOfflineSyncConcurrencyTest extends TestCase
{
    use InteractsWithCompanyAccess;

    public static function competingCheckouts(): array
    {
        return ['same UUID' => ['duplicate'], 'two devices' => ['devices'], 'online and offline' => ['online']];
    }

    #[DataProvider('competingCheckouts')]
    public function test_competing_requests_commit_one_mariadb_sale(string $mode): void
    {
        $port = (int) getenv('BILLIQ_SYNC_TEST_PORT');
        if ($port < 10000) {
            $this->markTestSkipped('Set BILLIQ_SYNC_TEST_PORT to an isolated loopback MariaDB test instance.');
        }
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.url' => null,
            'database.connections.mysql.host' => '127.0.0.1',
            'database.connections.mysql.port' => $port,
            'database.connections.mysql.database' => 'billiq_pos_sync_test',
            'database.connections.mysql.username' => 'root',
            'database.connections.mysql.password' => '',
            'database.connections.mysql.unix_socket' => '',
        ]);
        DB::purge('mysql');
        $this->assertStringContainsString('MariaDB', DB::selectOne('select version() as engine')->engine);
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());

        $business = DB::table('companies')->insertGetId(['name' => 'Concurrency shop']);
        $user = $this->createAccessibleUser($business);
        $branch = Branch::query()->create(['business_id' => $business, 'name' => 'Main', 'code' => 'M', 'status' => 'active']);
        $warehouse = Warehouse::query()->create(['business_id' => $business, 'branch_id' => $branch->id, 'name' => 'Store', 'code' => 'W', 'status' => 'active']);
        $product = Product::query()->create([
            'business_id' => $business, 'company_id' => $business, 'status' => 'active', 'sku' => 'C-1', 'name' => 'Service',
            'product_type' => 'goods', 'item_type' => 'stock', 'selling_price' => 100, 'track_inventory' => true,
        ]);
        StockLedger::query()->create([
            'business_id' => $business, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'product_id' => $product->id, 'transaction_type' => 'opening_stock', 'reference_type' => Product::class,
            'reference_id' => $product->id, 'quantity_in' => 1, 'quantity_out' => 0, 'unit_cost' => 10, 'stock_value' => 10,
        ]);
        $cash = PaymentMethod::query()->create(['business_id' => $business, 'name' => 'Cash', 'type' => 'cash', 'status' => 'active']);
        $scope = ['business_id' => $business, 'operator_id' => $user->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id];
        $device = (string) Str::uuid();
        $secret = str_repeat('e', 64);
        $uuid = (string) Str::uuid();
        app(PosOfflineSync::class)->register($scope, $device, $secret);
        $first = [
            'scope' => $scope, 'device_uuid' => $device, 'device_secret' => $secret, 'uuid' => $uuid,
            'bill' => [
                'temporary_reference' => 'OFF-'.strtoupper(str_replace('-', '', $device)).'-000001',
                'created_at' => now()->subSecond()->toIso8601String(), 'grand_total' => 100,
                'payload' => [
                    'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'status' => 'approved',
                    'sale_type' => 'cash', 'invoice_type' => 'retail_invoice', 'tax_type' => 'intrastate', 'invoice_date' => now()->toDateString(),
                    'items' => [['product_id' => $product->id, 'quantity' => 1, 'selling_rate' => 100, 'gst_rate' => 0]],
                    'payments' => [['payment_method_id' => $cash->id, 'amount' => 100]],
                ],
            ],
        ];
        $second = $first;
        if ($mode !== 'duplicate') {
            $second['uuid'] = (string) Str::uuid();
            $second['device_uuid'] = (string) Str::uuid();
            $second['bill']['temporary_reference'] = 'OFF-'.strtoupper(str_replace('-', '', $second['device_uuid'])).'-000001';
            app(PosOfflineSync::class)->register($scope, $second['device_uuid'], $secret);
        }
        $second['online'] = $mode === 'online';
        $env = [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_URL' => false, 'DB_HOST' => '127.0.0.1',
            'DB_PORT' => (string) $port, 'DB_DATABASE' => 'billiq_pos_sync_test', 'DB_USERNAME' => 'root',
            'DB_PASSWORD' => '', 'DB_SOCKET' => '', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array',
        ];
        $workers = array_map(fn ($input) => new Process(
            [PHP_BINARY, 'tests/Support/pos-sync-worker.php'], base_path(), $env, json_encode($input, JSON_THROW_ON_ERROR),
        ), [$first, $second]);
        DB::beginTransaction();
        try {
            DB::table('products')->where('id', $product->id)->lockForUpdate()->first();
            foreach ($workers as $worker) {
                $worker->start();
            }
            // Both independent connections must reach a held posting lock
            // before it is released. Windows process stdout can be buffered.
            $deadline = microtime(true) + 15;
            do {
                $waiting = (int) DB::selectOne(
                    'SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE DB = ? AND (INFO LIKE ? OR INFO LIKE ?)',
                    ['billiq_pos_sync_test', 'select * from `pos_offline_devices` where `id` = %for update', 'select * from `products` %for update'],
                )->waiting;
                if ($waiting === 2) {
                    break;
                }
                usleep(50000);
            } while (microtime(true) < $deadline && $workers[0]->isRunning() && $workers[1]->isRunning());
            $this->assertSame(2, $waiting, $workers[0]->getErrorOutput().$workers[1]->getErrorOutput());
            DB::commit();
            $responses = [];
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $workers[0]->getErrorOutput().$workers[1]->getErrorOutput().$worker->getOutput());
                $responses[] = json_decode(trim($worker->getOutput()), true, 512, JSON_THROW_ON_ERROR);
            }
            if ($mode === 'duplicate') {
                $this->assertSame($responses[0], $responses[1]);
                $this->assertSame('synced', $responses[0]['state']);
            } else {
                $this->assertEqualsCanonicalizing(['synced', 'conflict'], array_column($responses, 'state'));
                $this->assertContains('stock_conflict', array_column($responses, 'reason'));
            }
            $this->assertSame(1, DB::table('sales_vouchers')->where('business_id', $business)->count());
            $this->assertSame(1, DB::table('sales_payments')->where('business_id', $business)->count());
            $this->assertSame(1, DB::table('stock_ledgers')->where('business_id', $business)->where('transaction_type', 'sale')->count());
            if ($mode === 'duplicate') {
                $this->assertHistorySurvivesRollback($business);
            }
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
        }
    }

    private function assertHistorySurvivesRollback(int $business): void
    {
        $tables = ['pos_online_attempts', 'pos_offline_devices', 'pos_offline_sales',
            'pos_offline_stock_events', 'sales_vouchers', 'sales_payments', 'stock_ledgers'];
        $snapshot = fn () => array_map(fn ($table) => DB::table($table)->where('business_id', $business)
            ->orderBy($table === 'pos_online_attempts' ? 'transaction_uuid' : 'id')->get()->toJson(), $tables);
        $history = $snapshot();
        foreach (glob(database_path('migrations/2026_12_07_00000*_create_pos*.php')) as $file) {
            try {
                (require $file)->down();
                $this->fail('Offline POS migration allowed a destructive rollback.');
            } catch (\LogicException $exception) {
                $this->assertStringContainsString('forward-only', $exception->getMessage());
            }
        }
        try {
            Artisan::call('migrate:rollback', ['--step' => 4, '--force' => true]);
            $this->fail('Artisan allowed rollback of POS transaction history.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('forward-only', $exception->getMessage());
        }
        $this->assertSame($history, $snapshot());
        $this->assertSame(1, DB::table('pos_offline_sales')->where('business_id', $business)->count());
        $this->assertSame(1, DB::table('sales_payments')->where('business_id', $business)->count());
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
        $this->assertSame($history, $snapshot());
    }
}
