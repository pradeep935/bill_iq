<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductPackingRule extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['enabled' => 'boolean'];

    public function material()
    {
        return $this->belongsTo(Product::class, 'material_id')->withTrashed();
    }
}
