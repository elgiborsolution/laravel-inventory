<?php

namespace ESolution\Inventory\Models;

use Illuminate\Database\Eloquent\Model;

final class PolicyOverride extends Model
{
    protected $table = 'inv_policy_overrides';

    protected $guarded = [];

    protected $casts = ['value' => 'array'];

    protected static function booted(): void
    {
        static::saving(function (self $override): void {
            if ($override->policy_type === 'costing' && $override->location_id !== null) {
                \ESolution\Inventory\Services\CostingMethodResolver::assertLocationOverridesAllowed();
            }
        });
    }
}
