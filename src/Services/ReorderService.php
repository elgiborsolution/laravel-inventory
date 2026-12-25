<?php

namespace ESolution\Inventory\Services;

use ESolution\Inventory\Events\ReorderPointReached;
use ESolution\Inventory\Models\ReorderNotification;
use ESolution\Inventory\Models\ReorderRule;
use ESolution\Inventory\Support\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * Opens one notification per rule when available stock (on-hand - reserved - locked) is at or below
 * the reorder point, and resolves it when stock recovers. Safe to run repeatedly or concurrently.
 */
final class ReorderService
{
    public function __construct(private readonly StockAvailabilityService $availability) {}

    /** @return list<ReorderNotification> notifications opened by this run */
    public function check(): array
    {
        $opened = [];
        foreach (ReorderRule::query()->where('is_active', true)->orderBy('id')->lazyById() as $rule) {
            $notification = DB::transaction(function () use ($rule): ?ReorderNotification {
                $rule = ReorderRule::query()->lockForUpdate()->findOrFail($rule->id);
                $available = $this->availability->forItem((int) $rule->item_id, (int) $rule->warehouse_id)->availableQty();
                $open = ReorderNotification::query()->where('open_key', $rule->id)->first();
                if (Decimal::cmp($available, $rule->reorder_point) > 0) {
                    $open?->forceFill(['open_key' => null, 'resolved_at' => now()])->save();

                    return null;
                }
                if ($open !== null) {
                    return null;
                }
                $notification = ReorderNotification::create([
                    'reorder_rule_id' => $rule->id, 'available_qty' => $available,
                    'reorder_point' => $rule->reorder_point, 'open_key' => $rule->id,
                ]);
                DB::afterCommit(static fn() => event(new ReorderPointReached($notification)));

                return $notification;
            }, 3);
            if ($notification !== null) {
                $opened[] = $notification;
            }
        }

        return $opened;
    }
}
