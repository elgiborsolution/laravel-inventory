<?php

namespace ESolution\InventoryWms\Services;

use ESolution\Inventory\Support\Decimal;
use ESolution\InventoryWms\Models\ReplenishmentRule;
use ESolution\InventoryWms\Models\Task;

final class ReplenishmentScheduler
{
    public function __construct(private readonly LocationInventory $inventory) {}

    /** @return list<Task> */
    public function schedule(?int $warehouseId = null): array
    {
        $rules = ReplenishmentRule::query()
            ->where('is_active', true)
            ->when($warehouseId !== null, fn($query) => $query->where('warehouse_id', $warehouseId))
            ->orderBy('id')
            ->get();
        $created = [];
        foreach ($rules as $rule) {
            $pending = Task::query()
                ->where('type', 'replenishment')
                ->whereIn('status', ['open', 'in_progress'])
                ->where('meta->replenishment_rule_id', $rule->getKey())
                ->orderBy('id')
                ->first();
            if ($pending !== null) {
                $created[] = $pending;

                continue;
            }
            $pickQty = $this->inventory->quantity((int) $rule->pick_location_id, (int) $rule->item_id);
            if (Decimal::cmp($pickQty, $rule->minimum_qty) >= 0) {
                continue;
            }
            $sourceQty = $this->inventory->quantity((int) $rule->source_location_id, (int) $rule->item_id);
            $qty = Decimal::min(Decimal::sub($rule->target_qty, $pickQty), $sourceQty);
            if (Decimal::cmp($qty, 0) <= 0) {
                continue;
            }
            // Same key format as the float-era sprintf('%0.6F'): both quantities are 6-decimal strings.
            $key = "replenishment:{$rule->getKey()}:pick:{$pickQty}:source:{$sourceQty}";
            $created[] = Task::query()->firstOrCreate(['idempotency_key' => $key], [
                'type' => 'replenishment',
                'warehouse_id' => $rule->warehouse_id,
                'item_id' => $rule->item_id,
                'qty' => $qty,
                'from_location_id' => $rule->source_location_id,
                'to_location_id' => $rule->pick_location_id,
                'meta' => ['replenishment_rule_id' => $rule->getKey()],
            ]);
        }

        return $created;
    }
}
