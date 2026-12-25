<?php

namespace ESolution\InventoryWms\Models;

use ESolution\Inventory\Support\DecimalCast;
use Illuminate\Database\Eloquent\Model;

class ReplenishmentRule extends Model
{
    protected $table = 'invw_replenishment_rules';

    protected $guarded = [];

    protected $casts = [
        'is_active' => 'boolean',
        'minimum_qty' => DecimalCast::class,
        'target_qty' => DecimalCast::class,
    ];
}
