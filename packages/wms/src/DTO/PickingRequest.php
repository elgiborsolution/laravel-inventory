<?php

namespace ESolution\InventoryWms\DTO;

use ESolution\Inventory\Support\Decimal;

final class PickingRequest
{
    /** 6-decimal string (float before 4.0). */
    public readonly string $qty;

    public function __construct(
        public readonly int $itemId,
        public readonly int $warehouseId,
        int|float|string $qty,
    ) {
        try {
            $this->qty = Decimal::of($qty);
        } catch (\DomainException) {
            throw new \InvalidArgumentException('Picking quantity must be positive.');
        }
        if (Decimal::cmp($this->qty, 0) <= 0) {
            throw new \InvalidArgumentException('Picking quantity must be positive.');
        }
    }
}
