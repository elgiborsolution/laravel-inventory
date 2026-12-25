<?php

namespace ESolution\Inventory\Events;

use ESolution\Inventory\Models\Document;

/** A posted document's journal could not be created after commit; retry with inventory:accounting:sync. */
final class AccountingSyncFailed
{
    public function __construct(public readonly Document $document, public readonly \Throwable $exception) {}
}
