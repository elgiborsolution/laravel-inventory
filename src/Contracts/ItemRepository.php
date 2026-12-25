<?php

namespace ESolution\Inventory\Contracts;

use ESolution\Inventory\Models\Item;

interface ItemRepository
{
    public function find(int $id): Item;

    /**
     * Row-locks items in id order (the portable lock anchor for stock mutations). Call inside a transaction.
     *
     * @param list<int> $ids
     */
    public function lockForUpdate(array $ids): void;
}
