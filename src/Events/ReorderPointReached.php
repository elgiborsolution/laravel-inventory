<?php

namespace ESolution\Inventory\Events;

use ESolution\Inventory\Models\ReorderNotification;

/** Dispatched after commit, once per open notification. Inventory never creates a purchase document. */
final class ReorderPointReached
{
    public function __construct(public readonly ReorderNotification $notification) {}
}
