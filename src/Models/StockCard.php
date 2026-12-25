<?php

namespace ESolution\Inventory\Models;

use ESolution\Inventory\Support\DecimalCast;
use Illuminate\Database\Eloquent\Model;

class StockCard extends Model
{
    protected $table = 'inv_stock_cards';
    protected $guarded = [];
    protected $casts = [
        'as_of' => 'date',
        'running_qty' => DecimalCast::class,
        'running_value' => DecimalCast::class,
        'avg_cost' => DecimalCast::class,
    ];
}
