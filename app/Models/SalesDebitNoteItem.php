<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalesDebitNoteItem extends Model
{
    protected $guarded = [];

    public function note()
    {
        return $this->belongsTo(SalesDebitNote::class, 'sales_debit_note_id');
    }

    public function salesItem()
    {
        return $this->belongsTo(SalesItem::class);
    }
}
