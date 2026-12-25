<?php

namespace ESolution\Inventory\Models;

use ESolution\Inventory\Support\DecimalCast;
use Illuminate\Database\Eloquent\Model;

final class CostAdjustment extends Model
{
    protected $table = 'inv_cost_adjustments';

    protected $casts = [
        'settled_qty' => DecimalCast::class,
        'provisional_unit_cost' => DecimalCast::class,
        'actual_unit_cost' => DecimalCast::class,
        'amount_delta' => DecimalCast::class,
    ];

    protected $guarded = [];
}
