<?php

namespace ESolution\InventoryWms\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string|float $qty decimal column: string on MySQL/PostgreSQL, float on SQLite
 */
class LpnContent extends Model
{
    protected $table = 'invw_lpn_contents';

    protected $guarded = [];
}
