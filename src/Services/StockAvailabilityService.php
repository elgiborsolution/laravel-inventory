<?php

namespace ESolution\Inventory\Services;

use ESolution\Inventory\DTO\StockAvailability;
use ESolution\Inventory\Contracts\ReservationRepository;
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
        $reserved = app(ReservationRepository::class)->activeRemaining($itemId, $warehouseId);
        $locked = (float) StockLock::query()->activeFor($itemId, $warehouseId)->where('mode', 'quantity')->sum('locked_qty');

        return new StockAvailability($in - $out, $reserved, $locked);
    }
}
