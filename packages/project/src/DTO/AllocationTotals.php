<?php

namespace ESolution\InventoryProject\DTO;

final class AllocationTotals
{
    /** Quantities are 6-decimal strings (float before 4.0). */
    public function __construct(
        public readonly string $allocatedQty,
        public readonly string $consumedQty,
        public readonly string $releasedQty,
        public readonly string $remainingQty,
        public readonly int $allocationCount,
    ) {}
}
