<?php

namespace App\Services;

use App\Http\Controllers\AppController;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductPurchasePrice;
use App\Models\ProductVariantItem;
use App\Models\PurchaseVoucher;
use App\Models\Supplier;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use App\Models\GoodsReceipt;

class PurchaseService
{
    private PurchaseCalculationService $calculator;
    private StockService $stock;

    private bool $editing = false;

    public function __construct(PurchaseCalculationService $calculator, StockService $stock)
    {
        $this->calculator = $calculator;
        $this->stock = $stock;
    }

    public function list(array $filters = [])
    {
        $businessId = AppController::businessId();
        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 100);

        return PurchaseVoucher::query()
            ->with(['supplier', 'branch', 'warehouse', 'creator'])
            ->where('business_id', $businessId)
            ->when(!empty($filters['date_from']), fn (Builder $q) => $q->whereDate('purchase_date', '>=', $filters['date_from']))
            ->when(!empty($filters['date_to']), fn (Builder $q) => $q->whereDate('purchase_date', '<=', $filters['date_to']))
            ->when(!empty($filters['supplier_id']), fn (Builder $q) => $q->where('supplier_id', $filters['supplier_id']))
            ->when(!empty($filters['branch_id']), fn (Builder $q) => $q->where('branch_id', $filters['branch_id']))
            ->when(!empty($filters['warehouse_id']), fn (Builder $q) => $q->where('warehouse_id', $filters['warehouse_id']))
            // "due" = posted bills that still have a balance (same rule as the dashboard's pending list).
            ->when(($filters['payment_status'] ?? '') === 'due', fn (Builder $q) => $q->whereIn('status', ['approved', 'confirmed', 'posted', 'completed'])->where('balance_amount', '>', 0))
            ->when(!empty($filters['payment_status']) && $filters['payment_status'] !== 'due', fn (Builder $q) => $q->where('payment_status', $filters['payment_status']))
            ->when(($filters['date'] ?? null) === 'today', fn (Builder $q) => $q->whereDate('purchase_date', now()->toDateString()))
            ->when(($filters['status'] ?? '') === 'posted', fn (Builder $q) => $q->whereIn('status', ['approved', 'confirmed', 'posted', 'completed']))
            ->when(!empty($filters['status']) && $filters['status'] !== 'posted', fn (Builder $q) => $q->where('status', $filters['status']))
            ->when(!empty($filters['purchase_type']), fn (Builder $q) => $q->where('purchase_type', $filters['purchase_type']))
            ->when(!empty($filters['tax_type']), fn (Builder $q) => $q->where('tax_type', $filters['tax_type']))
            ->when(($filters['status'] ?? '') !== 'reversed', fn (Builder $q) => $q->where('voucher_number', 'not like', '%-R_%'))
            ->when(!empty($filters['q']), function (Builder $q) use ($filters) {
                $term = '%' . trim($filters['q']) . '%';
                // The name is matched word by word, ignoring dots and commas: "DR RAM JI" finds "Dr. Ram Ji".
                $words = preg_split('/[^\p{L}\p{N}]+/u', trim($filters['q']), -1, PREG_SPLIT_NO_EMPTY);
                $nameHasWords = function (Builder $n, string $column) use ($words) {
                    $n->where(function (Builder $all) use ($words, $column) {
                        foreach ($words as $word) {
                            $all->where($column, 'like', '%' . $word . '%');
                        }
                    });
                };
                // The supplier's name, code, mobile number or GSTIN also finds the bill.
                $q->where(fn (Builder $w) => $w->where('voucher_number', 'like', $term)->orWhere('supplier_invoice_number', 'like', $term)
                    ->orWhereHas('supplier', fn (Builder $s) => $s->where(function (Builder $n) use ($term, $words, $nameHasWords) {
                        $n->where('supplier_code', 'like', $term)->orWhere('mobile', 'like', $term)->orWhere('gstin', 'like', $term);
                        if ($words) {
                            $n->orWhere(fn (Builder $x) => $nameHasWords($x, 'supplier_name'))->orWhere(fn (Builder $x) => $nameHasWords($x, 'name'));
                        }
                    })));
            })
            ->latest('id')
            ->paginate($perPage);
    }

    /** @param int|null $replacing The bill this one is the edited version of. */
    public function create(array $data, ?string $voucherNumber = null, ?int $replacing = null): PurchaseVoucher
    {
        return DB::transaction(function () use ($data, $voucherNumber, $replacing) {
            $businessId = AppController::businessId();
            $this->validateOwnership($businessId, $data);
            $totals = $this->calculator->calculateVoucherTotals($data);
            $this->calculator->validatePurchaseTotals($totals);
            $status = $data['status'];

            $voucher = PurchaseVoucher::query()->create($this->voucherAttributes($businessId, $data, $totals, [
                'voucher_number' => $voucherNumber ?? $this->nextVoucherNumber($businessId),
                'status' => 'draft',
                'created_by' => Auth::id(),
            ]));

            $this->syncItems($voucher, $totals['items']);

            if ($replacing) {
                app(StockDocumentService::class)->move(GoodsReceipt::class, $replacing, $voucher->id);
            } elseif (!empty($data['goods_receipt_id'])) {
                app(StockDocumentService::class)->attach($voucher, GoodsReceipt::class, (int) $data['goods_receipt_id']);
            }

            if (in_array($status, ['confirmed', 'approved'], true)) {
                $this->post($voucher, $status);
            }

            AuditLogger::record([
                'module_name' => 'Purchase',
                'record_id' => $voucher->id,
                'action_type' => 'Create',
                'business_id' => $businessId,
                'summary' => 'Purchase voucher created',
            ]);

            return $this->fresh($voucher);
        });
    }

    public function update(PurchaseVoucher $voucher, array $data): PurchaseVoucher
    {
        return DB::transaction(function () use ($voucher, $data) {
            $this->assertBusiness($voucher);

            // A cancelled purchase was never posted; the controller lets only an admin reopen it.
            if (!in_array($voucher->status, ['draft', 'cancelled'], true)) {
                throw ValidationException::withMessages(['status' => 'Only draft purchases can be edited.']);
            }

            $businessId = AppController::businessId();
            $this->validateOwnership($businessId, $data);
            $totals = $this->calculator->calculateVoucherTotals($data);
            $this->calculator->validatePurchaseTotals($totals);
            $status = $data['status'];

            // A cancelled bill that is saved again becomes a draft.
            $voucher->update($this->voucherAttributes($businessId, $data, $totals, ['status' => 'draft']));
            $voucher->items()->delete();
            $this->syncItems($voucher, $totals['items']);

            if (in_array($status, ['confirmed', 'approved'], true)) {
                $this->post($voucher, $status);
            }

            return $this->fresh($voucher);
        });
    }

    /**
     * Edit a posted purchase in one step (Tally-style). Atomically: the old posting (stock + accounts) is reversed,
     * the old row is archived as "<no>-R<n>", and the corrected voucher is posted again under the SAME voucher number.
     * Any failure rolls everything back, so the original purchase is never left half-edited.
     */
    public function updatePosted(PurchaseVoucher $voucher, array $data, bool $isAdmin = false): PurchaseVoucher
    {
        return DB::transaction(function () use ($voucher, $data, $isAdmin) {
            $this->assertBusiness($voucher);
            $voucher = PurchaseVoucher::query()->whereKey($voucher->id)->lockForUpdate()->firstOrFail();
            $edits = app(VoucherEditService::class);
            $wasPosted = in_array($voucher->status, ['confirmed', 'approved'], true);

            if (!$wasPosted && $voucher->status !== 'reversed') {
                throw ValidationException::withMessages(['status' => 'Only draft or posted purchases can be edited.']);
            }
            if (!$wasPosted) {
                $edits->assertAdmin($isAdmin, 'Only an admin can edit a reversed purchase.');
                $this->assertNotReplaced($voucher);
            }
            $edits->assertNotArchived($voucher->voucher_number);
            if (!in_array($data['status'], ['confirmed', 'approved'], true)) {
                throw ValidationException::withMessages(['status' => 'A posted purchase is saved as posted. Use Save Changes.']);
            }
            if (Schema::hasTable('purchase_return_vouchers') && DB::table('purchase_return_vouchers')->where('business_id', $voucher->business_id)->where('purchase_voucher_id', $voucher->id)->whereNotIn('status', ['cancelled', 'reversed'])->exists()) {
                throw ValidationException::withMessages(['status' => 'A purchase return exists for this bill. Cancel or reverse that return first, then edit the bill.']);
            }

            $businessId = (int) $voucher->business_id;
            $this->validateOwnership($businessId, $data);
            $totals = $this->calculator->calculateVoucherTotals($data);

            // Money paid through separate payment vouchers stays with the bill; only the rest is posted with it.
            $settled = $edits->settledAmount($businessId, PurchaseVoucher::class, $voucher->id);
            if ($settled > 0) {
                $edits->assertAdmin($isAdmin, 'A payment voucher is recorded against this bill. Only an admin can edit it.');
                if ((int) $data['supplier_id'] !== (int) $voucher->supplier_id) {
                    throw ValidationException::withMessages(['supplier_id' => 'A payment to this supplier is recorded against the bill, so the supplier cannot be changed. Reverse the payment first.']);
                }
                if ($data['purchase_type'] !== 'credit') {
                    throw ValidationException::withMessages(['purchase_type' => 'Keep this bill as Credit: a payment voucher is recorded against it.']);
                }
                if ($settled > (float) $totals['grand_total'] + VoucherEditService::ROUND_OFF_TOLERANCE) {
                    throw ValidationException::withMessages(['paid_amount' => 'Rs. ' . number_format($settled, 2) . ' is already paid on this bill, more than the new total. Reverse the payment first or correct the items.']);
                }
                $data['paid_amount'] = round(max(0, min((float) ($data['paid_amount'] ?? 0), (float) $totals['grand_total']) - $settled), 2);
                $totals = $this->calculator->calculateVoucherTotals($data);
            }
            $this->calculator->validatePurchaseTotals($totals);

            $number = $voucher->voucher_number;
            $createdBy = $voucher->created_by;
            $status = $voucher->status === 'confirmed' ? 'confirmed' : 'approved';

            if ($wasPosted) {
                // An edit keeps the bill's goods receipt; it is not given back in between.
                $this->editing = true;
                try {
                    $this->reverse($voucher, 'Edited: ' . $number);
                } finally {
                    $this->editing = false;
                }
                $voucher->refresh();
            }
            $voucher->update(['voucher_number' => $number . $edits->archiveSuffix(PurchaseVoucher::class, $businessId, 'voucher_number', $number)]);

            $new = $this->create(array_merge($data, ['status' => $status]), $number, $voucher->id);
            $new->update(['created_by' => $createdBy]);
            NetworkService::moveImport($voucher->id, $new->id);
            if ($settled > 0) {
                $edits->applySettlement($new, PurchaseVoucher::class, $voucher->id, $settled);
            }

            AuditLogger::record([
                'module_name' => 'Purchase', 'record_id' => $new->id, 'action_type' => 'Update', 'business_id' => $businessId,
                'summary' => "Posted purchase {$number} edited (previous version archived as {$voucher->voucher_number})",
            ]);

            return $this->fresh($new);
        });
    }

    /** A reversed bill may already be entered again (Copy or the old edit); posting it too would count it twice. */
    private function assertNotReplaced(PurchaseVoucher $voucher): void
    {
        $same = PurchaseVoucher::query()->where('business_id', $voucher->business_id)->where('id', '!=', $voucher->id)
            ->where('supplier_id', $voucher->supplier_id)->whereNotIn('status', ['cancelled', 'reversed'])
            ->where(function (Builder $q) use ($voucher) {
                if (filled($voucher->supplier_invoice_number)) {
                    $q->where('supplier_invoice_number', $voucher->supplier_invoice_number);
                } else {
                    $q->whereDate('purchase_date', $voucher->purchase_date)->where('grand_total', $voucher->grand_total);
                }
            })->value('voucher_number');

        if ($same) {
            throw ValidationException::withMessages(['status' => "This bill is already entered again as {$same}. Edit that purchase instead."]);
        }
    }

    public function formFromReceipt(int $receiptId): array
    {
        $receipt = DB::transaction(fn () => app(StockDocumentService::class)->billable(GoodsReceipt::class, $receiptId));
        $receipt->load(['items.product', 'items.orderItem', 'supplier']);
        $state = $this->businessStateId((int) $receipt->business_id);

        $items = $receipt->items->map(function ($item) {
            $accepted = max(0, round((float) $item->received_quantity - (float) $item->rejected_quantity - (float) $item->damaged_quantity, 3));
            $product = $item->product;
            if ($accepted <= 0 || !$product) {
                return null;
            }

            return [
                'product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku,
                'hsn_code' => (string) ($product->hsn_code ?: $product->hsn), 'product_hsn' => (string) ($product->hsn_code ?: $product->hsn),
                'unit' => $product->getRawOriginal('unit'), 'unit_id' => $product->unit_id,
                'tracking_type' => $product->tracking_type ?: 'none', 'batch_required' => (bool) $product->batch_required, 'expiry_required' => (bool) $product->expiry_required,
                'product_variant_id' => $item->product_variant_id ?: '', 'batch_id' => $item->batch_id ?: '', 'variants' => [],
                'quantity' => $accepted, 'free_quantity' => 0,
                'purchase_rate' => (float) ($item->orderItem?->purchase_rate ?: $item->unit_cost ?: $product->cost_price ?: $product->purchase_price),
                'tax_inclusive' => false, 'discount_type' => '', 'discount_value' => 0,
                'gst_rate' => (float) $product->gst_rate, 'cess_rate' => (float) $product->cess_rate,
                'selling_price' => (float) ($product->selling_price ?: $product->sale_price), 'mrp' => (float) $product->mrp > 0 ? (float) $product->mrp : '',
                'batch_number' => (string) $item->batch_number,
                'manufacturing_date' => $item->manufacturing_date ? substr((string) $item->manufacturing_date, 0, 10) : '',
                'expiry_date' => $item->expiry_date ? substr((string) $item->expiry_date, 0, 10) : '',
                'warehouse_location' => (string) $item->warehouse_location, 'remarks' => '',
            ];
        })->filter()->values();

        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['document' => 'No accepted quantity on this goods receipt.']);
        }

        return [
            'goods_receipt_id' => $receipt->id, 'grn_number' => $receipt->grn_number,
            'supplier_id' => $receipt->supplier_id, 'branch_id' => $receipt->branch_id, 'warehouse_id' => $receipt->warehouse_id,
            'supplier_invoice_number' => (string) $receipt->supplier_invoice_number,
            'purchase_date' => $receipt->receipt_date->format('Y-m-d'),
            'tax_type' => $state && $receipt->supplier?->state_id && (int) $receipt->supplier->state_id !== $state ? 'interstate' : 'intrastate',
            'items' => $items,
        ];
    }

    public function duplicate(PurchaseVoucher $voucher): PurchaseVoucher
    {
        return DB::transaction(function () use ($voucher) {
            $this->assertBusiness($voucher);
            $copy = $voucher->replicate();
            $copy->voucher_number = $this->nextVoucherNumber($voucher->business_id);
            $copy->supplier_invoice_number = null;
            $copy->status = 'draft';
            $copy->paid_amount = 0;
            $copy->balance_amount = $voucher->grand_total;
            $copy->payment_status = 'unpaid';
            $copy->approved_by = null;
            $copy->approved_at = null;
            $copy->created_by = Auth::id();
            $copy->save();

            foreach ($voucher->items as $item) {
                $copy->items()->create($item->replicate()->toArray());
            }

            return $this->fresh($copy);
        });
    }

    public function post(PurchaseVoucher $voucher, string $status = 'approved'): PurchaseVoucher
    {
        return DB::transaction(function () use ($voucher, $status) {
            $this->assertBusiness($voucher);
            $voucher = PurchaseVoucher::query()->whereKey($voucher->id)->lockForUpdate()->firstOrFail();

            // Drafts saved before the date check can still carry such a year.
            if ($voucher->purchase_date && $voucher->purchase_date->year < 2000) {
                throw ValidationException::withMessages(['purchase_date' => 'Purchase Date has a wrong year. Open the draft, write the full year (for example 2026) and post it.']);
            }

            if ($this->hasStockPosting($voucher)) {
                throw ValidationException::withMessages(['status' => 'Stock ledger already posted for this purchase.']);
            }

            $voucher->load(['items.product']);
            $documents = app(StockDocumentService::class);
            $documents->beforePosting($voucher);

            foreach ($voucher->items as $item) {
                $batchId = $this->batchIdForItem($voucher, $item);
                $stockQuantity = (float) $item->quantity + (float) $item->free_quantity;

                $this->stock->increaseStock([
                    'business_id' => $voucher->business_id,
                    'branch_id' => $voucher->branch_id,
                    'warehouse_id' => $voucher->warehouse_id,
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'batch_id' => $batchId,
                    'transaction_type' => 'purchase',
                    'reference_type' => PurchaseVoucher::class,
                    'reference_id' => $voucher->id,
                    'quantity' => $stockQuantity,
                    'unit_cost' => $item->netRate(),
                    'transaction_date' => $voucher->purchase_date,
                    'remarks' => 'Purchase ' . $voucher->voucher_number,
                ]);

                ProductPurchasePrice::query()->create([
                    'business_id' => $voucher->business_id,
                    'product_id' => $item->product_id,
                    'supplier_id' => $voucher->supplier_id,
                    'purchase_id' => $voucher->id,
                    'purchase_item_id' => $item->id,
                    'batch_id' => $batchId,
                    'unit_cost' => $item->netRate(),
                    'tax_amount' => (float) $item->cgst_amount + (float) $item->sgst_amount + (float) $item->igst_amount + (float) $item->cess_amount,
                    'landed_cost' => $item->line_total / max((float) $item->quantity, 1),
                    'quantity' => $stockQuantity,
                    'purchase_date' => $voucher->purchase_date,
                ]);
            }

            // After the bill's own entry, so batch stock is never short in between.
            $documents->release($voucher);

            $voucher->update([
                'status' => $status === 'confirmed' ? 'confirmed' : 'approved',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
            ]);

            if (\Illuminate\Support\Facades\Schema::hasTable('journal_vouchers')) {
                app(AccountingPostingService::class)->postPurchaseVoucher($voucher->fresh(['items']));
            }

            return $this->fresh($voucher);
        });
    }

    public function cancel(PurchaseVoucher $voucher): PurchaseVoucher
    {
        $this->assertBusiness($voucher);

        if ($voucher->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Only draft purchases can be cancelled.']);
        }

        $voucher->update(['status' => 'cancelled']);
        app(StockDocumentService::class)->unlink(GoodsReceipt::class, $voucher->id);

        return $this->fresh($voucher);
    }

    public function reverse(PurchaseVoucher $voucher, ?string $remarks = null): PurchaseVoucher
    {
        return DB::transaction(function () use ($voucher, $remarks) {
            $this->assertBusiness($voucher);

            if (!in_array($voucher->status, ['confirmed', 'approved'], true)) {
                throw ValidationException::withMessages(['status' => 'Only posted purchases can be reversed.']);
            }

            $this->stock->reverseTransaction(PurchaseVoucher::class, $voucher->id, $remarks ?: 'Purchase reversal');
            if (\Illuminate\Support\Facades\Schema::hasTable('journal_vouchers')) app(AccountingPostingService::class)->reverseSourceJournals(PurchaseVoucher::class, $voucher->id, $remarks ?: 'Purchase reversal');
            $voucher->update(['status' => 'reversed']);
            if (!$this->editing) {
                app(StockDocumentService::class)->restore($voucher);
            }

            return $this->fresh($voucher);
        });
    }

    /** Edit a posted purchase: reverse it (stock + accounts) and return an editable draft copy with the same items. */
    public function revise(PurchaseVoucher $voucher, ?string $remarks = null): PurchaseVoucher
    {
        return DB::transaction(function () use ($voucher, $remarks) {
            $supplierInvoice = $voucher->supplier_invoice_number;
            $this->reverse($voucher, $remarks ?: 'Edited: reversed for correction');
            $copy = $this->duplicate($voucher->fresh());
            $copy->update(['supplier_invoice_number' => $supplierInvoice]);
            NetworkService::moveImport($voucher->id, $copy->id);

            return $this->fresh($copy);
        });
    }

    public function references(): array
    {
        $businessId = AppController::businessId();

        return [
            'suppliers' => $this->suppliersWithDue($businessId),
            'filter_suppliers' => $this->filterSuppliers($businessId),
            'business_state_id' => $this->businessStateId($businessId),
            'branches' => Branch::query()->where('business_id', $businessId)->where('status', 'active')->orderBy('name')->get(['id', 'name', 'code']),
            'warehouses' => Warehouse::query()->where('business_id', $businessId)->where('status', 'active')->orderBy('name')->get(['id', 'branch_id', 'name', 'code']),
            'states' => $this->states(),
            'cities' => $this->cities(),
        ];
    }

    /**
     * Suppliers for the list's filter: every active supplier, plus any inactive one that still has bills,
     * so old bills can be found by their supplier. The code tells two suppliers of the same name apart.
     */
    private function filterSuppliers(int $businessId)
    {
        return Supplier::query()->where('business_id', $businessId)
            ->where(fn (Builder $q) => $q->where('status', 'active')
                ->orWhereIn('id', PurchaseVoucher::query()->where('business_id', $businessId)->whereNotNull('supplier_id')->select('supplier_id')))
            ->get(['id', 'supplier_code', 'supplier_name', 'name', 'status'])
            ->map(fn (Supplier $supplier) => [
                'id' => $supplier->id,
                'supplier_name' => trim((string) ($supplier->supplier_name ?: $supplier->name)) ?: ('Supplier #' . $supplier->id),
                'picker_note' => trim(($supplier->supplier_code ?: '') . ($supplier->status !== 'active' ? '  •  inactive' : '')),
            ])
            ->sortBy('supplier_name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /** Active suppliers with what is still to be paid on their posted bills (shown while picking the supplier). */
    private function suppliersWithDue(int $businessId)
    {
        $due = PurchaseVoucher::query()->where('business_id', $businessId)->whereIn('status', ['approved', 'confirmed', 'posted', 'completed'])
            ->where('balance_amount', '>', 0)->groupBy('supplier_id')->selectRaw('supplier_id, SUM(balance_amount) as due')->pluck('due', 'supplier_id');

        return Supplier::query()->where('business_id', $businessId)->where('status', 'active')->orderBy('supplier_name')
            ->get(['id', 'supplier_code', 'supplier_name', 'name', 'state_id', 'credit_days', 'mobile', 'gstin'])
            ->map(function (Supplier $supplier) use ($due) {
                $amount = round((float) ($due[$supplier->id] ?? 0), 2);
                $supplier->setAttribute('due', $amount);
                $supplier->setAttribute('picker_note', trim(($supplier->mobile ?: '') . ($amount > 0 ? '  •  To pay Rs. ' . number_format($amount, 2) : '')));

                return $supplier;
            });
    }

    private function businessStateId(int $businessId): ?int
    {
        if (!Schema::hasTable('companies') || !Schema::hasTable('states') || !Schema::hasColumn('companies', 'state')) {
            return null;
        }
        $state = DB::table('companies')->where('id', $businessId)->value('state');
        $id = $state ? DB::table('states')->where('name', $state)->value('id') : null;

        return $id ? (int) $id : null;
    }

    public function searchProducts(string $search)
    {
        $businessId = AppController::businessId();
        $search = trim($search);
        if ($search === '') {
            return collect();
        }
        $productId = null;

        if (preg_match('/^id:(\d+)$/', trim($search), $matches)) {
            $productId = (int) $matches[1];
        }

        return Product::query()
            ->with(['variantItems' => fn ($q) => $q->where('business_id', $businessId), 'batches' => fn ($q) => $q->where('business_id', $businessId)->where('status', 'active')->orderBy('batch_no')])
            ->where(function (Builder $q) use ($businessId) {
                $q->where('business_id', $businessId)->orWhere(fn (Builder $legacy) => $legacy->whereNull('business_id')->where('company_id', $businessId));
            })
            ->where('product_type', 'goods')
            ->where('item_type', 'stock')
            ->where('status', 'active')
            ->where(function (Builder $q) use ($search, $productId) {
                if ($productId) {
                    $q->where('id', $productId);

                    return;
                }

                if (mb_strlen($search) < 2) {
                    $q->where('sku', $search)->orWhere('primary_barcode', $search)->orWhere('barcode', $search);

                    return;
                }

                $q->where('name', 'like', '%' . $search . '%')
                  ->orWhere('short_name', 'like', '%' . $search . '%')
                  ->orWhere('barcode', 'like', '%' . $search . '%')
                  ->orWhere('sku', 'like', '%' . $search . '%')
                  ->orWhere('primary_barcode', 'like', '%' . $search . '%')
                  ->orWhereHas('barcodes', fn (Builder $barcodeQuery) => $barcodeQuery->where('barcode', 'like', '%' . $search . '%'));
                \App\Support\ProductSearch::orWords($q, $search);
            })
            ->tap(fn ($q) => \App\Support\ProductSearch::order($q, $search))
            ->limit(\App\Support\ProductSearch::LIMIT)
            ->get()
            ->map(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'barcode' => $product->primary_barcode ?: $product->barcode,
                'current_stock' => (float) $product->current_stock,
                'unit_id' => $product->unit_id,
                'unit' => $product->getRawOriginal('unit') ?: 'PCS',
                'pack' => \App\Support\PackPurchase::of($product),
                'hsn_code' => (string) ($product->hsn_code ?: $product->hsn),
                'gst_rate' => (float) $product->gst_rate,
                'cess_rate' => (float) $product->cess_rate,
                'purchase_rate' => (float) ($product->cost_price ?: $product->purchase_price ?: $product->default_purchase_price),
                'selling_price' => (float) ($product->selling_price ?: $product->sale_price),
                'mrp' => $product->mrp !== null ? (float) $product->mrp : null,
                'minimum_stock' => (float) ($product->minimum_stock ?: 0),
                'reorder_stock' => (float) ($product->reorder_stock ?: $product->reorder_level ?: 0),
                'maximum_stock' => (float) ($product->maximum_stock ?: 0),
                'suggested_purchase_quantity' => (float) ($product->reorder_stock ?: $product->maximum_stock ?: $product->minimum_stock ?: 1),
                'tracking_type' => $product->tracking_type ?: 'none',
                'batch_required' => (bool) $product->batch_required,
                'expiry_required' => (bool) $product->expiry_required,
                'variants' => $product->variantItems->map(fn (ProductVariantItem $variant) => [
                    'id' => $variant->id,
                    'sku' => $variant->sku,
                    'barcode' => $variant->barcode,
                ])->values(),
                'batches' => $product->batches->map(fn (ProductBatch $batch) => [
                    'id' => $batch->id,
                    'batch_no' => $batch->batch_no ?: $batch->batch_number,
                    'expiry_date' => optional($batch->expiry_date)->format('Y-m-d'),
                ])->values(),
            ]);
    }

    public function present(PurchaseVoucher $voucher): array
    {
        return [
            'id' => $voucher->id,
            'voucher_number' => $voucher->voucher_number,
            'purchase_date' => optional($voucher->purchase_date)->format('Y-m-d'),
            'supplier_id' => $voucher->supplier_id,
            'supplier' => optional($voucher->supplier)->supplier_name ?: optional($voucher->supplier)->name,
            'branch_id' => $voucher->branch_id,
            'branch' => optional($voucher->branch)->name,
            'warehouse_id' => $voucher->warehouse_id,
            'warehouse' => optional($voucher->warehouse)->name,
            'supplier_invoice_number' => $voucher->supplier_invoice_number,
            'supplier_invoice_date' => optional($voucher->supplier_invoice_date)->format('Y-m-d'),
            'due_date' => optional($voucher->due_date)->format('Y-m-d'),
            'purchase_type' => $voucher->purchase_type,
            'tax_type' => $voucher->tax_type,
            'subtotal' => (float) $voucher->subtotal,
            'discount_type' => $voucher->discount_type === 'fixed' ? 'amount' : $voucher->discount_type,
            'discount_value' => (float) $voucher->discount_value,
            'discount_amount' => (float) $voucher->discount_amount,
            'taxable_amount' => (float) $voucher->taxable_amount,
            'cgst_amount' => (float) $voucher->cgst_amount,
            'sgst_amount' => (float) $voucher->sgst_amount,
            'igst_amount' => (float) $voucher->igst_amount,
            'cess_amount' => (float) $voucher->cess_amount,
            'round_off' => (float) $voucher->round_off,
            'grand_total' => (float) $voucher->grand_total,
            'paid_amount' => (float) $voucher->paid_amount,
            'balance_amount' => (float) $voucher->balance_amount,
            'other_charges' => (float) $voucher->other_charges,
            'other_charges_gst_rate' => (float) $voucher->other_charges_gst_rate,
            'payment_status' => $voucher->payment_status,
            'status' => $voucher->status,
            'settled_amount' => app(VoucherEditService::class)->settledAmount((int) $voucher->business_id, PurchaseVoucher::class, $voucher->id),
            'created_by' => optional($voucher->creator)->name,
            'remarks' => $voucher->remarks,
            'items' => $voucher->items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product' => optional($item->product)->name,
                'hsn_code' => (string) $item->hsn_code_snapshot,
                'product_hsn' => (string) (optional($item->product)->hsn_code ?: optional($item->product)->hsn),
                'product_variant_id' => $item->product_variant_id,
                'batch_id' => $item->batch_id,
                'quantity' => (float) $item->quantity,
                'free_quantity' => (float) $item->free_quantity,
                'unit_id' => $item->unit_id,
                'purchase_rate' => (float) $item->purchase_rate,
                'tax_inclusive' => (bool) $item->tax_inclusive,
                'sku' => optional($item->product)->sku,
                'unit' => optional($item->product)->getRawOriginal('unit'),
                'batch_required' => (bool) optional($item->product)->batch_required,
                'expiry_required' => (bool) optional($item->product)->expiry_required,
                'tracking_type' => optional($item->product)->tracking_type ?: 'none',
                'selling_price' => $item->selling_price !== null ? (float) $item->selling_price : null,
                'mrp' => $item->mrp !== null ? (float) $item->mrp : null,
                'discount_type' => $item->discount_type === 'fixed' ? 'amount' : $item->discount_type,
                'discount_value' => (float) $item->discount_value,
                'gst_rate' => (float) $item->gst_rate,
                'cess_rate' => (float) $item->cess_rate,
                'taxable_amount' => (float) $item->taxable_amount,
                'line_total' => (float) $item->line_total,
                'batch_number' => $item->batch_number,
                'manufacturing_date' => optional($item->manufacturing_date)->format('Y-m-d'),
                'expiry_date' => optional($item->expiry_date)->format('Y-m-d'),
                'warehouse_location' => $item->warehouse_location,
                'remarks' => $item->remarks,
            ])->values(),
        ];
    }

    private function voucherAttributes(int $businessId, array $data, array $totals, array $extra = []): array
    {
        // A cash purchase is settled in full at entry time.
        if (($data['purchase_type'] ?? '') === 'cash') {
            $totals['paid_amount'] = $totals['grand_total'];
            $totals['balance_amount'] = 0;
            $totals['payment_status'] = 'paid';
        }

        return array_merge([
            'business_id' => $businessId,
            'branch_id' => $data['branch_id'] ?? null,
            'warehouse_id' => $data['warehouse_id'] ?? null,
            'supplier_id' => $data['supplier_id'],
            'supplier_invoice_number' => $data['supplier_invoice_number'] ?? null,
            'purchase_date' => $data['purchase_date'],
            'supplier_invoice_date' => $data['supplier_invoice_date'] ?? null,
            'due_date' => $data['due_date'] ?? null,
            'purchase_type' => $data['purchase_type'],
            'tax_type' => $data['tax_type'],
            'discount_type' => $data['discount_type'] ?? null,
            'discount_value' => $data['discount_value'] ?? 0,
            'other_charges' => $totals['other_charges'] ?? 0,
            'other_charges_gst_rate' => $data['other_charges_gst_rate'] ?? 0,
            'subtotal' => $totals['subtotal'],
            'discount_amount' => $totals['discount_amount'],
            'taxable_amount' => $totals['taxable_amount'],
            'cgst_amount' => $totals['cgst_amount'],
            'sgst_amount' => $totals['sgst_amount'],
            'igst_amount' => $totals['igst_amount'],
            'cess_amount' => $totals['cess_amount'],
            'round_off' => $totals['round_off'],
            'grand_total' => $totals['grand_total'],
            'paid_amount' => $totals['paid_amount'],
            'balance_amount' => $totals['balance_amount'],
            'payment_status' => $totals['payment_status'],
            'remarks' => $data['remarks'] ?? null,
        ], $extra);
    }

    private function syncItems(PurchaseVoucher $voucher, array $items): void
    {
        foreach ($items as $item) {
            $product = Product::query()->with(['hsn', 'hsnMaster', 'hsnTaxRate'])->findOrFail($item['product_id']);
            $productHsn = $product->hsnMaster ?: $product->hsn;
            $taxRule = $product->hsnTaxRate;
            // The supplier's bill may carry a different code from the product: this line keeps what was entered.
            $productCode = (string) ($product->hsn_code ?: $product->hsn ?: optional($productHsn)->hsn_code);
            $code = trim((string) ($item['hsn_code'] ?? '')) ?: $productCode;
            $changed = $code !== $productCode;
            if ($changed) {
                $taxRule = null;
            }

            $voucher->items()->create([
                'product_id' => $product->id,
                'product_variant_id' => $item['product_variant_id'] ?? null,
                'batch_id' => $item['batch_id'] ?? null,
                'quantity' => $item['quantity'],
                'free_quantity' => $item['free_quantity'] ?? 0,
                'unit_id' => $item['unit_id'] ?? null,
                'hsn_code_snapshot' => $code ?: null,
                'hsn_code_type_snapshot' => optional($productHsn)->code_type ?: ($product->product_type === 'service' ? 'SAC' : 'HSN'),
                'hsn_description_snapshot' => $changed ? null : optional($productHsn)->description,
                'hsn_tax_rate_id' => $changed ? null : $product->hsn_tax_rate_id,
                'taxability_snapshot' => $product->taxability ?: (((float) $product->gst_rate > 0) ? 'taxable' : 'nil_rated'),
                'tax_source' => $product->tax_source ?: 'manual_confirmation',
                'notification_number' => optional($taxRule)->notification_number,
                'tax_rule_description' => optional($taxRule)->rule_description ?: optional($taxRule)->rule_name,
                'purchase_rate' => $item['purchase_rate'],
                'selling_price' => $item['selling_price'] ?? null,
                'mrp' => $item['mrp'] ?? null,
                'discount_type' => $item['discount_type'] ?? null,
                'discount_value' => $item['discount_value'] ?? 0,
                'discount_amount' => $item['discount_amount'],
                'taxable_amount' => $item['taxable_amount'],
                'gst_rate' => $item['gst_rate'],
                'cgst_rate' => $item['cgst_rate'],
                'sgst_rate' => $item['sgst_rate'],
                'igst_rate' => $item['igst_rate'],
                'cgst_amount' => $item['cgst_amount'],
                'sgst_amount' => $item['sgst_amount'],
                'igst_amount' => $item['igst_amount'],
                'cess_rate' => $item['cess_rate'],
                'cess_amount' => $item['cess_amount'],
                'line_total' => $item['line_total'],
                'batch_number' => $item['batch_number'] ?? null,
                'manufacturing_date' => $item['manufacturing_date'] ?? null,
                'expiry_date' => $item['expiry_date'] ?? null,
                'warehouse_location' => $item['warehouse_location'] ?? null,
                'remarks' => $item['remarks'] ?? null,
            ] + (Schema::hasColumn('purchase_items', 'tax_inclusive') ? ['tax_inclusive' => !empty($item['tax_inclusive'])] : []));
        }
    }

    private function batchIdForItem(PurchaseVoucher $voucher, $item): ?int
    {
        if (!$item->batch_id && !$item->batch_number) return null;
        $batch = app(BatchIdentityService::class)->resolve($voucher->business_id, $item->product_id, [
            'batch_id' => $item->batch_id, 'batch_number' => $item->batch_number,
            'manufacturing_date' => $item->manufacturing_date, 'expiry_date' => $item->expiry_date,
            'unit_cost' => $item->netRate(),
        ]);

        $item->update(['batch_id' => $batch->id]);

        return $batch->id;
    }

    private function validateOwnership(int $businessId, array $data): void
    {
        Supplier::query()->where('business_id', $businessId)->where('id', $data['supplier_id'])->firstOrFail();

        if (!empty($data['branch_id'])) {
            Branch::query()->where('business_id', $businessId)->where('id', $data['branch_id'])->firstOrFail();
        }

        if (!empty($data['warehouse_id'])) {
            Warehouse::query()->where('business_id', $businessId)->where('id', $data['warehouse_id'])->firstOrFail();
        }

        foreach ($data['items'] as $index => $item) {
            $product = Product::query()
                ->where('id', $item['product_id'])
                ->where(function (Builder $q) use ($businessId) {
                    $q->where('business_id', $businessId)->orWhere('company_id', $businessId);
                })
                ->firstOrFail();

            if ($product->product_type === 'service' || $product->item_type === 'non_stock') {
                throw ValidationException::withMessages(["items.$index.product_id" => 'Services and non-stock products cannot be posted to stock.']);
            }

            if (($product->batch_required || in_array($product->tracking_type, ['batch', 'batch_expiry', 'batch_serial'], true)) && empty($item['batch_number']) && empty($item['batch_id'])) {
                throw ValidationException::withMessages(["items.$index.batch_number" => 'Batch number is required for this product.']);
            }

            if (!empty($item['product_variant_id'])) {
                ProductVariantItem::query()
                    ->where('business_id', $businessId)
                    ->where('product_id', $product->id)
                    ->where('id', $item['product_variant_id'])
                    ->firstOrFail();
            }
        }
    }

    private function hasStockPosting(PurchaseVoucher $voucher): bool
    {
        return DB::table('stock_ledgers')
            ->where('business_id', $voucher->business_id)
            ->where('reference_type', PurchaseVoucher::class)
            ->where('reference_id', $voucher->id)
            ->where('transaction_type', 'purchase')
            ->exists();
    }

    private function assertBusiness(PurchaseVoucher $voucher): void
    {
        abort_unless((int) $voucher->business_id === AppController::businessId(), 404);
    }

    private function fresh(PurchaseVoucher $voucher): PurchaseVoucher
    {
        return $voucher->fresh(['supplier', 'branch', 'warehouse', 'creator', 'items.product', 'items.variant', 'items.batch']);
    }

    private function states()
    {
        if (!Schema::hasTable('states')) {
            return collect();
        }

        return DB::table('states')->orderBy('name')->get(['id', 'name', 'code']);
    }

    private function cities()
    {
        if (!Schema::hasTable('cities')) {
            return collect();
        }

        $columns = Schema::getColumnListing('cities');
        $select = array_values(array_intersect(['id', 'state_id', 'name', 'code'], $columns));

        if (!$select) {
            return collect();
        }

        return DB::table('cities')->orderBy('name')->get($select);
    }

    private function nextVoucherNumber(int $businessId): string
    {
        $prefix = 'PUR-' . date('Y') . '-';
        $last = PurchaseVoucher::query()
            ->where('business_id', $businessId)
            ->where('voucher_number', 'like', $prefix . '%')
            ->where('voucher_number', 'not like', $prefix . '%-R%') // archived edit revisions
            ->lockForUpdate()
            // Highest number, not newest row: editing an old bill re-creates it under its old number.
            ->orderByRaw('LENGTH(voucher_number) DESC')
            ->orderByDesc('voucher_number')
            ->value('voucher_number');
        $next = $last ? ((int) substr($last, strlen($prefix)) + 1) : 1;

        return $prefix . str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }
}
