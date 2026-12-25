<?php

namespace ESolution\Inventory\Contracts;

use ESolution\Inventory\DTO\CostingResult;
use ESolution\Inventory\Enums\ValuationMethod;

interface CostingDriver
{
    public function method(): ValuationMethod;

    /**
     * Bundled drivers also accept numeric-string quantities and return 6-decimal strings in CostingResult.
     *
     * @param list<array{id: int, qty: int|float|string, unit_cost: int|float|string}> $layers
     */
    public function issue(array $layers, float $quantity): CostingResult;

    public function receipt(float $currentQuantity, float $currentValue, float $quantity, float $unitCost): CostingResult;
}
