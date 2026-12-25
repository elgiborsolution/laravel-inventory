<?php

namespace ESolution\Inventory\Models;

use ESolution\Inventory\Support\Decimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Decimal columns: strings on MySQL/PostgreSQL, floats on SQLite; the package writes 6-decimal strings.
 *
 * @property string|float $consumed_qty
 * @property string|float $released_qty
 */
class Reservation extends Model
{
    protected $table = 'inv_reservations';
    protected $guarded = [];

    public function consumptions(): HasMany
    {
        return $this->hasMany(ReservationConsumption::class);
    }

    /** 6-decimal string (float before 3.2). */
    public function getRemainingQtyAttribute(): string
    {
        return Decimal::sub(Decimal::sub($this->reserved_qty ?? 0, $this->consumed_qty ?? 0), $this->released_qty ?? 0);
    }
}
