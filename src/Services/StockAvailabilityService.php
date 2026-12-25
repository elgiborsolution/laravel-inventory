<?php

namespace ESolution\Inventory\Services;

use ESolution\Inventory\Contracts\ReservationRepository;
use ESolution\Inventory\DTO\StockAvailability;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Models\StockLock;
use ESolution\Inventory\Support\Decimal;

final class StockAvailabilityService
{
    public function forItem(int $itemId, int $warehouseId): StockAvailability
    {
        $in = StockLedger::query()
            ->where('item_id', $itemId)
            ->where('warehouse_id', $warehouseId)
            ->where('direction', 'in')
            ->sum('qty');
        $out = StockLedger::query()
            ->where('item_id', $itemId)
            ->where('warehouse_id', $warehouseId)
            ->where('direction', 'out')
            ->sum('qty');
        $reserved = app(ReservationRepository::class)->activeRemaining($itemId, $warehouseId);
        $locked = StockLock::query()->activeFor($itemId, $warehouseId)->where('mode', 'quantity')->sum('locked_qty');

        return new StockAvailability(Decimal::sub($in, $out), $reserved, $locked);
    }
}
