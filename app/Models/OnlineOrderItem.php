<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OnlineOrderItem extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'pack_factor' => 'decimal:3', 'stock_quantity' => 'decimal:3', 'price' => 'decimal:2', 'mrp' => 'decimal:2',
        'line_total' => 'decimal:2', 'count' => 'integer', 'tax_inclusive' => 'boolean',
    ];
}
