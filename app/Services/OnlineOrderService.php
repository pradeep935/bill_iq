<?php

namespace App\Services;

use App\Http\Controllers\AppController;
use App\Models\Customer;
use App\Models\OnlineOrder;
use App\Models\OnlineStore;
use App\Models\Product;
use App\Models\SalesVoucher;
use App\Models\StockReservation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * An order from the store: placing it changes nothing in the books, accepting it holds the stock, and billing it
 * makes a normal sales invoice, which is what takes the stock out and posts the accounts.
 */
class OnlineOrderService
{
    /** Open orders one mobile number may have waiting, so a prankster cannot fill the list. */
    private const MAX_WAITING = 5;

    public function __construct(private StorefrontService $storefront, private StockService $stock) {}

    /** Called for a visitor who is not logged in. $cart is the priced cart from StorefrontService::cart(). */
    public function place(OnlineStore $store, array $data, array $cart): OnlineOrder
    {
        $existing = OnlineOrder::query()->where('submission_key', $data['submission_key'])->where('business_id', $store->business_id)->first();
        if ($existing) {
            return $existing;
        }
        if (OnlineOrder::query()->where('business_id', $store->business_id)->where('mobile', $data['mobile'])->where('status', 'new')->count() >= self::MAX_WAITING) {
            throw ValidationException::withMessages(['mobile' => 'You already have orders waiting for the shop to confirm. Please contact the shop.']);
        }

        $save = fn () => DB::transaction(function () use ($store, $data, $cart) {
            $order = OnlineOrder::query()->create([
                'business_id' => $store->business_id, 'branch_id' => $store->branch_id, 'warehouse_id' => $store->warehouse_id,
                'token' => Str::random(40), 'submission_key' => $data['submission_key'], 'status' => 'new',
                'customer_name' => $data['customer_name'], 'mobile' => $data['mobile'], 'email' => $data['email'] ?? null,
                'address' => $data['address'], 'city' => $data['city'], 'pincode' => $data['pincode'], 'state_id' => $data['state_id'] ?? null,
                'note' => $data['note'] ?? null, 'payment_method' => $data['payment_method'],
                'items_total' => $cart['items_total'], 'delivery_charge' => $cart['delivery'], 'grand_total' => $cart['grand_total'],
            ]);
            $order->update(['order_number' => 'WEB-' . (1000 + $order->id)]);
            $order->items()->createMany(array_map(fn (array $line) => [
                'product_id' => $line['product']->id, 'product_name' => $line['product']->name, 'option_label' => $line['option']['label'],
                'pack_factor' => $line['option']['factor'], 'count' => $line['count'], 'stock_quantity' => $line['units'],
                'price' => $line['option']['price'], 'mrp' => $line['option']['mrp'], 'tax_inclusive' => (bool) $line['product']->tax_inclusive,
                'gst_rate' => (float) $line['product']->gst_rate, 'cess_rate' => (float) $line['product']->cess_rate, 'line_total' => $line['line_total'],
            ], $cart['lines']));

            return $order;
        });
        try {
            return $save();
        } catch (UniqueConstraintViolationException $e) {
            // The button was pressed twice at the same moment and the other press won: show its order.
            return OnlineOrder::query()->where('submission_key', $data['submission_key'])->where('business_id', $store->business_id)->first() ?? throw $e;
        }
    }

    /**
     * Runs one staff action with the order locked. The lock must be the first read of the transaction: MySQL keeps
     * showing a transaction what it saw at its first read, so anything read earlier would hide what another person
     * just saved. Two actions that block each other are tried again.
     */
    private function change(int $id, callable $action): OnlineOrder
    {
        $businessId = AppController::businessId();

        return DB::transaction(fn () => $action(OnlineOrder::query()->where('business_id', $businessId)->lockForUpdate()->findOrFail($id)->load('items')), 3);
    }

