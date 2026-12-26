<?php

namespace ESolution\Inventory\Contracts;

/**
 * Optional for an AccountingJournalGateway: read a mapping key from the accounting catalog. laravel-accounting
 * uses a payload account_id only for an `is_dynamic` key, so transfer journals check it before posting.
 */
interface InspectsMappingKeys
{
    /** @return array{is_dynamic: bool, account_id: ?string}|null null when the key does not exist */
    public function mappingKey(string $mappingKey): ?array;
}
