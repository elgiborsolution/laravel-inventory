<?php

namespace ESolution\Inventory\Models;

use ESolution\Inventory\Support\Decimal;
use ESolution\Inventory\Support\DecimalCast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Decimal columns are cast to 6-decimal strings on every driver (DecimalCast).
 *
 * @property string $consumed_qty
 * @property string $released_qty
 */
class Reservation extends Model
{
    protected $table = 'inv_reservations';

    protected $casts = [
        'reserved_qty' => DecimalCast::class,
        'consumed_qty' => DecimalCast::class,
        'released_qty' => DecimalCast::class,
    ];
    protected $guarded = [];

    public function consumptions(): HasMany
    {
        return $this->hasMany(ReservationConsumption::class);
    }

    /** 6-decimal string (float before 4.0). */
    public function getRemainingQtyAttribute(): string
    {
        return Decimal::sub(Decimal::sub($this->reserved_qty ?? 0, $this->consumed_qty ?? 0), $this->released_qty ?? 0);
    }
}
