<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Support\ProductUnit;
use App\Support\SalePacks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class PosOfflineSync
{
    public function __construct(
        private SalesService $sales,
        private SalesCalculationService $calculator,
        private StockService $stock,
        private AccountingPostingService $accounting,
        private PosOnlineAttempt $attempts,
    ) {}

    public function register(array $scope, string $uuid, string $secret): void
    {
        DB::table('pos_offline_devices')->insertOrIgnore($scope + [
            'device_uuid' => $uuid, 'secret_hash' => hash('sha256', $secret), 'created_at' => now(),
        ]);
        $this->device($scope, $uuid, $secret);
        $this->accounting->prepareOfflineSalesPosting($scope['business_id']);
    }

    public function device(array $scope, string $uuid, string $secret, bool $includeRevoked = false): object
    {
        $device = DB::table('pos_offline_devices')->where($scope)->where('device_uuid', $uuid)
            ->when(! $includeRevoked, fn ($query) => $query->whereNull('revoked_at'))->first();
        if (! $device || ! hash_equals($device->secret_hash, hash('sha256', $secret))) {
            throw new PosSyncException('device_unauthorized', 'This device is not authorized for the selected counter.', 403);
        }

        return $device;
    }

    public function verify(object $device, string $uuid, string $source, ?array $bill = null, ?string $recoverySource = null): array
    {
        if ($source === 'online') {
            $sale = DB::table('pos_online_attempts as attempt')->join('sales_vouchers as sale', 'sale.id', '=', 'attempt.sales_voucher_id')
                ->where('attempt.transaction_uuid', $uuid)->where('attempt.business_id', $device->business_id)
                ->where('attempt.operator_id', $device->operator_id)->where('sale.business_id', $device->business_id)
                ->where('sale.branch_id', $device->branch_id)->where('sale.warehouse_id', $device->warehouse_id)
                ->first(['sale.id', 'sale.invoice_number']);

            return $sale ? [
                'state' => 'synced', 'transaction_uuid' => $uuid, 'sale_id' => (int) $sale->id, 'invoice_number' => $sale->invoice_number,
                'recorded_payments' => $this->recordedPayments((int) $sale->id),
            ] : $this->unconfirmed($device, $uuid);
        }

        if ($recoverySource !== null) {
            $this->assertReference($recoverySource, $bill['temporary_reference']);
        }
        $mapped = $this->mapping($device, $uuid)->first();
        if ($mapped) {
            $this->assertMappedDevice($device, $mapped, $recoverySource);
            if (! hash_equals($mapped->payload_hash, $this->billHash($bill))) {
                throw new PosSyncException('duplicate_payload', 'This UUID was already posted with different bill details.');
            }
        }

        return $mapped && $mapped->sales_voucher_id && $this->invoiceExists($device, (int) $mapped->sales_voucher_id)
            ? $this->official($mapped)
            : $this->unconfirmed($device, $uuid, $bill['temporary_reference'] ?? null, $recoverySource !== null);
    }

    public function post(object $device, string $uuid, array $bill, bool $manualRetry = false, ?string $recoverySource = null): array
    {
        $this->assertReference($recoverySource ?? $device->device_uuid, $bill['temporary_reference']);
        $hash = $this->billHash($bill);
        $attempt = [
            'device_id' => $device->id, 'business_id' => $device->business_id, 'operator_id' => $device->operator_id,
            'branch_id' => $device->branch_id, 'warehouse_id' => $device->warehouse_id,
            'transaction_uuid' => $uuid, 'temporary_reference' => $bill['temporary_reference'],
            'action' => $recoverySource !== null ? 'recovery' : ($manualRetry ? 'manual_retry' : 'submit'),
            'offline_created_at' => Carbon::parse($bill['created_at'])->utc(), 'attempted_at' => now(),
        ];
        $stockRows = $before = [];

        try {
            if ($device->revoked_at === null) {
                $this->accounting->prepareOfflineSalesPosting((int) $device->business_id);
            }

            return DB::transaction(function () use ($device, $uuid, $bill, $hash, $attempt, $recoverySource, &$stockRows, &$before) {
                $stockRows = $before = [];
                $registered = DB::table('pos_offline_devices')->where('id', $device->id)->lockForUpdate()->first();
                if (! $registered || $registered->revoked_at !== null) {
                    throw new PosSyncException('device_unauthorized', 'The device authorization was revoked.', 403);
                }
                if ($recoverySource !== null) {
                    PosOfflineRecovery::authorize($registered, $recoverySource, lock: true);
                }
                $mapping = $this->mapping($device, $uuid);
                $created = DB::table('pos_offline_sales')->insertOrIgnore([
                    'business_id' => $device->business_id, 'device_id' => $device->id, 'transaction_uuid' => $uuid,
                    'temporary_reference' => $bill['temporary_reference'], 'payload_hash' => $hash,
                    'offline_created_at' => Carbon::parse($bill['created_at'])->utc(), 'created_at' => now(),
                ]);
                if (! $created) {
                    $previous = $mapping->lockForUpdate()->first();
                    if (! $previous || ! hash_equals($previous->payload_hash, $hash)) {
                        throw new PosSyncException('duplicate_payload', 'This UUID or temporary reference has already been used with different bill details.');
                    }
                    $this->assertMappedDevice($device, $previous, $recoverySource);
                    $this->recordAttempt($attempt, 'duplicate', invoiceNumber: $previous->invoice_number);

                    return $this->official($previous);
                }

                // Reserve the UUID in the same namespace as online POS checkout.
                if (! $this->attempts->reserve($uuid, $device->business_id, $device->operator_id, hash('sha256', 'offline:'.$hash))) {
                    throw new PosSyncException('duplicate_payload', 'This UUID was already used by a checkout. Verify the original transaction.');
                }
                $payload = $this->checkedPayload($device, $bill, $stockRows);
                $before = $this->stockLevels($stockRows);
                $sale = $this->sales->create($payload);
                if ($sale->status !== 'approved' || (float) $sale->grand_total !== (float) $bill['grand_total']) {
                    throw new PosSyncException('total_mismatch', 'The posted result did not match the saved bill.');
                }
                $mapping->update(['sales_voucher_id' => $sale->id, 'invoice_number' => $sale->invoice_number]);
                $this->attempts->complete($uuid, $sale->id);
                $this->recordAttempt($attempt, 'posted', $before, $this->stockLevels($stockRows), invoiceNumber: $sale->invoice_number);

                return $this->official($mapping->first());
            }, 3);
        } catch (StockShortfallException $exception) {
            $details = $exception->stock;
            $key = $details['product_id'].':'.($details['product_variant_id'] ?? 0);
            $details += [
                'requested_quantity' => $stockRows[$key]['requested_quantity'] ?? $details['required_for_check'],
                'variant_sku' => $stockRows[$key]['variant_sku'] ?? null,
            ];
            $conflict = new PosSyncException('stock_conflict', $exception->getMessage(), 409, $details);
            $this->recordAttempt($attempt, 'conflict', $before, error: $conflict);
            throw $conflict;
        } catch (PosSyncException $exception) {
            $this->recordAttempt($attempt, $exception->status === 422 ? 'failed' : 'conflict', $before, error: $exception);
            throw $exception;
        } catch (ValidationException $exception) {
            $this->recordAttempt($attempt, 'failed', $before, error: new PosSyncException('validation', $exception->getMessage(), 422));
            throw $exception;
        } catch (\Throwable $exception) {
            try {
                $this->recordAttempt($attempt, 'failed', $before, error: new PosSyncException('posting_error', 'The posting transaction did not complete.', 500));
            } catch (\Throwable) {
                \Illuminate\Support\Facades\Log::error('Offline POS could not record a failed posting attempt.');
            }
            throw $exception;
        }
    }

    private function checkedPayload(object $device, array $bill, array &$stockRows): array
    {
        $data = $bill['payload'];
        if (isset($data['salesperson_id']) && (int) $data['salesperson_id'] !== (int) $device->operator_id) {
            throw new PosSyncException('salesperson_unauthorized', 'Offline sales must be attributed to the authenticated operator.', 422);
        }
        $data['salesperson_id'] = $device->operator_id;
        if ((int) $data['branch_id'] !== (int) $device->branch_id || (int) $data['warehouse_id'] !== (int) $device->warehouse_id) {
            throw new PosSyncException('scope_changed', 'The saved bill belongs to a different counter.', 403);
        }
        $branch = Branch::query()->where('business_id', $device->business_id)->where('status', 'active')->find($device->branch_id);
        if (! $branch || ! DB::table('warehouses')->where('business_id', $device->business_id)->where('branch_id', $branch->id)
            ->where('status', 'active')->where('id', $device->warehouse_id)->exists()) {
            throw new PosSyncException('scope_changed', 'The branch or warehouse is no longer available.', 403);
        }
        $customer = empty($data['customer_id']) ? null : Customer::query()->where('business_id', $device->business_id)
            ->where('status', 'active')->lockForUpdate()->find($data['customer_id']);
        if (! empty($data['customer_id']) && ! $customer) {
            throw new PosSyncException('customer_unavailable', 'The selected customer is no longer available.');
        }
        $stateId = $branch->state_id ?? null;
        if (! $stateId && Schema::hasTable('states')) {
            $state = $branch->state ?: DB::table('companies')->where('id', $device->business_id)->value('state');
            $stateId = $state ? DB::table('states')->where('name', $state)->value('id') : null;
        }
        $tax = $data['invoice_type'] === 'bill_of_supply'
            ? 'exempt'
            : $this->calculator->determineTaxType($stateId, $customer?->state_id);
        if ($data['tax_type'] !== $tax) {
            throw new PosSyncException('tax_conflict', 'The current place of supply does not match the saved tax treatment.');
        }

        $products = Product::query()->whereIn('id', array_column($data['items'], 'product_id'))
            ->where(fn ($query) => $query->where('business_id', $device->business_id)->orWhere('company_id', $device->business_id))
            ->where('status', 'active')->with(['unit', 'variantItems' => fn ($query) => $query->where('business_id', $device->business_id)])
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($data['items'] as &$item) {
            $product = $products->get($item['product_id']);
            if (! $product || ((! empty($item['product_variant_id']) || $product->variantItems->isNotEmpty())
                && ! $product->variantItems->contains('id', $item['product_variant_id'] ?? null))) {
                throw new PosSyncException('product_unavailable', 'A product or variant on this bill is no longer available.');
            }
            if (! empty($item['batch_id']) || ! empty($item['serials']) || $product->batch_required || VoucherSerialService::tracked($product)
                || in_array($product->tracking_type, ['batch', 'batch_expiry', 'batch_serial'], true)) {
                throw new PosSyncException('tracking_unsupported', 'A batch- or serial-tracked item requires online inventory validation.');
            }
            // A product has its own MRP; a fixed pack or a smaller-quantity rate row can print another.
            $pack = $item['pack_snapshot'] ?? null;
            $rows = SalePacks::clean($product->sale_packs);
            $fixed = $pack === null ? null : collect($rows)->first(fn ($row) => isset($row['pack_price']) && $row['quantity'] === (float) $pack['factor']);
            $mrps = $pack === null
                ? [(float) $product->mrp, ...array_map(fn ($row) => (float) ($row['mrp'] ?? 0), array_filter($rows, fn ($row) => ! isset($row['pack_price']) && isset($row['mrp'])))]
                : [(float) ($fixed['mrp'] ?? 0)];
            $billedMrp = isset($item['mrp']) ? (float) $item['mrp'] : null;
            $limit = $billedMrp ?? $mrps[0];
            $price = (float) ($pack['price'] ?? $item['selling_rate']);
            if (($pack !== null && $fixed === null)
                || ($limit > 0 && $price > $limit)
                || ($billedMrp !== null && ! in_array($billedMrp, $mrps, true))
                || (! empty($item['unit_id']) && (int) $item['unit_id'] !== (int) ProductUnit::id($product))
                || (string) ($item['hsn_code'] ?? '') !== (string) ($product->hsn_code ?: $product->hsn)) {
                throw new PosSyncException('product_changed', 'An item no longer matches its current unit, MRP, or HSN.');
            }
            if ($tax !== 'exempt' && ((float) ($item['gst_rate'] ?? -1) !== (float) $product->gst_rate
                || (float) ($item['cess_rate'] ?? 0) !== (float) $product->cess_rate
                || (bool) ($item['tax_inclusive'] ?? false) !== (bool) $product->tax_inclusive)) {
                throw new PosSyncException('tax_conflict', 'An item no longer matches its current GST, cess, or tax-inclusive setting.');
            }
            if ($tax === 'exempt' && ((float) $product->gst_rate > 0 || (float) $product->cess_rate > 0)) {
                throw new PosSyncException('tax_conflict', 'A bill of supply containing a currently taxable item requires online review.');
            }
            $item['gst_rate'] = (float) $product->gst_rate;
            $item['cess_rate'] = (float) $product->cess_rate;
            $item['tax_inclusive'] = (bool) $product->tax_inclusive;
            $item['mrp'] = $billedMrp ?? ($pack === null ? $product->mrp : null);
            $item['hsn_code'] = $product->hsn_code ?: $product->hsn;
            if ($product->product_type !== 'service' && $product->item_type !== 'non_stock' && (bool) ($product->track_inventory ?? true)) {
                $variant = $product->variantItems->firstWhere('id', $item['product_variant_id'] ?? null);
                $key = $product->id.':'.($variant?->id ?? 0);
                $stockRows[$key] ??= [
                    'business_id' => $device->business_id, 'branch_id' => $device->branch_id, 'warehouse_id' => $device->warehouse_id,
                    'product_id' => $product->id, 'product_variant_id' => $variant?->id, 'batch_id' => null,
                    'variant_sku' => $variant?->sku, 'requested_quantity' => 0.0,
                ];
                $stockRows[$key]['requested_quantity'] += (float) $item['quantity'] + (float) ($item['free_quantity'] ?? 0);
            }
        }
        unset($item);

        $data['payments'] ??= [];
        if ($data['payments'] && ! PaymentMethod::query()->where('type', 'cash')->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('business_id')->orWhere('business_id', $device->business_id))
            ->whereKey($data['payments'][0]['payment_method_id'])->exists()) {
            throw new PosSyncException('payment_unavailable', 'The saved cash payment method is no longer available.');
        }
        $totals = $this->calculator->calculateVoucherTotals($data);
        if ((float) $bill['grand_total'] !== (float) $totals['grand_total']) {
            throw new PosSyncException('total_mismatch', 'Laravel recalculated a different total. The saved bill requires review.');
        }
        if ($totals['balance_amount'] > 0 || ($totals['grand_total'] === 0.0 && $data['payments'])) {
            throw new PosSyncException('invalid_payment', 'The saved cash payment does not settle this bill.', 422);
        }

        return $data;
    }

    private function stockLevels(array $rows): array
    {
        return array_values(array_map(fn (array $row) => $row + [
            'saleable_on_hand' => round($this->stock->getCurrentStock($row), 3),
        ], $rows));
    }

    private function recordAttempt(
        array $attempt, string $outcome, array $before = [], array $after = [], ?PosSyncException $error = null, ?string $invoiceNumber = null,
    ): void {
        DB::table('pos_offline_stock_events')->insert($attempt + [
            'outcome' => $outcome, 'reason' => $error?->reason, 'message' => $error?->getMessage(),
            'invoice_number' => $invoiceNumber, 'recorded_at' => now(),
            'stock_before' => $before ? json_encode($before, JSON_THROW_ON_ERROR) : null,
            'stock_after' => $after ? json_encode($after, JSON_THROW_ON_ERROR) : null,
            'conflict' => $error?->details ? json_encode($error->details, JSON_THROW_ON_ERROR) : null,
        ]);
    }

    private function mapping(object $device, string $uuid)
    {
        return DB::table('pos_offline_sales')->where('business_id', $device->business_id)->where('transaction_uuid', $uuid);
    }

    private function billHash(?array $bill): string
    {
        return hash('sha256', json_encode($bill, JSON_THROW_ON_ERROR));
    }

    private function assertReference(string $sourceUuid, string $reference): void
    {
        $prefix = 'OFF-'.strtoupper(str_replace('-', '', $sourceUuid)).'-';
        if (! preg_match('/\A'.preg_quote($prefix, '/').'[0-9]{6,26}\z/', $reference)) {
            throw new PosSyncException('invalid_payload', 'The temporary reference does not belong to the original device.', 422);
        }
    }

    private function assertMappedDevice(object $device, object $mapping, ?string $recoverySource = null): void
    {
        if ((int) $mapping->device_id === (int) $device->id) {
            return;
        }
        if ($recoverySource !== null && DB::table('pos_offline_devices')->where(PosOfflineRecovery::scope($device))
            ->where('id', $mapping->device_id)->exists()) {
            $this->assertReference($recoverySource, $mapping->temporary_reference);

            return;
        }
        throw new PosSyncException('device_unauthorized', 'The transaction belongs to another device.', 403);
    }

    private function official(object $mapping): array
    {
        return [
            'state' => 'synced', 'transaction_uuid' => $mapping->transaction_uuid,
            'temporary_reference' => $mapping->temporary_reference,
            'sale_id' => (int) $mapping->sales_voucher_id, 'invoice_number' => $mapping->invoice_number,
            'recorded_payments' => $this->recordedPayments((int) $mapping->sales_voucher_id),
        ];
    }

    private function invoiceExists(object $device, int $saleId): bool
    {
        return DB::table('sales_vouchers')->where('id', $saleId)->where('business_id', $device->business_id)
            ->where('branch_id', $device->branch_id)->where('warehouse_id', $device->warehouse_id)->exists();
    }

    private function recordedPayments(int $saleId): array
    {
        return DB::table('sales_payments')->where('sales_voucher_id', $saleId)->orderBy('id')
            ->get(['payment_method_id', 'amount'])->all();
    }

    private function unconfirmed(object $device, string $uuid, ?string $reference = null, bool $recovering = false): array
    {
        $events = DB::table('pos_offline_stock_events')->where('business_id', $device->business_id)
            ->whereNotNull('invoice_number');
        $records = DB::table('pos_offline_sales')->where('business_id', $device->business_id);
        if ($recovering) {
            $scopeDevices = DB::table('pos_offline_devices')->where(PosOfflineRecovery::scope($device))->select('id');
            $events->whereIn('device_id', clone $scopeDevices);
            $records->whereIn('device_id', $scopeDevices);
        } else {
            $events->where('device_id', $device->id);
            $records->where('device_id', $device->id);
        }
        $linked = DB::table('pos_online_attempts')->where('business_id', $device->business_id)
            ->where('operator_id', $device->operator_id)->where('transaction_uuid', $uuid)->exists();
        $evidence = $events->where(function ($query) use ($uuid, $reference) {
            $query->where('transaction_uuid', $uuid);
            if ($reference !== null) {
                $query->orWhere('temporary_reference', $reference);
            }
        })->exists();
        $referenceUsed = $reference !== null && $records->where('temporary_reference', $reference)->exists();

        return [
            'state' => 'unknown', 'transaction_uuid' => $uuid,
            'reconciliation' => $linked || $evidence || $referenceUsed ? 'manual_review' : 'not_found',
        ];
    }
}
