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
        if ($override?->location_id !== null) {
            self::assertLocationOverridesAllowed();
        }

        $value = $override?->value;
        $method = $override === null
            ? ($item->costing_method ?? config('inventory.costing.default_method', 'fifo'))
            : (is_array($value) ? ($value['method'] ?? null) : $value);
        if (! is_string($method) || ! in_array($method, self::METHODS, true)) {
            throw new \DomainException("Unsupported costing method for item {$item->getKey()}.");
        }

        return $method;
    }

    /**
     * The method is resolved per cost pool: a location (rack) override is only valid when every rack is
     * its own pool. Under warehouse scope it would mix methods inside one pool and corrupt its value.
     */
    public static function assertLocationOverridesAllowed(): void
    {
        if (config('inventory.costing.scope', 'warehouse') !== 'rack') {
            throw new \DomainException('Location costing overrides require inventory.costing.scope = rack; the costing method is resolved per cost pool.');
        }
    }

    /** @return list<string> configuration errors in stored costing overrides */
    public function overrideErrors(): array
    {
        // Config-only check before migrations have run.
        $exists = \Illuminate\Support\Facades\Schema::hasTable((new PolicyOverride())->getTable())
            && PolicyOverride::query()->where('policy_type', 'costing')->whereNotNull('location_id')->exists();
        if (! $exists) {
            return [];
        }
        try {
            self::assertLocationOverridesAllowed();
        } catch (\DomainException $exception) {
            return [$exception->getMessage()];
        }

        return [];
    }
}
