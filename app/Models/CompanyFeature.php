<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CompanyFeature extends Model
{
    protected $guarded = [];

    protected $casts = ['enabled' => 'boolean', 'expires_on' => 'date', 'limits' => 'array'];
}
