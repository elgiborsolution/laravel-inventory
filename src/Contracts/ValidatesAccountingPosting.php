<?php

namespace ESolution\Inventory\Contracts;

use ESolution\Inventory\DTO\AccountingPostingData;
use ESolution\Inventory\Models\Document;

/**
 * Optional for AccountingBridge implementations: called inside the inventory transaction
 * (before the journal is posted after commit) so invalid mappings still roll the posting back.
 */
interface ValidatesAccountingPosting
{
    public function validate(Document $document, AccountingPostingData $data): void;
}
