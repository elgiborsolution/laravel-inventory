<?php

namespace ESolution\Inventory\Drivers\Costing;

use ESolution\Inventory\Contracts\CostingDriver;
use ESolution\Inventory\DTO\CostingResult;
use ESolution\Inventory\Enums\ValuationMethod;
use ESolution\Inventory\Support\Decimal;

final class WeightedAverageDriver implements CostingDriver
{
    public function method(): ValuationMethod
    {
        return ValuationMethod::WEIGHTED_AVERAGE;
    }

    public function issue(array $layers, int|float|string $quantity): CostingResult
    {
        $available = Decimal::sum(array_column($layers, 'qty'));
        if (Decimal::cmp($quantity, 0) <= 0 || Decimal::cmp($available, $quantity) < 0) {
            throw new \DomainException('Insufficient quantity for weighted-average costing.');
        }
        $value = Decimal::sum(array_map(static fn(array $layer): string => Decimal::mul($layer['qty'], $layer['unit_cost']), $layers));
        // Issuing the whole pool takes its exact value; otherwise quantity x value / available, rounded once.
        $amount = Decimal::cmp($available, $quantity) === 0
            ? $value
            : Decimal::div(Decimal::mul($quantity, $value, Decimal::INTERMEDIATE_SCALE), $available);

        return new CostingResult($quantity, Decimal::div($value, $available), $amount);
    }

    public function receipt(int|float|string $currentQuantity, int|float|string $currentValue, int|float|string $quantity, int|float|string $unitCost): CostingResult
    {
        if (Decimal::cmp($quantity, 0) <= 0) {
            throw new \InvalidArgumentException('Costing quantity must be positive.');
        }
        $newQuantity = Decimal::add($currentQuantity, $quantity);
        $newValue = Decimal::add($currentValue, Decimal::mul($quantity, $unitCost));
        if (Decimal::cmp($newQuantity, 0) <= 0) {
            throw new \DomainException('Weighted-average receipt must result in positive quantity.');
        }

        return new CostingResult($newQuantity, Decimal::div($newValue, $newQuantity), $newValue);
    }
}
