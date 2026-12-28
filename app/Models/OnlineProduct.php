<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OnlineProduct extends Model
{
    protected $guarded = [];

    protected $casts = ['is_visible' => 'boolean', 'is_featured' => 'boolean'];
}
