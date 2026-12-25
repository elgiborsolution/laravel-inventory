<?php

namespace ESolution\Inventory\Models;

use ESolution\Inventory\Support\Decimal;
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
     * Base units per one unit of $uomId (BOX of 12 => "12.000000"), from inv_uom_conversions; a decimal string
     * (float before 3.2), inverse factors at the intermediate scale.
     * shortcut: direct or inverse conversion rows only, no multi-hop paths; add graph search if hosts need chains.
     */
    public function baseUnitsPer(int $uomId): string
    {
        $baseUomId = (int) $this->base_uom_id;
        if ($uomId === $baseUomId) {
            return Decimal::of(1);
        }
        $conversions = DB::table('inv_uom_conversions')->where('item_id', $this->getKey());
        $factor = (clone $conversions)->where('from_uom_id', $uomId)->where('to_uom_id', $baseUomId)->value('factor');
        if ($factor !== null && Decimal::cmp($factor, 0) > 0) {
            return Decimal::of($factor);
        }
        $inverse = (clone $conversions)->where('from_uom_id', $baseUomId)->where('to_uom_id', $uomId)->value('factor');
        if ($inverse !== null && Decimal::cmp($inverse, 0) > 0) {
            return Decimal::div(1, $inverse, Decimal::INTERMEDIATE_SCALE);
        }

        throw new \DomainException("Item {$this->getKey()} has no conversion from UOM {$uomId} to its base UOM.");
    }

    /** Quantity in $uomId converted to base units, rounded to the ledger's 6 decimals so inverse factors don't drift. */
    public function toBaseQty(int|float|string $qty, int $uomId): string
    {
        return Decimal::mul($qty, $this->baseUnitsPer($uomId));
    }
}
