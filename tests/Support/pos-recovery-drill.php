<?php

use App\Models\Branch;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\StockLedger;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CompanyAccessService;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

$port = (int) getenv('BILLIQ_RECOVERY_DB_PORT');
$databaseName = getenv('BILLIQ_RECOVERY_DB_NAME') ?: 'billiq_pos_recovery_test';
$run = $_SERVER['HTTP_X_DRILL_RUN'] ?? 'default';
if (getenv('APP_ENV') !== 'testing' || $port < 10000
    || ! preg_match('/\Abilliq_pos_recovery_test(?:_[0-9]+)?\z/', $databaseName)
    || ! preg_match('/\A(?:default|[0-9]{10,16})\z/', $run)
    || ! in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(404);
    return;
}
set_time_limit(180);
$root = dirname(__DIR__, 2);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$public = realpath($root.'/public');
$asset = realpath($public.$path);
if ($asset && is_file($asset) && str_starts_with($asset, $public.DIRECTORY_SEPARATOR)) {
    return false;
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
$sessions = sys_get_temp_dir().DIRECTORY_SEPARATOR.'billiq-pos-recovery-sessions-'.$port;
if (! is_dir($sessions)) {
    mkdir($sessions, 0700, true);
}
config([
    'database.default' => 'mysql', 'database.connections.mysql.url' => null,
    'database.connections.mysql.host' => '127.0.0.1', 'database.connections.mysql.port' => $port,
    'database.connections.mysql.database' => $databaseName, 'database.connections.mysql.username' => 'root',
    'database.connections.mysql.password' => '', 'database.connections.mysql.unix_socket' => '',
    'session.driver' => 'file', 'session.files' => $sessions, 'session.cookie' => 'billiq_drill_session',
    'session.secure' => false, 'cache.default' => 'array', 'pos.offline_enabled' => true,
]);
$database = DB::selectOne('select database() as name, @@port as port, version() as engine');
abort_unless($database->name === $databaseName && (int) $database->port === $port
    && str_contains($database->engine, 'MariaDB'), 500);

$operatorEmail = 'operator-'.$run.'@recovery.test';
$supervisorEmail = 'supervisor-'.$run.'@recovery.test';
$company = 'Recovery Drill Company '.$run;
if ($path === '/__drill/seed' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    abort_unless(Artisan::call('migrate', ['--force' => true]) === 0, 500, Artisan::output());
    abort_if(User::query()->where('email', $operatorEmail)->exists(), 409, 'Start with a fresh drill run.');
    $business = DB::table('companies')->insertGetId(['name' => $company]);
    $operator = User::factory()->create(['tenant_id' => $business, 'role_id' => 2, 'is_active' => true, 'status' => 'active',
        'email' => $operatorEmail]);
    User::factory()->create(['tenant_id' => $business, 'role_id' => 1, 'is_active' => true, 'status' => 'active',
        'email' => $supervisorEmail]);
    app(CompanyAccessService::class)->grant($operator, $business, default: true);
    $branch = Branch::query()->create(['business_id' => $business, 'name' => 'Drill Branch', 'code' => 'D', 'status' => 'active']);
    $warehouse = Warehouse::query()->create(['business_id' => $business, 'branch_id' => $branch->id, 'name' => 'Drill Counter', 'code' => 'DC', 'status' => 'active']);
    $scope = ['business_id' => $business, 'operator_id' => $operator->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id];
    DB::table('pos_offline_pilots')->insert($scope + ['enabled' => true, 'updated_by' => $operator->id]);
    $products = [];
    foreach ([['R-ONE', 'Drill Coffee', 100, 5, 1, false], ['R-TWO', 'Drill Tea', 160, 18, 0, true]] as [$sku, $name, $price, $gst, $cess, $withVariant]) {
        $product = Product::query()->create(['business_id' => $business, 'company_id' => $business, 'sku' => $sku,
            'name' => $name, 'product_type' => 'goods', 'item_type' => 'stock', 'unit' => 'PCS', 'track_inventory' => true,
            'status' => 'active', 'selling_price' => $price, 'gst_rate' => $gst, 'cess_rate' => $cess, 'tax_inclusive' => true]);
        $variant = $withVariant ? $product->variantItems()->create([
            'business_id' => $business, 'sku' => 'R-TWO-GREEN', 'barcode' => 'R-TWO-GREEN',
        ]) : null;
        StockLedger::query()->create(['business_id' => $business, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'product_id' => $product->id, 'product_variant_id' => $variant?->id, 'transaction_type' => 'opening_stock',
            'reference_type' => Product::class, 'reference_id' => $product->id, 'quantity_in' => 10, 'quantity_out' => 0,
            'unit_cost' => 10, 'stock_value' => 100]);
        $products[] = ['id' => $product->id, 'variant' => $variant?->id, 'price' => $price, 'gst' => $gst, 'cess' => $cess];
    }
    $customers = [];
    foreach (['Coffee Customer', 'Tea Customer'] as $index => $name) {
        $customers[] = Customer::query()->create(['business_id' => $business, 'company_id' => $business, 'name' => $name,
            'customer_name' => $name, 'customer_code' => 'DRILL-'.$index, 'status' => 'active'])->id;
    }
    $cash = PaymentMethod::query()->create(['business_id' => $business, 'name' => 'Drill Cash', 'type' => 'cash', 'status' => 'active']);
    response()->json(compact('scope', 'products', 'customers') + ['cash' => $cash->id])->send();
    return;
}

if ($path === '/__drill') {
    response('<!doctype html><script type="importmap">{"imports":{"dexie":"/__drill-dexie"}}</script><title>POS recovery drill</title>')->send();
    return;
}
if ($path === '/__drill-dexie' || preg_match('#^/__drill-modules/([a-zA-Z]+\.js)$#', $path, $module)) {
    $filename = $path === '/__drill-dexie' ? $root.'/node_modules/dexie/dist/dexie.mjs' : $root.'/resources/js/Support/'.$module[1];
    abort_unless(is_file($filename), 404);
    response(file_get_contents($filename))->header('Content-Type', 'text/javascript')->send();
    return;
}
if ($path === '/__drill/state') {
    $scope = DB::table('companies')->where('name', $company)->value('id');
    response()->json([
        'engine' => $database->engine,
        'invoices' => DB::table('sales_vouchers')->where('business_id', $scope)->orderBy('id')->get(['id', 'grand_total']),
        'payments' => DB::table('sales_payments')->where('business_id', $scope)->orderBy('id')->get(['sales_voucher_id', 'amount']),
        'mappings' => DB::table('pos_offline_sales')->where('business_id', $scope)->orderBy('id')->get(['transaction_uuid', 'temporary_reference']),
        'movements' => DB::table('stock_ledgers')->where('business_id', $scope)->where('transaction_type', 'sale')->count(),
        'recorded' => DB::table('pos_offline_stock_events')->where('business_id', $scope)->where('outcome', 'posted')->get(['action', 'transaction_uuid']),
    ])->send();
    return;
}
if ($path === '/__drill/control' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true, flags: JSON_THROW_ON_ERROR);
    $target = DB::table('pos_offline_devices')->where('device_uuid', $data['target'])->first();
    abort_unless($target, 404);
    if ($data['action'] === 'expire') {
        DB::table('pos_offline_recovery_grants')->where('target_device_id', $target->id)->update(['expires_at' => now()->subMinute()]);
    } elseif ($data['action'] === 'revoke') {
        DB::table('pos_offline_devices')->where('id', $target->id)->update(['revoked_at' => now()]);
    }
    response()->json(['ok' => true])->send();
    return;
}

// Authenticate synthetic identities only on this test-only runner.
$email = ($_SERVER['HTTP_X_DRILL_SUPERVISOR'] ?? null) === 'yes' ? $supervisorEmail : $operatorEmail;
$request = Request::capture();
Auth::setUser(User::query()->where('email', $email)->firstOrFail());
Route::get('/__drill/token', fn (Request $request) => response()->json(['token' => $request->session()->token()]))->middleware('web');
$kernel = $app->make(Kernel::class);
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
