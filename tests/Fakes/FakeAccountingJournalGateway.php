<?php

namespace ESolution\Inventory\Tests\Fakes;

use ESolution\Inventory\Contracts\AccountingJournalGateway;
use ESolution\Inventory\Contracts\FindsReversalJournal;
use ESolution\Inventory\Contracts\InspectsMappingKeys;
use RuntimeException;
use Throwable;

final class FakeAccountingJournalGateway implements AccountingJournalGateway, FindsReversalJournal, InspectsMappingKeys
{
    /** @var list<array{payload: array<string, mixed>, tenant: mixed}> */
    public array $posts = [];

    /** @var list<array{journal_id: string, reason: string, tenant: mixed}> */
    public array $reversals = [];

    public ?Throwable $postException = null;

    public ?string $originalJournalId = null;

    /** @var list<?string> results returned by successive lookups before falling back to recorded journals */
    public array $lookupSequence = [];

    public bool $rejectDuplicateReversal = true;

    /** @var array<string, array{is_dynamic: bool, account_id: ?string}> catalog rows; unlisted keys count as dynamic */
    public array $mappingKeys = [];

    /** @var array<string, string> journal ids by "source_type#source_id", like acc_journal_entries */
    private array $journalsBySource = [];

    public function post(array $payload, mixed $tenantIdentity = null): string
    {
        if ($this->postException !== null) {
            throw $this->postException;
        }

        $this->posts[] = ['payload' => $payload, 'tenant' => $tenantIdentity];
        $id = 'journal-' . count($this->posts);
        $this->journalsBySource[($payload['source_type'] ?? '') . '#' . ($payload['source_id'] ?? '')] = $id;

        return $id;
    }

    public function reverse(string $journalId, string $reason, mixed $tenantIdentity = null): void
    {
        if ($this->rejectDuplicateReversal && $this->reversals !== []) {
            throw new RuntimeException('Journal has already been reversed.');
        }

        $this->reversals[] = ['journal_id' => $journalId, 'reason' => $reason, 'tenant' => $tenantIdentity];
    }

    public function mappingKey(string $mappingKey): ?array
    {
        return $this->mappingKeys[$mappingKey] ?? ['is_dynamic' => true, 'account_id' => null];
    }

    public function findReversalJournalId(string $journalId): ?string
    {
        return in_array($journalId, array_column($this->reversals, 'journal_id'), true) ? 'reversal-of-' . $journalId : null;
    }

    public function findOriginalJournalId(string $sourceType, int|string $sourceId): ?string
    {
        if ($this->lookupSequence !== []) {
            return array_shift($this->lookupSequence);
        }

        return $this->originalJournalId ?? $this->journalsBySource[$sourceType . '#' . $sourceId] ?? null;
    }
}
