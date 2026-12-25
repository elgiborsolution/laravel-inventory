<?php

namespace ESolution\InventoryProject\DTO;

use ESolution\Inventory\Support\Decimal;

final class AllocationData
{
    /** 6-decimal string (float before 4.0). */
    public readonly string $qty;

    public function __construct(
        public readonly string $allocationNo,
        public readonly string $projectType,
        public readonly string $projectId,
        public readonly int $siteId,
        public readonly int $warehouseId,
        public readonly int $itemId,
        int|float|string $qty,
        public readonly string $kind = 'initial',
        public readonly ?int $sourceAllocationId = null,
        public readonly array $meta = [],
    ) {
        try {
            $this->qty = Decimal::of($qty);
        } catch (\DomainException) {
            throw new \InvalidArgumentException('Project allocation requires identity, Project reference, and positive quantity.');
        }
        if ($allocationNo === '' || $projectType === '' || $projectId === '' || Decimal::cmp($this->qty, 0) <= 0) {
            throw new \InvalidArgumentException('Project allocation requires identity, Project reference, and positive quantity.');
        }
        if (! in_array($kind, ['initial', 'replenishment', 'reallocation'], true)) {
            throw new \InvalidArgumentException("Unsupported Project allocation kind '{$kind}'.");
        }
    }
}
