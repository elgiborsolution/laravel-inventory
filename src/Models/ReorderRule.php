<?php

namespace ESolution\Inventory\Models;

use Illuminate\Database\Eloquent\Model;

class ReorderRule extends Model
{
    protected $table = 'inv_reorder_rules';
    protected $guarded = [];
    protected $casts = ['is_active' => 'boolean'];
}
