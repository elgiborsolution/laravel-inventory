<?php

namespace ESolution\Inventory\Models;

use ESolution\Inventory\Support\DecimalCast;
use Illuminate\Database\Eloquent\Model;

class ReorderRule extends Model
{
    protected $table = 'inv_reorder_rules';
    protected $guarded = [];
    protected $casts = [
        'is_active' => 'boolean',
        'reorder_point' => DecimalCast::class,
        'reorder_qty' => DecimalCast::class,
    ];
}
