<?php

namespace ESolution\Inventory\Services;

use ESolution\Inventory\Models\Item;
use ESolution\Inventory\Models\KitComponent;
use ESolution\Inventory\Models\Reservation;
use ESolution\Inventory\Support\Decimal;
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
                // Kept at intermediate scale: rounding happens once, after multiplying by the kit quantity.
                'per_kit' => Decimal::mul($row->qty, $item->baseUnitsPer((int) $row->uom_id), Decimal::INTERMEDIATE_SCALE),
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
    public function componentQty(string $perKit, int|float|string $kitBaseQty): string
    {
        return Decimal::mul($kitBaseQty, $perKit);
    }

    /**
     * Reserve a kit by reserving each component (locked in item id order).
     *
     * @return list<Reservation>
     */
    public function reserve(int $kitItemId, int|float|string $kitQty, int $warehouseId, string $sourceType, string $sourceId): array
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

    /**
     * Caller options for a kit line's components, from its meta `components`: a list of
     * `{item_id, batch_id?, serial_ids?}`, plus `source_storage_location_id`/`target_storage_location_id` on a
     * transfer and `loose_qty` on a count in `add_to_loose` mode. A component whose item requires a batch
     * (`batch_required_on_receipt`) or serials (`serial_required_on_receipt`/`serial_required_on_issue`) must be
     * listed. A count line needs meta `mode`: `replace` (component count = kits x qty per kit) or `add_to_loose`
     * (plus each component's counted `loose_qty`, required for every component).
     *
     * @param array<string, mixed> $meta
     * @param list<array{item: Item, per_kit: string, cost_share: string}> $components
     * @param 'post'|'transfer'|'count' $context
     * @return array<int, array{batch_id: ?int, serial_ids: list<int>, source_location_id: ?int, target_location_id: ?int, loose_qty: string}>
     *         keyed by component item id
     */
    public function componentTracking(int $kitItemId, array $meta, array $components, string $context = 'post'): array
    {
        $mode = $meta['mode'] ?? null;
        if ($context === 'count' && ! in_array($mode, ['replace', 'add_to_loose'], true)) {
            throw new \DomainException("Kit {$kitItemId} count line needs meta mode \"replace\" (components = counted kits x qty per kit) or \"add_to_loose\" (plus each component's counted loose_qty).");
        }
        if ($context !== 'count' && $mode !== null) {
            throw new \DomainException('Kit line meta mode is only used on stock count lines.');
        }
        $given = $meta['components'] ?? [];
        if (! is_array($given) || ! array_is_list($given)) {
            throw new \DomainException('Kit line meta "components" must be a list of {item_id, batch_id, serial_ids}.');
        }
        $allowed = ['item_id', 'batch_id', 'serial_ids'];
        if ($context === 'transfer') {
            $allowed = [...$allowed, 'source_storage_location_id', 'target_storage_location_id'];
        }
        if ($mode === 'add_to_loose') {
            $allowed[] = 'loose_qty';
        }
        $componentIds = array_map(fn(array $component): int => (int) $component['item']->getKey(), $components);
        $int = fn(array $entry, string $key) => isset($entry[$key]) ? filter_var($entry[$key], FILTER_VALIDATE_INT) : null;
        $tracking = [];
        $hasLoose = [];
        foreach ($given as $entry) {
            if (! is_array($entry)) {
                throw new \DomainException('Kit line meta "components" must be a list of {item_id, batch_id, serial_ids}.');
            }
            $unknown = array_diff(array_keys($entry), $allowed);
            if ($unknown !== []) {
                throw new \DomainException(in_array('source_storage_location_id', $unknown, true) || in_array('target_storage_location_id', $unknown, true)
                    ? 'Component storage locations are only accepted on kit transfer lines.'
                    : 'Kit line meta components accept only ' . implode(', ', $allowed) . '.');
            }
            $itemId = $int($entry, 'item_id');
            $serialIds = $entry['serial_ids'] ?? [];
            $options = ['batch_id' => $int($entry, 'batch_id'), 'source_location_id' => $int($entry, 'source_storage_location_id'),
                'target_location_id' => $int($entry, 'target_storage_location_id')];
            if ($itemId === null || $itemId === false || in_array(false, $options, true) || ! is_array($serialIds) || ! array_is_list($serialIds)) {
                throw new \DomainException('Kit line meta "components" must be a list of {item_id, batch_id, serial_ids}.');
            }
            $serialIds = array_map(fn($id) => filter_var($id, FILTER_VALIDATE_INT), $serialIds);
            if (in_array(false, $serialIds, true) || count(array_unique($serialIds)) !== count($serialIds)) {
                throw new \DomainException("Kit component {$itemId}: serial_ids must be distinct serial ids.");
            }
            if (! in_array($itemId, $componentIds, true)) {
                throw new \DomainException("Item {$itemId} in the kit line meta is not a component of kit {$kitItemId}.");
            }
            if (isset($tracking[$itemId])) {
                throw new \DomainException("Kit component {$itemId} is listed twice in the kit line meta.");
            }
            $loose = '0';
            if (array_key_exists('loose_qty', $entry)) {
                try {
                    $loose = Decimal::of($entry['loose_qty']);
                } catch (\DomainException) {
                    $loose = '-1';
                }
                if (Decimal::cmp($loose, 0) < 0) {
                    throw new \DomainException("Kit component {$itemId}: loose_qty must be a non-negative decimal.");
                }
            }
            $hasLoose[$itemId] = array_key_exists('loose_qty', $entry);
            $tracking[$itemId] = $options + ['serial_ids' => $serialIds, 'loose_qty' => $loose];
        }
        foreach ($components as $component) {
            $itemId = (int) $component['item']->getKey();
            $policy = $component['item']->trackingPolicy();
            if (($policy['batch_required_on_receipt'] ?? false) && ($tracking[$itemId]['batch_id'] ?? null) === null) {
                throw new \DomainException("Kit {$kitItemId} component {$itemId} requires a batch: pass meta components [{item_id: {$itemId}, batch_id: ...}] on the kit line.");
            }
            if ((($policy['serial_required_on_receipt'] ?? false) || ($policy['serial_required_on_issue'] ?? false))
                && ($tracking[$itemId]['serial_ids'] ?? []) === []) {
                throw new \DomainException("Kit {$kitItemId} component {$itemId} requires serials: pass meta components [{item_id: {$itemId}, serial_ids: [...]}] on the kit line.");
            }
            if ($mode === 'add_to_loose' && ! ($hasLoose[$itemId] ?? false)) {
                throw new \DomainException("Kit {$kitItemId} count in add_to_loose mode needs loose_qty for component {$itemId} (0 if none).");
            }
        }

        return $tracking;
    }

    /**
     * Document lines for one component: a single line, or one line per serial (exactly one serial per unit).
     * A receipt $total is split over serial lines (remainder on the last), so the lines sum to it exactly.
     *
     * @param array{batch_id: ?int, serial_ids: list<int>}|null $tracking
     * @return list<array{qty: string, bonus: string, batch_id: ?int, serial_id: ?int, total: ?string}>
     */
    public static function componentSlices(int $itemId, string $qty, string $bonus, ?array $tracking, ?string $total = null): array
    {
        $serials = $tracking['serial_ids'] ?? [];
        $batchId = $tracking['batch_id'] ?? null;
        if ($serials === []) {
            return [['qty' => $qty, 'bonus' => $bonus, 'batch_id' => $batchId, 'serial_id' => null, 'total' => $total]];
        }
        if (Decimal::cmp($bonus, 0) !== 0 || Decimal::cmp($qty, count($serials)) !== 0) {
            throw new \DomainException("Kit component {$itemId} needs one serial per unit: {$qty} units, " . count($serials) . ' serial(s), no bonus.');
        }
        $slices = [];
        $allocated = '0';
        foreach ($serials as $index => $serialId) {
            $share = $total === null ? null
                : ($index === count($serials) - 1 ? Decimal::sub($total, $allocated) : Decimal::div($total, count($serials)));
            $allocated = Decimal::add($allocated, $share ?? 0);
            $slices[] = ['qty' => '1.000000', 'bonus' => '0.000000', 'batch_id' => $batchId, 'serial_id' => $serialId, 'total' => $share];
        }

        return $slices;
    }

    public static function roundHalfUp(string $value, int $scale = 6): string
    {
        return Decimal::round($value, $scale);
    }

    public static function decimal(float|int|string $value): string
    {
        return Decimal::of($value);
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
