<?php

namespace ESolution\Inventory\Services;

use ESolution\Inventory\Models\Item;
use ESolution\Inventory\Models\KitComponent;
use ESolution\Inventory\Models\Reservation;
use Illuminate\Support\Facades\DB;

/**
 * Bundle/Kit: a non-stocked parent item (item_type `kit`) whose stock lives in its components.
 * Quantity math uses bcmath at the ledger's 6-decimal scale.
 */
final class KitService
{
    public function __construct(
        private readonly StockAvailabilityService $availability,
        private readonly ReservationService $reservations,
    ) {}

    /**
     * Replace a kit's component bill.
     *
     * @param list<array{item_id: int, qty: float|int|string, uom_id: int, cost_share?: float|int|string|null}> $components
     *        qty is per one kit base unit; cost_share weights the kit receipt cost (default equal per component)
     */
    public function define(int $kitItemId, array $components): void
    {
        DB::transaction(function () use ($kitItemId, $components): void {
            $kit = Item::query()->lockForUpdate()->findOrFail($kitItemId);
            if ($kit->item_type !== 'kit') {
                throw new \DomainException('Kit components can only be defined on an item of type kit.');
            }
            if ($components === []) {
                throw new \DomainException('A kit needs at least one component.');
            }
            $current = KitComponent::query()->where('kit_item_id', $kitItemId)->pluck('component_item_id');
            if ($current->isNotEmpty() && Reservation::query()->whereIn('item_id', $current)->where('status', 'active')
                ->whereRaw('reserved_qty - consumed_qty - released_qty > 0')->exists()) {
                // shortcut: reservations are not linked to the kit, so any open component reservation blocks; link them if this is too strict.
                throw new \DomainException("Kit {$kitItemId} has open reservations on its components; release or consume them before changing the bill.");
            }
            $rows = [];
            foreach ($components as $component) {
                $componentId = (int) $component['item_id'];
                if ($componentId === $kitItemId) {
                    throw new \DomainException('A kit cannot contain itself.');
                }
                if (isset($rows[$componentId])) {
                    throw new \DomainException('A kit component may only appear once.');
                }
                if ($this->reaches($componentId, $kitItemId)) {
                    throw new \DomainException('Kit components cannot form a cycle.');
                }
                $item = Item::query()->findOrFail($componentId);
                if ($item->item_type !== 'stock') {
                    throw new \DomainException('Kit components must be stock items.');
                }
                $qty = self::decimal($component['qty']);
                if (bccomp($qty, '0', 6) <= 0) {
                    throw new \DomainException('Kit component quantity per kit must be greater than zero.');
                }
                $item->baseUnitsPer((int) $component['uom_id']);
                $share = isset($component['cost_share']) ? self::decimal($component['cost_share']) : null;
                if ($share !== null && bccomp($share, '0', 6) <= 0) {
                    throw new \DomainException('Kit component cost share must be greater than zero.');
                }
                $rows[$componentId] = ['kit_item_id' => $kitItemId, 'component_item_id' => $componentId, 'qty' => $qty, 'uom_id' => (int) $component['uom_id'], 'cost_share' => $share];
            }
            KitComponent::query()->where('kit_item_id', $kitItemId)->delete();
            foreach ($rows as $row) {
                KitComponent::create($row);
            }
        });
    }

    public function isKit(int $itemId): bool
    {
        return Item::query()->whereKey($itemId)->value('item_type') === 'kit';
    }

    /**
     * Components ordered by item id (the lock order), with the component base quantity per one kit base unit.
     *
     * @return list<array{item: Item, per_kit: string, cost_share: string}>
     */
    public function components(int $kitItemId): array
    {
        $components = [];
        foreach (KitComponent::query()->where('kit_item_id', $kitItemId)->orderBy('component_item_id')->get() as $row) {
            $item = Item::query()->findOrFail($row->component_item_id);
            if ($item->item_type !== 'stock') {
                throw new \DomainException("Kit {$kitItemId} component {$item->getKey()} is no longer a stock item.");
            }
            $components[] = [
                'item' => $item,
                'per_kit' => bcmul((string) $row->qty, self::decimal($item->baseUnitsPer((int) $row->uom_id)), 6),
                'cost_share' => $row->cost_share === null ? '1' : self::decimal($row->cost_share),
            ];
        }
        if ($components === []) {
            throw new \DomainException("Kit {$kitItemId} has no components.");
        }

        return $components;
    }

