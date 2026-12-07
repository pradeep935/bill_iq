<?php

use App\Models\User;
use App\Services\PosOfflineSync;
use App\Services\PosSyncException;
use App\Services\SalesService;
use App\Services\StockShortfallException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

if (getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== 'billiq_pos_sync_test'
    || getenv('DB_HOST') !== '127.0.0.1' || (int) getenv('DB_PORT') < 10000) {
    throw new RuntimeException('The worker requires the isolated POS sync test database.');
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (DB::connection()->getDatabaseName() !== 'billiq_pos_sync_test') {
    throw new RuntimeException('Unexpected sync test connection.');
}
$data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$scope = $data['scope'];
Auth::setUser(User::query()->findOrFail($scope['operator_id']));
session(['business_id' => $scope['business_id'], 'branch_id' => $scope['branch_id']]);
try {
    if ($data['online'] ?? false) {
        $sale = app(SalesService::class)->create($data['bill']['payload']);
        $result = ['state' => 'synced', 'sale_id' => $sale->id, 'invoice_number' => $sale->invoice_number];
    } else {
        $sync = app(PosOfflineSync::class);
        $device = $sync->device($scope, $data['device_uuid'], $data['device_secret']);
        $result = $sync->post($device, $data['uuid'], $data['bill']);
    }
} catch (PosSyncException|StockShortfallException $exception) {
    $result = ['state' => 'conflict', 'reason' => $exception instanceof PosSyncException ? $exception->reason : 'stock_conflict'];
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(1);
}
fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR)."\n");
