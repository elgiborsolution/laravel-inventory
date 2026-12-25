<?php

namespace ESolution\Inventory\Drivers\Costing;

use ESolution\Inventory\Contracts\CostingDriver;
use ESolution\Inventory\DTO\CostingResult;
use ESolution\Inventory\Enums\ValuationMethod;
use ESolution\Inventory\Support\Decimal;

final class FifoDriver implements CostingDriver
{
    public function method(): ValuationMethod
    {
        return ValuationMethod::FIFO;
    }

    public function issue(array $layers, int|float|string $quantity): CostingResult
    {
        $quantity = $this->requirePositive($quantity);
        $remaining = $quantity;
        $amount = '0';
        $allocations = [];

        foreach ($layers as $layer) {
            if (Decimal::cmp($remaining, 0) <= 0) {
                break;
            }
            $taken = Decimal::min($remaining, $layer['qty']);
            if (Decimal::cmp($taken, 0) <= 0) {
                continue;
            }
            $amount = Decimal::add($amount, Decimal::mul($taken, $layer['unit_cost']));
            $allocations[] = ['layer_id' => $layer['id'], 'qty' => $taken, 'unit_cost' => Decimal::of($layer['unit_cost'])];
            $remaining = Decimal::sub($remaining, $taken);
        }

        if (Decimal::cmp($remaining, 0) > 0) {
            throw new \DomainException('Insufficient cost layers.');
        }

        return new CostingResult($quantity, Decimal::div($amount, $quantity), $amount, $allocations);
    }

    public function receipt(int|float|string $currentQuantity, int|float|string $currentValue, int|float|string $quantity, int|float|string $unitCost): CostingResult
    {
        $quantity = $this->requirePositive($quantity);

        return new CostingResult($quantity, $unitCost, Decimal::mul($quantity, $unitCost));
    }

    private function requirePositive(int|float|string $quantity): string
    {
        $quantity = Decimal::of($quantity);
        if (Decimal::cmp($quantity, 0) <= 0) {
            throw new \InvalidArgumentException('Costing quantity must be positive.');
        }

        return $quantity;
    }
}
