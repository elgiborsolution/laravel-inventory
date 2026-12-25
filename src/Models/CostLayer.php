<?php

namespace ESolution\Inventory\Models;

use ESolution\Inventory\Support\DecimalCast;
use Illuminate\Database\Eloquent\Model;

/**
 * Decimal columns are cast to 6-decimal strings on every driver (DecimalCast).
 *
 * @property string $remaining_qty
 */
class CostLayer extends Model
{
    protected $table = 'inv_cost_layers';
    protected $guarded = [];
    protected $casts = [
        'received_at' => 'datetime',
        'is_negative' => 'boolean',
        'received_qty' => DecimalCast::class,
        'remaining_qty' => DecimalCast::class,
        'unit_cost' => DecimalCast::class,
    ];
}
