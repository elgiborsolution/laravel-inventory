<?php

namespace ESolution\Inventory\Drivers\Costing;

use ESolution\Inventory\Contracts\CostingDriver;
use ESolution\Inventory\DTO\CostingResult;
use ESolution\Inventory\Enums\ValuationMethod;
use ESolution\Inventory\Support\Decimal;

final class MovingAverageDriver implements CostingDriver
{
    public function method(): ValuationMethod
    {
        return ValuationMethod::MOVING_AVERAGE;
    }

    public function issue(array $layers, int|float|string $quantity): CostingResult
    {
        if (Decimal::cmp($quantity, 0) <= 0 || $layers === []) {
            throw new \DomainException('Moving-average issue requires an active average layer.');
        }
        $layer = $layers[array_key_last($layers)];
        if (Decimal::cmp($layer['qty'], $quantity) < 0) {
            throw new \DomainException('Insufficient quantity for moving-average costing.');
        }

        return new CostingResult($quantity, $layer['unit_cost'], Decimal::mul($quantity, $layer['unit_cost']));
    }

    public function receipt(int|float|string $currentQuantity, int|float|string $currentValue, int|float|string $quantity, int|float|string $unitCost): CostingResult
    {
        if (Decimal::cmp($quantity, 0) <= 0) {
            throw new \InvalidArgumentException('Costing quantity must be positive.');
        }
        $newQuantity = Decimal::add($currentQuantity, $quantity);
        $newValue = Decimal::add($currentValue, Decimal::mul($quantity, $unitCost));
        if (Decimal::cmp($newQuantity, 0) <= 0) {
            throw new \DomainException('Moving-average receipt must result in positive quantity.');
        }

        return new CostingResult($newQuantity, Decimal::div($newValue, $newQuantity), $newValue);
    }
}
