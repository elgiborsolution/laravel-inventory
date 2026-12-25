<?php

namespace ESolution\Inventory\DTO;

use ESolution\Inventory\Support\Decimal;

final class AccountingPostingData
{
    /** 6-decimal string (float before 3.2), passed to laravel-accounting as is. */
    public readonly string $totalCost;

    /** @param list<array<string, mixed>> $additionalJournalLines */
    public function __construct(
        int|float|string $totalCost,
        public readonly string $direction,
        public readonly array $additionalJournalLines = [],
        public readonly ?string $serviceCode = null,
        public readonly mixed $tenantIdentity = null,
    ) {
        $this->totalCost = Decimal::of($totalCost);
    }
}
