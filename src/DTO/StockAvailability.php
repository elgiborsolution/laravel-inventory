<?php

namespace ESolution\Inventory\DTO;

use ESolution\Inventory\Support\Decimal;

/** Quantities are 6-decimal strings (float before 4.0). */
final class StockAvailability
{
    public readonly string $onHandQty;
    public readonly string $reservedQty;
    public readonly string $lockedQty;
    public readonly string $availableQty;

    public function __construct(int|float|string $onHandQty, int|float|string $reservedQty, int|float|string $lockedQty)
    {
        $this->onHandQty = Decimal::of($onHandQty);
        $this->reservedQty = Decimal::of($reservedQty);
        $this->lockedQty = Decimal::of($lockedQty);
        $this->availableQty = Decimal::sub(Decimal::sub($this->onHandQty, $this->reservedQty), $this->lockedQty);
    }

    public function availableQty(): string
    {
        return $this->availableQty;
    }
}
