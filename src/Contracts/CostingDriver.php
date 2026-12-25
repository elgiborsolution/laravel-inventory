<?php

namespace ESolution\Inventory\Contracts;

use ESolution\Inventory\DTO\CostingResult;
use ESolution\Inventory\Enums\ValuationMethod;

interface CostingDriver
{
    public function method(): ValuationMethod;

    /**
     * Quantities and amounts are plain decimal numeric strings (e.g. "12.500000"); compute with bcmath
     * (ESolution\Inventory\Support\Decimal), never floats, and return 6-decimal strings in CostingResult.
     *
     * @param list<array{id: int, qty: int|float|string, unit_cost: int|float|string}> $layers
     * @param numeric-string $quantity
     */
    public function issue(array $layers, string $quantity): CostingResult;

    /**
     * @param numeric-string $currentQuantity
     * @param numeric-string $currentValue
     * @param numeric-string $quantity
     * @param numeric-string $unitCost
     */
    public function receipt(string $currentQuantity, string $currentValue, string $quantity, string $unitCost): CostingResult;
}
