<?php

namespace ESolution\Inventory\Services;

use ESolution\Inventory\Models\Item;
use ESolution\Inventory\Models\PolicyOverride;

/**
 * Resolves the costing method of an item in a scope. Precedence (most specific first):
 * `costing` policy override for item+location, for the item, for the location,
 * then `inv_items.costing_method`, then `inventory.costing.default_method`.
 */
final class CostingMethodResolver
{
    public const METHODS = ['fifo', 'fefo', 'weighted_average', 'moving_average'];

    public function resolve(Item $item, ?int $locationId = null): string
    {
        $overrides = PolicyOverride::query()
            ->where('policy_type', 'costing')
            ->where(fn($query) => $query->where('item_id', $item->getKey())->orWhereNull('item_id'))
            ->where(fn($query) => $query->whereNull('location_id')
                ->when($locationId !== null, fn($query) => $query->orWhere('location_id', $locationId)))
            ->get();
        $rank = static fn(PolicyOverride $override): int => match (true) {
            $override->item_id !== null && $override->location_id !== null => 0,
            $override->item_id !== null => 1,
            $override->location_id !== null => 2,
            default => 3, // an override with neither key is not a scope; ignore it
        };
        $override = $overrides->filter(fn(PolicyOverride $override): bool => $rank($override) < 3)->sortBy($rank)->first();

        $value = $override?->value;
        $method = $override === null
            ? ($item->costing_method ?? config('inventory.costing.default_method', 'fifo'))
            : (is_array($value) ? ($value['method'] ?? null) : $value);
        if (! is_string($method) || ! in_array($method, self::METHODS, true)) {
            throw new \DomainException("Unsupported costing method for item {$item->getKey()}.");
        }

        return $method;
    }
}
