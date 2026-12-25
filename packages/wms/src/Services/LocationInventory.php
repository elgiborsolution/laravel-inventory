<?php

namespace ESolution\InventoryWms\Services;

use ESolution\Inventory\Support\Decimal;
use Illuminate\Support\Facades\DB;

final class LocationInventory
{
    /** 6-decimal string (float before 4.0). */
    public function quantity(int $locationId, ?int $itemId = null): string
    {
        $query = DB::table('inv_stock_ledgers')->where('storage_location_id', $locationId);
        if ($itemId !== null) {
            $query->where('item_id', $itemId);
        }

        return Decimal::of($query
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'in' THEN qty ELSE -qty END), 0) AS stock_qty")
            ->value('stock_qty') ?? 0);
    }
}
