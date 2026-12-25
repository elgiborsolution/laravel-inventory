<?php

namespace ESolution\Inventory\Contracts;

use ESolution\Inventory\Models\Reservation;

interface ReservationRepository
{
    /** Row-locks and returns one reservation. Call inside a transaction. */
    public function lockForUpdate(int $id): Reservation;

    /** @param array<string, mixed> $attributes */
    public function create(array $attributes): Reservation;

    /** Remaining reserved quantity of active reservations for an item in a warehouse (bundled: 6-decimal string). */
    public function activeRemaining(int $itemId, int $warehouseId): int|float|string;
}
