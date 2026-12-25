<?php

namespace ESolution\Inventory\Models;

use ESolution\Inventory\Support\DecimalCast;
use Illuminate\Database\Eloquent\Model;

class KitComponent extends Model
{
    protected $table = 'inv_kit_components';

    protected $casts = ['qty' => DecimalCast::class, 'cost_share' => DecimalCast::class];
    protected $guarded = [];
}
