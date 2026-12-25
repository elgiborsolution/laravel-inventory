<?php

namespace ESolution\InventoryManufacturing\DTO;

use ESolution\Inventory\Support\Decimal;

final class ProductionOrderData
{
    /** 6-decimal string (float before 4.0). */
    public readonly string $plannedQty;

    public function __construct(
        public readonly string $orderNo,
        public readonly int $bomVersionId,
        public readonly int $organizationId,
        public readonly int $warehouseId,
        int|float|string $plannedQty,
        public readonly string $sourceMode = 'mts',
        public readonly ?string $sourceType = null,
        public readonly ?string $sourceId = null,
        public readonly ?int $parentOrderId = null,
        public readonly array $meta = [],
    ) {
        try {
            $this->plannedQty = Decimal::of($plannedQty);
        } catch (\DomainException) {
            throw new \InvalidArgumentException('Production Order requires a number and positive planned quantity.');
        }
        if ($orderNo === '' || Decimal::cmp($this->plannedQty, 0) <= 0) {
            throw new \InvalidArgumentException('Production Order requires a number and positive planned quantity.');
        }
    }
}
