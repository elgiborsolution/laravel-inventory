<?php

namespace ESolution\Inventory\Models;

use ESolution\Inventory\Services\ConfigurationDepthResolver;
use Illuminate\Database\Eloquent\Model;

class Organization extends Model
{
    protected $table = 'inv_organizations';
    protected $guarded = [];
    protected $casts = ['is_active' => 'boolean'];

    protected static function booted(): void
    {
        static::saving(function (self $node): void {
            if ($node->exists && ! $node->isDirty(['type', 'parent_id'])) {
                return;
            }
            $parent = $node->parent_id === null ? null : self::query()->findOrFail($node->parent_id);
            app(ConfigurationDepthResolver::class)->assertNodeLevel('organization', (string) $node->type, $parent?->type, $parent === null || $parent->is_active);
        });
    }
}
