<?php

namespace ESolution\Inventory\Repositories;

use ESolution\Inventory\Contracts\ItemRepository;
use ESolution\Inventory\Models\Item;

final class EloquentItemRepository implements ItemRepository
{
    public function find(int $id): Item
    {
        return Item::query()->findOrFail($id);
    }

    public function lockForUpdate(array $ids): void
    {
        Item::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
    }
}
