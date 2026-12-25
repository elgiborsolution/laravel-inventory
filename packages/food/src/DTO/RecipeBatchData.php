<?php

namespace ESolution\InventoryFood\DTO;

use ESolution\Inventory\Support\Decimal;

final class RecipeBatchData
{
    /** 6-decimal string (float before 4.0). */
    public readonly string $plannedQty;

    public function __construct(
        public readonly string $batchNo,
        public readonly int $recipeVersionId,
        public readonly int $organizationId,
        public readonly int $warehouseId,
        int|float|string $plannedQty,
        public readonly string $mode = 'mts',
        public readonly ?int $sourceDocumentId = null,
        public readonly ?int $sourceLineId = null,
        public readonly ?int $outputBatchId = null,
        public readonly array $meta = [],
    ) {
        try {
            $this->plannedQty = Decimal::of($plannedQty);
        } catch (\DomainException) {
            throw new \InvalidArgumentException('RecipeBatch requires a number and positive planned quantity.');
        }
        if ($batchNo === '' || Decimal::cmp($this->plannedQty, 0) <= 0) {
            throw new \InvalidArgumentException('RecipeBatch requires a number and positive planned quantity.');
        }
        if (! in_array($mode, ['mts', 'mto'], true)) {
            throw new \InvalidArgumentException("Unsupported RecipeBatch mode '{$mode}'.");
        }
        if ($mode === 'mto' && ($sourceDocumentId === null || $sourceLineId === null)) {
            throw new \InvalidArgumentException('MTO RecipeBatch requires source document and line references.');
        }
    }
}