    /**
     * Lock $lockIds (from lockIds(), read before the transaction: a plain read inside it would pin a stale
     * MySQL snapshot) as the transaction's first read, then re-check the kit bill now that the kit rows are
     * locked, which also blocks a concurrent define().
     *
     * @param list<int> $itemIds
     * @param list<int> $lockIds
     */
    public function lockItems(array $itemIds, array $lockIds): void
    {
        Item::query()->whereIn('id', $lockIds)->orderBy('id')->lockForUpdate()->get();
        if (array_diff($this->lockIds($itemIds), $lockIds) !== []) {
            throw new \RuntimeException('Kit components changed while posting; retry the operation.');
        }
    }

    /**
     * Item ids to lock for a set of document items: the items plus every kit component.
     *
     * @param list<int> $itemIds
     * @return list<int>
     */
    public function lockIds(array $itemIds): array
    {
        $componentIds = KitComponent::query()->whereIn('kit_item_id', $itemIds)->pluck('component_item_id')
            ->map(fn($id): int => (int) $id)->all();
        $ids = array_values(array_unique(array_merge($itemIds, $componentIds)));
        sort($ids);

        return $ids;
    }

    /** Whole kits available in a warehouse: min over components of floor(component available / qty per kit). */
    public function availability(int $kitItemId, int $warehouseId): int
    {
        $kits = null;
        foreach ($this->components($kitItemId) as $component) {
            $available = self::decimal($this->availability->forItem((int) $component['item']->getKey(), $warehouseId)->availableQty());
            $whole = max(0, (int) bcdiv($available, $component['per_kit'], 0));
            $kits = $kits === null ? $whole : min($kits, $whole);
        }

        return (int) $kits;
    }

    /** Component base quantity for $kitBaseQty kits. */
    public function componentQty(string $perKit, float $kitBaseQty): float
    {
        return (float) bcmul(self::decimal($kitBaseQty), $perKit, 6);
    }

    /**
     * Reserve a kit by reserving each component (locked in item id order).
     *
     * @return list<Reservation>
     */
    public function reserve(int $kitItemId, float $kitQty, int $warehouseId, string $sourceType, string $sourceId): array
    {
        if (! $this->isKit($kitItemId)) {
            throw new \DomainException('Only an item of type kit can be reserved as a kit.');
        }
        $lockIds = $this->lockIds([$kitItemId]);

        return DB::transaction(function () use ($kitItemId, $kitQty, $warehouseId, $sourceType, $sourceId, $lockIds): array {
            $this->lockItems([$kitItemId], $lockIds);
            $reservations = [];
            foreach ($this->components($kitItemId) as $component) {
                $reservations[] = $this->reservations->reserve(
                    (int) $component['item']->getKey(),
                    $this->componentQty($component['per_kit'], $kitQty),
                    $warehouseId,
                    $sourceType,
                    $sourceId,
                );
            }

            return $reservations;
        }, 3);
    }

    /**
     * Split $total by the components' cost shares (rounded half-up to 6 dp, remainder on the last share,
     * so the shares sum exactly to $total).
     *
     * @param list<array{cost_share: string}> $components
     * @return list<string>
     */
    public static function splitCost(string $total, array $components): array
    {
        $weights = array_column($components, 'cost_share');
        $sum = array_reduce($weights, fn(string $carry, string $weight): string => bcadd($carry, $weight, 6), '0');
        $shares = [];
        $allocated = '0';
        foreach ($weights as $index => $weight) {
            $share = $index === count($weights) - 1
                ? bcsub($total, $allocated, 6)
                : self::roundHalfUp(bcdiv(bcmul($total, $weight, 12), $sum, 12));
            $allocated = bcadd($allocated, $share, 6);
            $shares[] = $share;
        }

        return $shares;
    }

    public static function roundHalfUp(string $value, int $scale = 6): string
    {
        $half = '0.' . str_repeat('0', $scale) . '5';

        return bcadd($value, str_starts_with($value, '-') ? '-' . $half : $half, $scale);
    }

    public static function decimal(float|int|string $value): string
    {
        if (! is_numeric($value) || ! is_finite((float) $value)) {
            throw new \DomainException('Kit quantities must be finite numbers.');
        }

        return number_format((float) $value, 6, '.', '');
    }

    private function reaches(int $from, int $target): bool
    {
        $seen = [];
        $stack = [$from];
        while ($stack !== []) {
            $current = array_pop($stack);
            if ($current === $target) {
                return true;
            }
            if (isset($seen[$current])) {
                continue;
            }
            $seen[$current] = true;
            foreach (KitComponent::query()->where('kit_item_id', $current)->pluck('component_item_id') as $next) {
                $stack[] = (int) $next;
            }
        }

        return false;
    }
}
