<?php

namespace ESolution\Inventory\Models;

use ESolution\Inventory\Support\Decimal;
use ESolution\Inventory\Support\DecimalCast;
use Illuminate\Database\Eloquent\Model;

/**
 * Decimal columns are cast to 6-decimal strings on every driver (DecimalCast).
 *
 * @property string $remaining_qty
 */
class CostLayer extends Model
{
    protected $table = 'inv_cost_layers';
    protected $guarded = [];
    protected $casts = [
        'received_at' => 'datetime',
        'is_negative' => 'boolean',
        'received_qty' => DecimalCast::class,
        'remaining_qty' => DecimalCast::class,
        'unit_cost' => DecimalCast::class,
    ];

    /**
     * FIFO value still on this layer: ledger movements booked against it (receipt, issues, reversals)
     * less the value negative-stock settlements took from it. Not meaningful under average costing.
     */
    public function remainingValue(): string
    {
        [, $ledgerValue] = StockLedger::signedTotals(StockLedger::query()->where('cost_layer_id', $this->getKey()));
        $settled = CostAdjustment::query()->where('receipt_layer_id', $this->getKey())->get()
            ->map(fn(CostAdjustment $adjustment): string => Decimal::mul($adjustment->settled_qty, $adjustment->actual_unit_cost));

        return Decimal::sub($ledgerValue, Decimal::sum($settled));
    }

    /** Unit cost at the intermediate scale from the layer's receipt amount (the 6-decimal column is for display). */
    public function exactUnitCost(): string
    {
        $received = StockLedger::query()->where('cost_layer_id', $this->getKey())->where('direction', 'in')->orderBy('id')->value('amount');

        return $received === null || Decimal::cmp($this->received_qty, 0) <= 0
            ? Decimal::of($this->unit_cost)
            : Decimal::div($received, $this->received_qty, Decimal::INTERMEDIATE_SCALE);
    }
}
