<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OnlineOrder extends Model
{
    /** new > accepted (stock reserved) > billed (stock deducted) > dispatched > delivered; or cancelled. */
    public const STATUSES = ['new', 'accepted', 'billed', 'dispatched', 'delivered', 'cancelled'];

    protected $guarded = [];

    protected $casts = [
        'items_total' => 'decimal:2', 'delivery_charge' => 'decimal:2', 'grand_total' => 'decimal:2',
        'accepted_at' => 'datetime', 'delivered_at' => 'datetime',
    ];

    public function items()
    {
        return $this->hasMany(OnlineOrderItem::class);
    }

    public function voucher()
    {
        return $this->belongsTo(SalesVoucher::class, 'sales_voucher_id');
    }
}
