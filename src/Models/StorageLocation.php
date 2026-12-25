<?php

namespace ESolution\Inventory\Models;

use ESolution\Inventory\Services\ConfigurationDepthResolver;
use Illuminate\Database\Eloquent\Model;

class StorageLocation extends Model
{
    protected $table = 'inv_storage_locations';
    protected $guarded = [];
    protected $casts = ['is_active' => 'boolean'];

    protected static function booted(): void
    {
        static::saving(function (self $node): void {
            if ($node->exists && ! $node->isDirty(['type', 'parent_id', 'organization_id'])) {
                return;
            }
            $warehouse = Organization::query()->findOrFail($node->organization_id);
            if ($warehouse->type !== 'warehouse') {
                throw new \DomainException('Storage locations must belong to a warehouse organization.');
            }
            $parent = $node->parent_id === null ? null : self::query()->findOrFail($node->parent_id);
            if ($parent !== null && (int) $parent->organization_id !== (int) $node->organization_id) {
                throw new \DomainException('A storage location parent must belong to the same warehouse.');
            }
            app(ConfigurationDepthResolver::class)->assertNodeLevel('storage', (string) $node->type, $parent?->type, $parent === null || $parent->is_active);
        });
    }
}
