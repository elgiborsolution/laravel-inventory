<?php

namespace ESolution\Inventory\Models;

use ESolution\Inventory\Support\DecimalCast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class StockLock extends Model
{
    protected $table = 'inv_stock_locks';
    protected $guarded = [];
    protected $casts = ['expires_at' => 'datetime', 'locked_qty' => DecimalCast::class];

    /**
     * Active locks for an item (or every item) at the warehouse, plus its racks (all of them, or only \$locationId).
     *
     * @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopeActiveFor(Builder $query, int $itemId, int $warehouseId, ?int $locationId = null): Builder
    {
        return $query
            ->where(fn(Builder $query) => $query->whereNull('item_id')->orWhere('item_id', $itemId))
            ->where(fn(Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where(fn(Builder $query) => $query
                ->where(fn(Builder $query) => $query->where('scope_type', 'warehouse')->where('scope_id', $warehouseId))
                ->orWhere(fn(Builder $query) => $query->where('scope_type', 'rack')->whereIn(
                    'scope_id',
                    $locationId === null
                        ? StorageLocation::query()->select('id')->where('organization_id', $warehouseId)
                        : [$locationId],
                )));
    }
}
