<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DuesRate extends Model
{
    protected $fillable = ['from_year', 'annual_amount'];

    protected $casts = ['from_year' => 'integer', 'annual_amount' => 'integer'];
}
