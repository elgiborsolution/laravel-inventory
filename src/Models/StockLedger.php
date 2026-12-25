<?php

namespace ESolution\Inventory\Models;

use ESolution\Inventory\Support\Decimal;
use ESolution\Inventory\Support\DecimalCast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property-read DocumentLine $documentLine */
class StockLedger extends Model
{
    protected $table = 'inv_stock_ledgers';

    protected $casts = [
        'qty' => DecimalCast::class,
        'qty_bonus' => DecimalCast::class,
        'unit_cost' => DecimalCast::class,
        'amount' => DecimalCast::class,
    ];
    protected $guarded = [];
    public function documentLine(): BelongsTo
    {
        return $this->belongsTo(DocumentLine::class);
    }

    /**
     * Net quantity and value (in minus out) aggregated in SQL instead of loading every ledger row.
     *
     * @param Builder<self> $query
     * @return array{string, string} 6-decimal strings
     */
    public static function signedTotals(Builder $query): array
    {
        $totals = $query->toBase()->selectRaw(
            "COALESCE(SUM(CASE WHEN direction = 'in' THEN qty ELSE -qty END), 0) AS net_qty, "
            . "COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END), 0) AS net_amount",
        )->first();

        return [Decimal::of($totals->net_qty ?? 0), Decimal::of($totals->net_amount ?? 0)];
    }

    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw new \LogicException('Posted inventory ledger entries are immutable.');
        } return parent::save($options);
    } public function delete(): ?bool
    {
        throw new \LogicException('Posted inventory ledger entries cannot be deleted.');
    }
}
