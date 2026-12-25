<?php

namespace ESolution\InventoryManufacturing\DTO;

use ESolution\Inventory\Support\Decimal;

final class BomComponentData
{
    /** 6-decimal string (float before 4.0). */
    public readonly string $qty;

    public function __construct(
        public readonly int $itemId,
        public readonly int $uomId,
        int|float|string $qty,
        public readonly int $sequence = 0,
    ) {
        try {
            $this->qty = Decimal::of($qty);
        } catch (\DomainException) {
            throw new \InvalidArgumentException('BOM component quantity must be positive.');
        }
        if (Decimal::cmp($this->qty, 0) <= 0) {
            throw new \InvalidArgumentException('BOM component quantity must be positive.');
        }
    }
}
