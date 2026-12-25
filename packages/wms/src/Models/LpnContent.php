<?php

namespace ESolution\InventoryWms\Models;

use ESolution\Inventory\Support\DecimalCast;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $qty 6-decimal string (DecimalCast)
 */
class LpnContent extends Model
{
    protected $table = 'invw_lpn_contents';

    protected $casts = ['qty' => DecimalCast::class];

    protected $guarded = [];
}
