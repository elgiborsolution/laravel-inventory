<?php

namespace ESolution\Inventory\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Decimal columns: strings on MySQL/PostgreSQL, floats on SQLite; the package writes 6-decimal strings.
 *
 * @property string|float $remaining_qty
 */
class CostLayer extends Model
{
    protected $table = 'inv_cost_layers';
    protected $guarded = [];
    protected $casts = ['received_at' => 'datetime','is_negative' => 'boolean'];
}
