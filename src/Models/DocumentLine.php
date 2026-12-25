<?php

namespace ESolution\Inventory\Models;

use ESolution\Inventory\Support\DecimalCast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Decimal columns are cast to 6-decimal strings on every driver (DecimalCast).
 *
 * @property-read Document $document
 * @property string $qty
 * @property string|float|null $unit_cost
 */
class DocumentLine extends Model
{
    protected $table = 'inv_document_lines';
    protected $guarded = [];
    protected $casts = [
        'meta' => 'array',
        'qty' => DecimalCast::class,
        'qty_bonus' => DecimalCast::class,
        'unit_cost' => DecimalCast::class,
    ];
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    } public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    } public function ledgers(): HasMany
    {
        return $this->hasMany(StockLedger::class);
    }

    public function reservationConsumptions(): HasMany
    {
        return $this->hasMany(ReservationConsumption::class);
    }
}
