<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessPurchaseImport;
use App\Models\PurchaseImport;
use App\Services\InvoiceExtractor;
use App\Services\PurchaseCredits;
use App\Services\PurchaseImportService;
use App\Support\DepartmentRole;
use App\Support\QrCode;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class PurchaseImportController extends Controller
{
    private const STAFF = ['upload', 'review', 'submit', 'history', 'retry', 'wallet', 'product', 'supplier', 'export', 'cloud'];

    private function context(string $action): array
    {
        $user = auth()->user();
        abort_unless(config('purchase_imports.enabled'), 404);
        abort_unless($user && AppController::canOpen('purchases'), 403);
        $business = AppController::businessId();
        abort_unless($business > 0, 403);
        $admin = $user->isSuperAdmin() || $user->isAdmin();
        abort_unless($admin || (int) $user->role_id === DepartmentRole::PURCHASE, 403);
        $options = PurchaseImport::options($business);
        $permissions = $admin ? [...self::STAFF, 'settings', 'buy', 'usage'] :
            array_values(array_intersect(self::STAFF, $options['permissions']));
        if ($user->isSuperAdmin()) {
            $permissions[] = 'pricing';
        }
        abort_unless(in_array($action, $permissions, true), 403);

        return [$business, $permissions, $options];
    }

    private function history(Request $request, int $business)
    {
        $request->validate(['q' => 'nullable|string|max:150', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
            'min' => 'nullable|numeric', 'max' => 'nullable|numeric', 'credits' => 'nullable|integer', 'uploaded_by' => 'nullable|integer',
            'status' => 'nullable|string', 'ocr_type' => 'nullable|string']);
        $q = PurchaseImport::where('business_id', $business);
        if ($request->filled('q')) {
            $term = '%'.$request->input('q').'%';
            $q->where(fn ($sub) => $sub->where('filename', 'like', $term)->orWhere('invoice_number', 'like', $term)->orWhere('supplier_name', 'like', $term));
        }
        foreach (['status', 'uploaded_by', 'ocr_type', 'credits'] as $field) {
            if ($request->filled($field)) {
                $q->where($field, $request->input($field));
            }
        }
        foreach (['from' => '>=', 'to' => '<='] as $field => $op) {
            if ($request->filled($field)) {
                $q->whereDate('created_at', $op, $request->input($field));
            }
        }
        foreach (['min' => '>=', 'max' => '<='] as $field => $op) {
            if ($request->filled($field)) {
                $q->where('amount', $op, $request->input($field));
            }
        }

        return $q;
    }

    public function index(Request $request, PurchaseCredits $credits)
    {
        [$business,$permissions,$options] = $this->context('history');
        $q = $this->history($request, $business);
        $summary = (clone $q)->selectRaw("count(*) as uploaded, sum(case when status='submitted' then 1 else 0 end) as submitted,
            sum(case when status='ready' then 1 else 0 end) as pending, sum(case when status='failed' then 1 else 0 end) as failed,
            sum(case when duplicate=1 then 1 else 0 end) as duplicates, sum(new_products) as products,
            sum(case when status='submitted' then amount else 0 end) as total")->first();
        $suppliers = (clone $q)->where('status', 'submitted')->groupBy('supplier_id', 'supplier_name')
            ->selectRaw('supplier_name, count(*) as bills, sum(amount) as total')->orderByDesc('total')->limit(30)->get();
        $list = $q->latest('id')->paginate(25, ['id', 'uploaded_by', 'filename', 'invoice_number', 'supplier_name', 'status', 'failure',
            'amount', 'ocr_type', 'pages', 'progress', 'credits', 'duplicate', 'voucher_id', 'created_at', 'started_at', 'completed_at', 'purged_at']);
        $wallet = in_array('wallet', $permissions) ? $credits->wallet($business) : null;
        $cloud = $options['mode'] === 'hybrid' && collect(config('purchase_imports.cloud'))->contains(fn ($p) => $p['url'] && $p['key']);
        $gateway = $credits->enabled();
        $pricing = $credits->pricing();
        $events = DB::table('purchase_import_events')->where('business_id', $business)->whereNotNull('import_id')
            ->latest('id')->limit(10)->get(['event', 'import_id', 'created_at']);

        return response()->json(compact('list', 'summary', 'suppliers', 'wallet', 'permissions', 'options', 'pricing', 'cloud', 'gateway', 'events'));
    }

    public function upload(Request $request, InvoiceExtractor $extractor)
    {
        [$business,,$options] = $this->context('upload');
        $request->validate(['key' => 'required|uuid', 'files' => 'required|array|min:1|max:'.$options['pages'],
            'files.*' => ['required', 'file', 'extensions:pdf,png,jpg,jpeg,webp,xls,xlsx,csv', 'max:'.($options['mb'] * 1024)]]);
        $uploads = $request->file('files');
        $fingerprint = hash('sha256', implode(':', array_map(fn ($file) => hash_file('sha256', $file->getRealPath()), $uploads)));
        $old = PurchaseImport::where(['business_id' => $business, 'request_key' => $request->key])->first();
        if ($old) {
            abort_unless(hash_equals($old->fingerprint, $fingerprint) && $old->uploaded_by == auth()->id(), 409);
            return ['id' => $old->id];
        }
        $files = [];
        $pages = 0;
        $disk = Storage::disk('local');
        try {
            foreach ($uploads as $file) {
                $ext = strtolower($file->getClientOriginalExtension());
                $path = $file->getRealPath();
                try {
                    $count = $extractor->pages($path, $ext, $options['pages']);
                } catch (\Throwable) {
                    $count = 0;
                }
                if (! $count || ($pages += $count) > $options['pages']) {
                    throw ValidationException::withMessages(['files' => 'Invalid file, missing document reader or page limit exceeded.']);
                }
                $stored = $disk->putFileAs('purchase-imports/'.$business, $file, bin2hex(random_bytes(24)).'.'.$ext);
                abort_unless($stored, 503, 'Private storage unavailable.');
                $files[] = ['path' => $stored, 'name' => mb_substr(basename($file->getClientOriginalName()), 0, 180), 'ext' => $ext, 'pages' => $count];
            }
            $bill = DB::transaction(function () use ($business, $request, $files, $pages, $fingerprint) {
                $duplicate = PurchaseImport::where(compact('fingerprint'))->where('business_id', $business)->exists();
                $bill = PurchaseImport::create(compact('files', 'pages', 'fingerprint', 'duplicate') + [
                    'business_id' => $business, 'uploaded_by' => auth()->id(), 'request_key' => $request->key, 'filename' => $files[0]['name'], 'status' => 'uploaded',
                ]);
                PurchaseImport::record($business, auth()->id(), 'Uploaded', $bill->id);
                if ($duplicate) {
                    PurchaseImport::record($business, auth()->id(), 'Duplicate detected', $bill->id);
                }

                return $bill;
            });
        } catch (\Throwable $e) {
            $disk->delete(array_column($files, 'path'));
            throw $e;
        }
        $this->enqueue($bill, $options['mode'] === 'manual' ? 'manual' : 'local');

        return ['id' => $bill->id];
    }

    private function enqueue(PurchaseImport $bill, string $mode, int $price = 0, array $selected = []): void
    {
        $job = DB::transaction(function () use ($bill, $mode, $price, $selected) {
            if ($price) {
                DB::table('companies')->where('id', $bill->business_id)->lockForUpdate()->firstOrFail();
            }
            $row = PurchaseImport::where('business_id', $bill->business_id)->lockForUpdate()->findOrFail($bill->id);
            abort_unless($row->attempt == $bill->attempt && $row->attempt < 5 && ! $row->purged_at &&
                in_array($row->status, ['uploaded', 'failed', 'ready']) && ! $row->review, 409, 'Import changed or already reviewed.');
            if ($price) {
                $processing = PurchaseImport::where('business_id', $bill->business_id)->where('fingerprint', $bill->fingerprint)
                    ->where('id', '!=', $row->id)->whereIn('status', ['queued', 'ai_processing', 'matching'])->lockForUpdate()->first();
                abort_if($processing, 409, 'An identical invoice is already processing. Wait for it to finish.');
            }
            $row->update(['status' => $mode === 'manual' ? 'ready' : 'queued', 'attempt' => $row->attempt + 1, 'ocr_type' => $mode,
                'progress' => $mode === 'manual' ? 100 : 1, 'failure' => null, 'started_at' => null, 'completed_at' => null]);
            if ($price) {
                app(PurchaseCredits::class)->reserve($row, auth()->id(), $price * count($selected));
            }
            PurchaseImport::record($row->business_id, auth()->id(), $mode === 'manual' ? 'Ready for review' : 'Queued', $row->id, ['mode' => $mode]);

            return new ProcessPurchaseImport($row->business_id, $row->id, $row->attempt, $mode, $price, $selected);
        });
        if ($mode === 'manual') {
            return;
        }
        try {
            if (in_array(config('queue.connections.'.$job->connection.'.driver'), [null, 'sync', 'null'])) {
                throw new \RuntimeException;
            }
            app(Dispatcher::class)->dispatch($job);
        } catch (\Throwable $e) {
            $job->failed($e);
        }
    }

    public function retry(Request $request, int $id, PurchaseCredits $credits)
    {
        $request->validate(['mode' => 'required|in:local,normal,advanced', 'attempt' => 'required|integer']);
        $mode = $request->mode;
        [$business,,$options] = $this->context($mode === 'local' ? 'retry' : 'cloud');
        $bill = PurchaseImport::where('business_id', $business)->findOrFail($id);
        abort_unless((int) $bill->attempt === (int) $request->attempt, 409);
        $price = 0;
        $selected = [];
        if ($mode !== 'local') {
            $this->context('wallet');
            $request->validate(['approved' => 'accepted', 'estimate' => 'required|integer|min:1', 'pages' => 'array|required|min:1', 'pages.*' => 'integer|min:0|distinct']);
            $index = 0;
            foreach ($bill->files as $file) {
                for ($page = 0; $page < $file['pages']; $page++,$index++) {
                    if (in_array($index, $request->pages, true) && ! in_array($file['ext'], ['csv', 'xls', 'xlsx'])
                        && empty($bill->extraction['pages'][$index]['charged_attempt'])) {
                        $selected[] = $index;
                    }
                }
            }
            $price = (int) $credits->pricing()[$mode];
            abort_unless($options['mode'] === 'hybrid' && collect(config('purchase_imports.cloud'))->contains(fn ($p) => $p['key'] && str_starts_with((string) $p['url'], 'https://'))
                && count($selected) === count($request->pages) && $price * count($selected) == (int) $request->estimate, 409, 'Check the provider, page selection and pricing.');
        }
        $this->enqueue($bill, $mode, $price, $selected);

        return ['id' => $id];
    }

    public function show(int $id)
    {
        [$business] = $this->context('review');
        $bill = PurchaseImport::where('business_id', $business)->findOrFail($id);
        $same = PurchaseImport::where('business_id', $business)->where('fingerprint', $bill->fingerprint)
            ->where('id', '!=', $id)->limit(10)->get(['id', 'voucher_id', 'invoice_number', 'amount', 'status']);

        return ['bill' => $bill, 'files' => array_map(fn ($file) => Arr::except($file, 'path'), $bill->files), 'same' => $same];
    }

    public function file(int $id, int $page)
    {
        [$business] = $this->context('review');
        $bill = PurchaseImport::where('business_id', $business)->whereNull('purged_at')->findOrFail($id);
        $file = $bill->files[$page] ?? null;
        abort_unless($file && str_starts_with($file['path'], 'purchase-imports/'.$business.'/'), 404);
        $type = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'][$file['ext']] ?? null;

        return Storage::disk('local')->response($file['path'], $file['name'], [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Type' => $type ?: 'application/octet-stream',
        ], $type ? 'inline' : 'attachment');
    }

    public function preview(Request $request, int $id, PurchaseImportService $service)
    {
        [$business,,$options] = $this->context('review');
        $bill = PurchaseImport::where('business_id', $business)->findOrFail($id);
        $request->validate(['items' => 'array|list|max:300', 'items.*' => 'array', 'items.*.name' => 'nullable|string|max:255',
            'items.*.unit' => 'nullable|string|max:30', 'items.*.packing' => 'nullable|string|max:100',
            'items.*.product_id' => 'nullable|integer', 'items.*.product_variant_id' => 'nullable|integer', 'supplier_id' => 'nullable|integer',
            'supplier_name' => 'nullable|string', 'mobile' => 'nullable|string', 'gstin' => 'nullable|string', 'invoice_number' => 'nullable|string',
            'invoice_date' => 'nullable|date_format:Y-m-d', 'grand_total' => 'nullable|numeric|min:0|max:999999999999']);
        $result = $service->matches($business, $request->all(), $options);
        if ($request->boolean('draft')) {
            DB::transaction(function () use ($bill, $request, $business, $result) {
                $row = PurchaseImport::where('business_id', $business)->lockForUpdate()->findOrFail($bill->id);
                abort_unless(in_array($row->status, ['ready', 'failed']) && ! $row->purged_at, 409);
                if (! $row->duplicate && count($result['duplicates'])) {
                    PurchaseImport::record($business, auth()->id(), 'Duplicate detected', $row->id);
                }
                $row->update(['review' => $request->except(['draft', 'reviewed']), 'duplicate' => $row->duplicate || count($result['duplicates']) > 0,
                    'supplier_name' => mb_substr((string) $request->supplier_name, 0, 250), 'invoice_number' => mb_substr((string) $request->invoice_number, 0, 100),
                    'amount' => $request->grand_total]);
                PurchaseImport::record($business, auth()->id(), 'Review saved', $row->id);
            });
        }

        return $result;
    }

    public function submit(Request $request, int $id, PurchaseImportService $service)
    {
        [$business,$permissions] = $this->context('submit');
        $this->context('review');

        return ['voucher_id' => $service->submit($business, $id, $request->all(), $permissions)];
    }

    public function settings(Request $request)
    {
        [$business] = $this->context('settings');
        $data = $request->validate([
            'mb' => 'required|integer|between:1,25', 'pages' => 'required|integer|between:1,30', 'confidence' => 'required|integer|between:0,100',
            'rate_change' => 'required|numeric|between:0,100', 'mode' => 'required|in:manual,local,hybrid', 'retention_days' => 'required|integer|between:0,3650',
            'permissions' => 'present|array', 'permissions.*' => 'in:'.implode(',', self::STAFF),
            'recognize' => 'required|boolean', 'prepare_products' => 'required|boolean', 'convert' => 'required|boolean',
        ]);
        DB::transaction(function () use ($business, $data) {
            DB::table('purchase_import_settings')->updateOrInsert(['business_id' => $business], ['options' => json_encode($data)]);
            PurchaseImport::record($business, auth()->id(), 'Settings changed', null, $data);
        });

        return $data;
    }

    public function pricing(Request $request)
    {
        [$business] = $this->context('pricing');
        $data = $request->validate(['normal' => 'required|integer|between:1,10000', 'advanced' => 'required|integer|between:1,10000',
            'packages' => 'required|array|list|max:30', 'packages.*' => 'array:credits,paise', 'packages.*.credits' => 'required|integer|between:1,10000000',
            'packages.*.paise' => 'required|integer|between:100,100000000']);
        DB::transaction(function () use ($business, $data) {
            DB::table('purchase_import_settings')->updateOrInsert(['business_id' => 0], ['options' => json_encode($data)]);
            PurchaseImport::record($business, auth()->id(), 'Pricing changed', null, $data);
        });

        return $data;
    }

    public function usage()
    {
        [$business,$permissions] = $this->context('usage');
        $entries = DB::table('purchase_credit_entries as e')->leftJoin('purchase_imports as i', fn ($j) => $j->on('i.id', '=', 'e.import_id')->on('i.business_id', '=', 'e.business_id'))
            ->where('e.business_id', $business)->latest('e.id')->limit(100)->get(['e.*', 'i.filename', 'i.invoice_number', 'i.ocr_type', 'i.status']);
        $payments = DB::table('purchase_credit_payments')->where('business_id', $business)->latest()->limit(100)->get();
        $months = DB::table('purchase_credit_entries')->where('business_id', $business)->where('type', 'OCR settled')
            ->selectRaw('substr(created_at,1,7) as month, sum(-delta) as used')->groupByRaw('substr(created_at,1,7)')->get();
        $tenants = [];
        if (in_array('pricing', $permissions)) {
            $tenants = DB::table('purchase_credit_entries')->groupBy('business_id')
                ->selectRaw("business_id, sum(case when type='OCR settled' then -delta else 0 end) as used")->get();
            $revenue = DB::table('purchase_credit_payments')->whereIn('status', ['paid', 'requested', 'refunding'])
                ->groupBy('business_id')->selectRaw('business_id,sum(paise) as revenue')->pluck('revenue', 'business_id');
            foreach ($tenants as $tenant) {
                $tenant->revenue = $revenue[$tenant->business_id] ?? 0;
            }
        }

        return compact('entries', 'payments', 'months', 'tenants');
    }

    public function payment(Request $request, PurchaseCredits $credits)
    {
        [$business] = $this->context('buy');
        abort_unless($credits->enabled(), 503, 'Verified UPI is not configured.');
        $request->validate(['id' => 'required|uuid', 'action' => 'required|in:checkout,verify,request,approve']);
        $query = DB::table('purchase_credit_payments')->where('business_id', $business)->where('id', $request->id);
        if ($request->action === 'checkout') {
            $request->validate(['package' => 'required|integer|min:0', 'paise' => 'required|integer', 'credits' => 'required|integer']);
            $pack = $credits->pricing()['packages'][$request->package] ?? null;
            abort_unless($pack && $pack['paise'] == $request->paise && $pack['credits'] == $request->credits, 409);
            DB::table('purchase_credit_payments')->insertOrIgnore([
                'business_id' => $business, 'user_id' => auth()->id(), 'id' => $request->id, 'status' => 'pending',
                'created_at' => now(), 'updated_at' => now(), 'credits' => $pack['credits'], 'paise' => $pack['paise'],
            ]);
        }
        $payment = $query->firstOrFail();
        if ($request->action === 'checkout') {
            abort_unless($payment->status === 'pending' && $payment->user_id == auth()->id() &&
                $payment->paise == $request->paise && $payment->credits == $request->credits, 409);
            $data = $credits->gateway($payment, 'checkout');
            abort_unless(str_starts_with($data['upi'] ?? '', 'upi://pay?'), 502);
            parse_str(parse_url($data['upi'], PHP_URL_QUERY) ?: '', $params);
            abort_unless(($params['cu'] ?? '') === 'INR' && ! empty($params['pa']) &&
                is_numeric($params['am'] ?? null) && round((float) $params['am'] * 100) == $payment->paise, 502);
            $qr = strlen($data['upi']) <= 213 ? QrCode::dataUri($data['upi']) : null;

            return ['upi' => $data['upi'], 'qr' => $qr];
        }
        if ($request->action === 'verify') {
            $credits->reconcile($payment);
        }
        if ($request->action === 'request') {
            abort_unless((clone $query)->where('status', 'paid')->update(['status' => 'requested', 'updated_at' => now()]), 409);
            PurchaseImport::record($business, auth()->id(), 'Refund requested', null, ['payment' => $payment->id]);
        }
        if ($request->action === 'approve') {
            $this->context('pricing');
            $credits->approveRefund($payment, auth()->id());
        }

        return ['status' => $query->value('status')];
    }

    public function receipt(string $id)
    {
        [$business] = $this->context('usage');
        $payment = DB::table('purchase_credit_payments')->where('business_id', $business)->where('id', $id)
            ->whereNotNull('transaction_id')->firstOrFail();
        $paid = DB::table('purchase_credit_entries')->where('business_id', $business)->where('operation', 'paid:'.$id)->firstOrFail();

        return response()->view('purchase-credit-receipt', compact('payment', 'paid'))->header('Cache-Control', 'private, no-store');
    }

    public function webhook(Request $request, PurchaseCredits $credits)
    {
        abort_unless(config('purchase_imports.enabled') && $credits->enabled(), 404);
        $stamp = $request->header('X-Timestamp', '');
        abort_unless(ctype_digit($stamp) && abs(time() - (int) $stamp) < 300 &&
            hash_equals(hash_hmac('sha256', $stamp.'.'.$request->getContent(), config('purchase_imports.gateway.secret')),
                $request->header('X-Signature', '')), 403);
        $request->validate(['order_id' => 'required|uuid']);
        $payment = DB::table('purchase_credit_payments')->where('id', $request->order_id)->firstOrFail();
        $credits->reconcile($payment);

        return response()->noContent();
    }

    public function export(Request $request)
    {
        [$business] = $this->context('export');
        $request->validate(['report' => 'required|in:history,usage,wallet,failed,duplicates,suppliers,activity', 'format' => 'required|in:csv,xlsx']);
        $report = $request->report;
        $query = $this->history($request, $business);
        $columns = ['id', 'filename', 'supplier_name', 'invoice_number', 'amount', 'status', 'failure', 'ocr_type', 'credits', 'uploaded_by', 'created_at'];
        if ($report === 'failed') {
            $query->where('status', 'failed');
        }
        if ($report === 'duplicates') {
            $query->where('duplicate', true);
        }
        if ($report === 'suppliers') {
            $query->where('status', 'submitted')->groupBy('supplier_id', 'supplier_name')
                ->selectRaw('supplier_name,count(*) as bills,sum(amount) as total');
            $columns = ['supplier_name', 'bills', 'total'];
        } elseif (in_array($report, ['activity', 'wallet', 'usage'])) {
            $this->context('usage');
            $activity = $report === 'activity';
            $query = DB::table($activity ? 'purchase_import_events' : 'purchase_credit_entries')->where('business_id', $business);
            $columns = $activity ? ['id', 'created_at', 'user_id', 'import_id', 'event', 'details'] :
                ['id', 'created_at', 'import_id', 'user_id', 'operation', 'type', 'delta', 'held', 'balance', 'reserved'];
            if ($report === 'usage') {
                $query->where('type', 'OCR settled');
            }
            if ($request->filled('from')) {
                $query->whereDate('created_at', '>=', $request->from);
            }
            if ($request->filled('to')) {
                $query->whereDate('created_at', '<=', $request->to);
            }
        }
        $rows = $query->limit(5001)->get($columns);
        abort_if(count($rows) > 5000, 422, 'Narrow the date range to 5000 rows or fewer.');
        $csv = $request->format === 'csv';

        return response()->streamDownload(function () use ($rows, $columns, $csv) {
            $output = fopen('php://output', 'wb');
            if (! $csv) {
                $sheet = (new Spreadsheet)->getActiveSheet();
            }
            foreach ([array_combine($columns,$columns), ...$rows] as $i => $row) {
                $values = array_map(fn ($key) => (string) data_get($row,$key),$columns);
                if ($csv) {
                    fputcsv($output,array_map(fn ($v) => preg_match('/^\s*[=+@\x2d]/u',$v) ? "'".$v : $v,$values),',','"','');
                } else {
                    foreach ($values as $j => $value) {
                        $sheet->setCellValueExplicit([$j + 1, $i + 1],$value,DataType::TYPE_STRING);
                    }
                }
            }
            if (! $csv) {
                (new Xlsx($sheet->getParent()))->save('php://output');
            }
        }, 'purchase-'.$report.'.'.$request->format, ['Cache-Control' => 'private, no-store']);
    }
}
