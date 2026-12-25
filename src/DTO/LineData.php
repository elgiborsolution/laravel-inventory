<?php

namespace ESolution\Inventory\DTO;

/** Quantities and money accept int, float or a decimal string; posting normalises them to 6-decimal strings. */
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
    ) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $values = get_object_vars($this);
        foreach (['qty', 'qtyBonus', 'unitCost', 'transactionPrice', 'discountPerUnit'] as $key) {
            // Idempotency hash only: ints hash as floats, as when these properties were float-typed (pre-4.0 documents).
            if (is_int($values[$key])) {
                $values[$key] = (float) $values[$key];
            }
        }
        if ($values['transactionPrice'] === null && $values['discountPerUnit'] === 0.0) {
            unset($values['transactionPrice'], $values['discountPerUnit']);
        }

        return $values;
    }
}
