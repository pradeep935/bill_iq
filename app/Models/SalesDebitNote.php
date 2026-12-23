<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalesDebitNote extends Model
{
    protected $guarded = [];

    protected $casts = [
        'note_date' => 'date',
        'reversed_at' => 'datetime',
        'taxable_amount' => 'decimal:2',
        'cgst_amount' => 'decimal:2',
        'sgst_amount' => 'decimal:2',
        'igst_amount' => 'decimal:2',
        'cess_amount' => 'decimal:2',
        'round_off' => 'decimal:2',
        'grand_total' => 'decimal:2',
    ];

    public function items()
    {
        return $this->hasMany(SalesDebitNoteItem::class);
    }

    public function sale()
    {
        return $this->belongsTo(SalesVoucher::class, 'sales_voucher_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
