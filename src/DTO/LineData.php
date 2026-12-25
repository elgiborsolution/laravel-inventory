<?php

namespace ESolution\Inventory\DTO;

use ESolution\Inventory\Support\Decimal;

/**
 * Quantities and money accept int, float or a decimal string; posting normalises them to 6-decimal strings.
 * $totalCost (inbound only) books the line at exactly that amount; unit cost is then derived for display.
 */
final class LineData implements \JsonSerializable
{
    public function __construct(
        public int $itemId,
        public int $uomId,
        public int $warehouseId,
        public int|float|string $qty,
        public ?int $storageLocationId = null,
        public int|float|string $qtyBonus = 0.0,
        public int|float|string|null $unitCost = null,
        public ?int $batchId = null,
        public ?int $serialId = null,
        public array $meta = [],
        public int|float|string|null $transactionPrice = null,
        public int|float|string $discountPerUnit = 0.0,
        public int|float|string|null $totalCost = null,
    ) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $values = get_object_vars($this);
        foreach (['qty', 'qtyBonus', 'unitCost', 'transactionPrice', 'discountPerUnit', 'totalCost'] as $key) {
            $values[$key] = self::canonical($values[$key]);
        }
        if ($values['transactionPrice'] === null && $values['discountPerUnit'] === '0.000000') {
            unset($values['transactionPrice'], $values['discountPerUnit']);
        }
        if ($values['totalCost'] === null) {
            unset($values['totalCost']);
        }

        return $values;
    }

    /** Idempotency hash: equal decimals (5, 5.0, '5.000000') hash alike; invalid input stays raw so validation reports it. */
    public static function canonical(int|float|string|null $value): ?string
    {
        if ($value === null) {
            return null;
        }
        try {
            return Decimal::of($value);
        } catch (\DomainException) {
            return is_string($value) ? $value : var_export($value, true);
        }
    }
}
