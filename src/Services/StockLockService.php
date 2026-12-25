<?php

namespace ESolution\Inventory\Services;

use ESolution\Inventory\Models\DocumentLine;
use ESolution\Inventory\Models\Item;
use ESolution\Inventory\Models\Organization;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Models\StockLock;
use ESolution\Inventory\Models\StorageLocation;
use ESolution\Inventory\Support\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * Quantity locks (e.g. QC hold) keep locked_qty out of outbound movements; freezes (e.g. a count session)
 * block every movement except stock counts. Scope is a warehouse (inv_organizations) or a rack
 * (inv_storage_locations). Lock changes and postings serialize on the warehouse row.
 */
final class StockLockService
{
    private const COUNT_TYPES = ['stock_count', 'stock_opname'];

    public function lock(int $itemId, string $scopeType, int $scopeId, int|float|string $qty, ?string $reason = null, ?\DateTimeInterface $expiresAt = null): StockLock
    {
        $qty = Decimal::of($qty);
        if (Decimal::cmp($qty, 0) <= 0) {
            throw new \DomainException('Locked quantity must be positive.');
        }

        return $this->create($itemId, $scopeType, $scopeId, 'quantity', $qty, $reason, $expiresAt);
    }

    public function freeze(?int $itemId, string $scopeType, int $scopeId, ?string $reason = null, ?\DateTimeInterface $expiresAt = null): StockLock
    {
        return $this->create($itemId, $scopeType, $scopeId, 'freeze', Decimal::of(0), $reason, $expiresAt);
    }

    /** Ends a lock or freeze; the row is kept (expired now) as history. Repeating it is a no-op. */
    public function unlock(int $lockId): StockLock
    {
        return DB::transaction(function () use ($lockId): StockLock {
            $lock = StockLock::query()->lockForUpdate()->findOrFail($lockId);
            $this->lockWarehouse($lock->scope_type, (int) $lock->scope_id);
            if ($lock->expires_at === null || $lock->expires_at->isFuture()) {
                $lock->forceFill(['expires_at' => now()])->save();
            }

            return $lock->refresh();
        }, 3);
    }

    /**
     * Take the shared warehouse locks of a multi-warehouse movement up front in ascending id order, so it
     * cannot deadlock with a freeze/lock (exclusive) on another of its warehouses. Callers retry on deadlock.
     *
     * @param list<int> $warehouseIds
     */
    public function lockWarehouses(array $warehouseIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $warehouseIds)));
        sort($ids);
        if ($ids !== []) {
            Organization::query()->whereIn('id', $ids)->orderBy('id')->sharedLock()->get();
        }
    }

    /** Called by posting for each stock movement, inside the posting transaction. */
    public function assertMovementAllowed(DocumentLine $line, string $direction, string $documentType, int|float|string $baseQty): void
    {
        if (in_array($documentType, self::COUNT_TYPES, true)) {
            return;
        }
        $itemId = (int) $line->item_id;
        $warehouseId = (int) $line->warehouse_id;
        $locationId = $line->storage_location_id === null ? null : (int) $line->storage_location_id;
        // Shared lock: concurrent postings proceed, a lock/freeze being created waits (and vice versa).
        Organization::query()->whereKey($warehouseId)->sharedLock()->first();

        if (StockLock::query()->activeFor($itemId, $warehouseId, $locationId)->where('mode', 'freeze')->exists()) {
            throw new \DomainException('Stock is frozen at this scope.');
        }
        if ($direction !== 'out') {
            return;
        }
        $checks = [[null, StockLock::query()->activeFor($itemId, $warehouseId)]];
        if ($locationId !== null) {
            $checks[] = [$locationId, $this->rackLocks($itemId, $locationId)];
        }
        foreach ($checks as [$rack, $locks]) {
            $locked = Decimal::of($locks->where('mode', 'quantity')->sum('locked_qty'));
            if (Decimal::cmp($locked, 0) <= 0) {
                continue;
            }
            [$onHand] = StockLedger::signedTotals(StockLedger::query()->where('item_id', $itemId)->where('warehouse_id', $warehouseId)
                ->when($rack !== null, fn($query) => $query->where('storage_location_id', $rack)));
            if (Decimal::cmp(Decimal::sub($onHand, $baseQty), $locked) < 0) {
                throw new \DomainException('Movement would consume locked stock.');
            }
        }
    }

    private function create(?int $itemId, string $scopeType, int $scopeId, string $mode, string $qty, ?string $reason, ?\DateTimeInterface $expiresAt): StockLock
    {
        return DB::transaction(function () use ($itemId, $scopeType, $scopeId, $mode, $qty, $reason, $expiresAt): StockLock {
            // Same order as posting (item, then warehouse) so the two never deadlock.
            if ($itemId !== null) {
                Item::query()->lockForUpdate()->findOrFail($itemId);
            }
            $warehouseId = $this->lockWarehouse($scopeType, $scopeId);
            if ($mode === 'quantity' && $itemId !== null) {
                $rack = $scopeType === 'rack' ? $scopeId : null;
                [$onHand] = StockLedger::signedTotals(StockLedger::query()->where('item_id', $itemId)->where('warehouse_id', $warehouseId)
                    ->when($rack !== null, fn($query) => $query->where('storage_location_id', $rack)));
                $locked = ($rack === null
                    ? StockLock::query()->activeFor($itemId, $warehouseId)
                    : $this->rackLocks($itemId, $rack))->where('mode', 'quantity')->sum('locked_qty');
                if (Decimal::cmp(Decimal::sub($onHand, $locked), $qty) < 0) {
                    throw new \DomainException('Cannot lock more than the unlocked on-hand quantity.');
                }
            }

            return StockLock::create([
                'item_id' => $itemId, 'scope_type' => $scopeType, 'scope_id' => $scopeId, 'mode' => $mode,
                'locked_qty' => $qty, 'reason' => $reason, 'expires_at' => $expiresAt,
            ]);
        }, 3);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<StockLock> */
    private function rackLocks(int $itemId, int $rack): \Illuminate\Database\Eloquent\Builder
    {
        return StockLock::query()->where('scope_type', 'rack')->where('scope_id', $rack)
            ->where(fn($query) => $query->whereNull('item_id')->orWhere('item_id', $itemId))
            ->where(fn($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    private function lockWarehouse(string $scopeType, int $scopeId): int
    {
        $warehouseId = match ($scopeType) {
            'warehouse' => $scopeId,
            'rack' => (int) StorageLocation::query()->findOrFail($scopeId)->organization_id,
            default => throw new \DomainException('Stock lock scope must be warehouse or rack.'),
        };
        Organization::query()->lockForUpdate()->findOrFail($warehouseId);

        return $warehouseId;
    }
}
