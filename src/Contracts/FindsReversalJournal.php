<?php

namespace ESolution\Inventory\Contracts;

/**
 * Optional for an AccountingJournalGateway: find the reversing journal of $journalId, so a reversal
 * document's journal sync is idempotent. Without it the bridge relies on the accounting package
 * rejecting a second reversal.
 */
interface FindsReversalJournal
{
    public function findReversalJournalId(string $journalId): ?string;
}
