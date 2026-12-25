<?php

namespace ESolution\Inventory\Models;

use ESolution\Inventory\Support\DecimalCast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ReservationConsumption extends Model
{
    public $timestamps = false;

    protected $table = 'inv_reservation_consumptions';

    protected $guarded = [];

    protected $casts = ['created_at' => 'datetime', 'qty' => DecimalCast::class];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function documentLine(): BelongsTo
    {
        return $this->belongsTo(DocumentLine::class);
    }
}
