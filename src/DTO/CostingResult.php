<?php

namespace ESolution\Inventory\DTO;

use ESolution\Inventory\Support\Decimal;

/** Quantity and money are 6-decimal strings (float before 3.2). */
final class CostingResult
{
    public readonly string $quantity;
    public readonly string $unitCost;
    public readonly string $amount;

    /**
     * @param list<array{layer_id: int, qty: string, unit_cost: string}> $allocations
     */
    public function __construct(
        int|float|string $quantity,
        int|float|string $unitCost,
        int|float|string $amount,
        public readonly array $allocations = [],
    ) {
        $this->quantity = Decimal::of($quantity);
        $this->unitCost = Decimal::of($unitCost);
        $this->amount = Decimal::of($amount);
    }
}
