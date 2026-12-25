<?php

namespace ESolution\InventoryProject\Services;

use ESolution\Inventory\Models\Reservation;
use ESolution\Inventory\Support\Decimal;
use ESolution\InventoryProject\DTO\AllocationTotals;
use ESolution\InventoryProject\Models\ProjectAllocation;

final class ProjectAllocationReport
{
    public function totals(
        string $projectType,
        string $projectId,
        ?int $siteId = null,
        ?int $itemId = null,
    ): AllocationTotals {
        $allocations = ProjectAllocation::query()
            ->where('project_type', $projectType)
            ->where('project_id', $projectId)
            ->when($siteId !== null, fn($query) => $query->where('site_id', $siteId))
            ->when($itemId !== null, fn($query) => $query->where('item_id', $itemId))
            ->get();

        $allocated = Decimal::of(0);
        $consumed = Decimal::of(0);
        $released = Decimal::of(0);
        foreach ($allocations as $allocation) {
            $reservation = Reservation::query()
                ->with('consumptions')
                ->findOrFail($allocation->reservation_id);
            $allocated = Decimal::add($allocated, $reservation->reserved_qty);
            $consumed = Decimal::add($consumed, Decimal::sum($reservation->consumptions->pluck('qty')));
            $released = Decimal::add($released, $reservation->released_qty ?? 0);
        }

        return new AllocationTotals(
            allocatedQty: $allocated,
            consumedQty: $consumed,
            releasedQty: $released,
            remainingQty: Decimal::sub(Decimal::sub($allocated, $consumed), $released),
            allocationCount: $allocations->count(),
        );
    }
}
