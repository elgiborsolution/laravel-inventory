<?php

namespace ESolution\InventoryRetail\DTO;

final class ConsignmentPosition
{
    /** Quantity and values are 6-decimal strings (float before 4.0). */
    public function __construct(
        public readonly string $physicalQty,
        public readonly string $referenceValue,
        public readonly string $ownedValue = '0.000000',
    ) {}
}
