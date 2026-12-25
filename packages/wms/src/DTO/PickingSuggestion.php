<?php

namespace ESolution\InventoryWms\DTO;

final class PickingSuggestion
{
    public function __construct(
        public readonly int $locationId,
        public readonly ?int $batchId,
        /** 6-decimal string (float before 4.0). */
        public readonly string $qty,
    ) {}
}
