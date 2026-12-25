<?php

namespace ESolution\Inventory\Services;

use ESolution\Inventory\DTO\StockAvailability;
use ESolution\Inventory\Models\Reservation;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Models\StockLock;


final class StockAvailabilityService
{
    public function forItem(int $itemId, int $warehouseId): StockAvailability
    {
        $in = (float) StockLedger::query()
            ->where('item_id', $itemId)
            ->where('warehouse_id', $warehouseId)
            ->where('direction', 'in')
            ->sum('qty');
        $out = (float) StockLedger::query()
            ->where('item_id', $itemId)
            ->where('warehouse_id', $warehouseId)
            ->where('direction', 'out')
            ->sum('qty');
        $reserved = (float) Reservation::query()
            ->where('item_id', $itemId)
            ->where('warehouse_id', $warehouseId)
            ->where('status', 'active')
            ->selectRaw('COALESCE(SUM(reserved_qty - consumed_qty - released_qty), 0) AS aggregate')
            ->value('aggregate');
        $locked = (float) StockLock::query()->activeFor($itemId, $warehouseId)->where('mode', 'quantity')->sum('locked_qty');

        return new StockAvailability($in - $out, $reserved, $locked);
    }
}
