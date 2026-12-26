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
        if (isset($values['meta']['components']) && is_array($values['meta']['components'])) {
            $values['meta']['components'] = self::canonicalComponents($values['meta']['components']);
        }

        return $values;
    }

    /**
     * Idempotency hash of kit line component options: ids as canonical integer strings, serial_ids sorted,
     * loose_qty as a decimal string, keys and components ordered; anything invalid stays raw for validation.
     *
     * @param array<mixed> $components
     * @return array<mixed>
     */
    private static function canonicalComponents(array $components): array
    {
        $id = static fn(mixed $value): mixed => filter_var($value, FILTER_VALIDATE_INT) === false ? $value : (string) (int) $value;
        foreach ($components as &$entry) {
            if (! is_array($entry)) {
                continue;
            }
            foreach (['item_id', 'batch_id', 'source_storage_location_id', 'target_storage_location_id'] as $key) {
                if (isset($entry[$key])) {
                    $entry[$key] = $id($entry[$key]);
                }
            }
            if (isset($entry['serial_ids']) && is_array($entry['serial_ids'])) {
                $entry['serial_ids'] = array_map($id, $entry['serial_ids']);
                sort($entry['serial_ids']);
            }
            if (array_key_exists('loose_qty', $entry)) {
                $loose = $entry['loose_qty'];
                $entry['loose_qty'] = is_int($loose) || is_float($loose) || is_string($loose) ? self::canonical($loose) : $loose;
            }
            ksort($entry);
        }
        unset($entry);
        $itemKey = static fn(mixed $entry): string => is_array($entry) && is_string($entry['item_id'] ?? null) ? $entry['item_id'] : '';
        usort($components, static fn(mixed $a, mixed $b): int => strnatcmp($itemKey($a), $itemKey($b)));

        return $components;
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
