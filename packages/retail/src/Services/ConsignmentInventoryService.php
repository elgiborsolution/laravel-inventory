<?php

namespace ESolution\InventoryRetail\Services;

use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Support\Decimal;
use ESolution\InventoryRetail\DTO\ConsignmentPosition;

final class ConsignmentInventoryService
{
    public function __construct(private readonly ConsignmentTermsService $terms) {}

    public function position(int $itemId, int $warehouseId, ?int $locationId = null): ConsignmentPosition
    {
        $term = $this->terms->resolve($itemId, $locationId)
            ?? throw new \DomainException('No active Consignment terms exist for this item and location.');
        $entries = StockLedger::query()
            ->where('item_id', $itemId)
            ->where('warehouse_id', $warehouseId)
            ->when($locationId !== null, fn($query) => $query->where('storage_location_id', $locationId))
            ->get();
        $physical = Decimal::of(0);
        foreach ($entries as $entry) {
            $physical = $entry->direction === 'in' ? Decimal::add($physical, $entry->qty) : Decimal::sub($physical, $entry->qty);
        }
        $referenceValue = $term->reference_unit_cost === null
            ? Decimal::of(0)
            : Decimal::mul($physical, $term->reference_unit_cost);

        return new ConsignmentPosition($physical, $referenceValue);
    }
}
