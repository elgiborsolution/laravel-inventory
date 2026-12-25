<?php

namespace ESolution\Inventory\Repositories;

use ESolution\Inventory\Contracts\ReservationRepository;
use ESolution\Inventory\Models\Reservation;
use ESolution\Inventory\Support\Decimal;

final class EloquentReservationRepository implements ReservationRepository
{
    public function lockForUpdate(int $id): Reservation
    {
        return Reservation::query()->lockForUpdate()->findOrFail($id);
    }

    public function create(array $attributes): Reservation
    {
        return Reservation::create($attributes);
    }

    public function activeRemaining(int $itemId, int $warehouseId): string
    {
        return Decimal::of(Reservation::query()
            ->where('item_id', $itemId)
            ->where('warehouse_id', $warehouseId)
            ->where('status', 'active')
            ->selectRaw('COALESCE(SUM(reserved_qty - consumed_qty - released_qty), 0) AS aggregate')
            ->value('aggregate') ?? 0);
    }
}