    /** Holds the stock for the order. The counter cannot sell it any more, but nothing has left the shop yet. */
    public function accept(int $id): OnlineOrder
    {
        return $this->change($id, function (OnlineOrder $order) {
            $this->expect($order, ['new'], 'accepted');

            // Same lock order as billing, so two people selling the last piece wait for each other.
            $products = Product::query()->whereIn('id', $order->items->pluck('product_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($order->items->groupBy('product_id') as $productId => $items) {
                $product = $products->get($productId);
                if (!$product || $product->status !== 'active') {
                    throw ValidationException::withMessages(['order' => "{$items->first()->product_name} is inactive or deleted. Make it active, or cancel this order."]);
                }
                if ($this->storefront->unlimited($product)) {
                    continue;
                }
                $quantity = round((float) $items->sum(fn ($item) => (float) $item->stock_quantity), 3);
                $scope = ['business_id' => $order->business_id, 'branch_id' => $order->branch_id, 'warehouse_id' => $order->warehouse_id, 'product_id' => $product->id];
                $available = $this->stock->getAvailableToSell($scope, null, true);
                if ($available + 0.0005 < $quantity) {
                    throw ValidationException::withMessages(['order' => "Not enough stock of {$product->name}: {$this->number($available)} available, {$this->number($quantity)} needed. Add stock, or cancel this order."]);
                }
                $batchTracked = $product->batch_required || in_array($product->tracking_type, ['batch', 'batch_expiry'], true);
                $held = $batchTracked ? app(SalesBatchAllocator::class)->allocate($scope, $quantity, true) : [['batch_id' => null, 'quantity' => $quantity]];
                foreach ($held as $part) {
                    StockReservation::query()->create([
                        'business_id' => $order->business_id, 'branch_id' => $order->branch_id, 'warehouse_id' => $order->warehouse_id,
                        'product_id' => $product->id, 'batch_id' => $part['batch_id'], 'reference_type' => OnlineOrder::class, 'reference_id' => $order->id,
                        'reserved_quantity' => $part['quantity'], 'status' => 'active', 'created_by' => Auth::id(),
                    ]);
                }
            }
            $order->update(['status' => 'accepted', 'accepted_at' => now(), 'handled_by' => Auth::id()]);

            return $order;
        });
    }

    /** Makes the sales invoice at the prices the customer agreed to. If the bill cannot be made, the stock stays held. */
    public function bill(int $id): OnlineOrder
    {
        return $this->change($id, function (OnlineOrder $order) {
            $this->expect($order, ['accepted'], 'billed');
            $customer = $this->customer($order);
            $this->releaseStock($order, 'fulfilled');

            $sale = app(SalesService::class)->create([
                'branch_id' => $order->branch_id, 'warehouse_id' => $order->warehouse_id, 'customer_id' => $customer->id,
                'invoice_date' => now()->toDateString(), 'sale_type' => 'credit', 'invoice_type' => 'retail_invoice',
                'tax_type' => app(SalesCalculationService::class)->determineTaxType($this->sellerState($order), $order->state_id ? (int) $order->state_id : null),
                'place_of_supply_state_id' => $order->state_id, 'shipping_amount' => (float) $order->delivery_charge,
                'reference_number' => $order->order_number, 'status' => 'approved',
                'remarks' => "Online order {$order->order_number}. Deliver to: {$order->customer_name}, {$order->mobile}, {$order->address}, {$order->city} - {$order->pincode}",
                'items' => $order->items->map(fn ($item) => $this->storefront->billItem($item->toArray()))->all(),
            ]);
            if (abs((float) $sale->grand_total - (float) $order->grand_total) > 0.004) {
                throw ValidationException::withMessages(['order' => "The bill comes to ₹{$sale->grand_total} but the customer agreed to ₹{$order->grand_total}. Nothing was saved. Please make this bill from New Bill."]);
            }
            $order->update(['status' => 'billed', 'customer_id' => $customer->id, 'sales_voucher_id' => $sale->id, 'handled_by' => Auth::id()]);

            return $order;
        });
    }

    public function advance(int $id, string $status): OnlineOrder
    {
        return $this->change($id, function (OnlineOrder $order) use ($status) {
            $this->expect($order, $status === 'dispatched' ? ['billed'] : ['billed', 'dispatched'], $status);
            $order->update(['status' => $status, 'handled_by' => Auth::id()] + ($status === 'delivered' ? ['delivered_at' => now()] : []));

            return $order;
        });
    }

    public function cancel(int $id, ?string $reason): OnlineOrder
    {
        return $this->change($id, function (OnlineOrder $order) use ($reason) {
            $this->expect($order, ['new', 'accepted', 'billed', 'dispatched'], 'cancelled');
            if ($order->sales_voucher_id && in_array(SalesVoucher::query()->whereKey($order->sales_voucher_id)->lockForUpdate()->value('status'), ['approved', 'confirmed'], true)) {
                throw ValidationException::withMessages(['order' => 'This order is billed. Reverse its invoice or make a sales return first, so stock and accounts stay right.']);
            }
            $this->releaseStock($order, 'released');
            $order->update(['status' => 'cancelled', 'cancel_reason' => $reason, 'handled_by' => Auth::id()]);

            return $order;
        });
    }

    private function releaseStock(OnlineOrder $order, string $as): void
    {
        StockReservation::query()->where('business_id', $order->business_id)->where('reference_type', OnlineOrder::class)
            ->where('reference_id', $order->id)->where('status', 'active')
            ->update(['status' => $as, "{$as}_quantity" => DB::raw('reserved_quantity')]);
    }

    /** The saved customer with this mobile, or a new one. A saved customer's own details are never overwritten. */
    private function customer(OnlineOrder $order): Customer
    {
        $customer = Customer::query()->where('business_id', $order->business_id)
            ->where(fn ($q) => $q->where('normalized_mobile', $order->mobile)->orWhere('mobile', $order->mobile))->orderBy('id')->first();
        if ($customer) {
            return $customer;
        }

        return app(CustomerService::class)->create([
            'customer_name' => $order->customer_name, 'customer_type' => 'retail', 'mobile' => $order->mobile, 'email' => $order->email,
            'billing_address' => $order->address, 'shipping_address' => $order->address, 'city' => $order->city, 'pincode' => $order->pincode,
            'state_id' => $order->state_id, 'price_type' => 'online', 'status' => 'active',
        ]);
    }

    private function sellerState(OnlineOrder $order): ?int
    {
        $name = DB::table('branches')->where('id', $order->branch_id)->value('state') ?: DB::table('companies')->where('id', $order->business_id)->value('state');

        return $name ? (int) DB::table('states')->where('name', $name)->value('id') ?: null : null;
    }

    private function expect(OnlineOrder $order, array $from, string $to): void
    {
        if (!in_array($order->status, $from, true)) {
            throw ValidationException::withMessages(['order' => "This order is already {$order->status}, so it cannot be {$to}. Refresh the list."]);
        }
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
