<?php

use App\Models\SalesReturnVoucher;
use App\Models\SalesVoucher;
use App\Services\SalesReturnService;
use App\Services\SalesService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $operation, $user, $business, $saleId, $returnId] = $argv;
$connection = DB::connection();
if ($connection->getDriverName() !== 'mysql' || !str_starts_with($connection->getDatabaseName(), 'billiq_packing_test_')) {
    throw new RuntimeException('Use a disposable packing test database.');
}
auth()->loginUsingId((int) $user);
session(['business_id' => (int) $business]);
$connection->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$connection->statement('SET SESSION innodb_lock_wait_timeout = 12');
$sale = SalesVoucher::findOrFail($saleId);

// Establish a repeatable-read snapshot just before waiting for the invoice row lock.
$signalled = false;
$connection->beforeExecuting(function ($sql) use ($connection, $saleId, &$signalled) {
    if (!$signalled && str_contains($sql, '`sales_vouchers`') && str_contains($sql, 'for update')) {
        $signalled = true;
        $read = $connection->getPdo()->prepare('SELECT status FROM sales_vouchers WHERE id = ?');
        $read->execute([$saleId]);
        echo 'READY:'.$read->fetchColumn().PHP_EOL;
        flush();
    }
});

try {
    $voucher = match ($operation) {
        'return' => app(SalesReturnService::class)->post(SalesReturnVoucher::findOrFail($returnId)),
        'reverse' => app(SalesService::class)->reverse($sale),
        'post' => app(SalesService::class)->post($sale),
    };
    echo json_encode(['status' => $voucher->status], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (ValidationException $exception) {
    echo json_encode(['errors' => $exception->errors()], JSON_THROW_ON_ERROR).PHP_EOL;
}
