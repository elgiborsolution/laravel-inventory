<?php

namespace ESolution\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class Item extends Model
{
    protected $table = 'inv_items';
    protected $guarded = [];
    protected $casts = ['tracking' => 'array','is_active' => 'boolean'];
    public function category(): BelongsTo
    {
        return $this->belongsTo(ItemCategory::class, 'item_category_id');
    } public function baseUom(): BelongsTo
    {
        return $this->belongsTo(Uom::class, 'base_uom_id');
    }

    /**
     * Effective tracking rules: the category's `policies.tracking` defaults overridden key-by-key by the item's `tracking`.
     *
     * @return array<string, mixed>
     */
    public function trackingPolicy(): array
    {
        $category = $this->item_category_id === null ? null : ItemCategory::query()->find($this->item_category_id);
        $categoryPolicies = $category === null ? [] : (array) ($category->policies ?? []);

        return array_replace((array) ($categoryPolicies['tracking'] ?? []), (array) ($this->tracking ?? []));
    }

    /**
     * Base units per one unit of $uomId (BOX of 12 => 12.0), from inv_uom_conversions.
     * shortcut: direct or inverse conversion rows only, no multi-hop paths; add graph search if hosts need chains.
     */
    public function baseUnitsPer(int $uomId): float
    {
        $baseUomId = (int) $this->base_uom_id;
        if ($uomId === $baseUomId) {
            return 1.0;
        }
        $conversions = DB::table('inv_uom_conversions')->where('item_id', $this->getKey());
        $factor = (clone $conversions)->where('from_uom_id', $uomId)->where('to_uom_id', $baseUomId)->value('factor');
        if ($factor !== null && (float) $factor > 0) {
            return (float) $factor;
        }
        $inverse = (clone $conversions)->where('from_uom_id', $baseUomId)->where('to_uom_id', $uomId)->value('factor');
        if ($inverse !== null && (float) $inverse > 0) {
            return 1 / (float) $inverse;
        }

        throw new \DomainException("Item {$this->getKey()} has no conversion from UOM {$uomId} to its base UOM.");
    }

    /** Quantity in $uomId converted to base units, rounded to the ledger's 6 decimals so inverse factors don't drift. */
    public function toBaseQty(float $qty, int $uomId): float
    {
        return round($qty * $this->baseUnitsPer($uomId), 6);
    }
}
