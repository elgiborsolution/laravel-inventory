<?php

namespace ESolution\Inventory\Bridges;

use ESolution\Inventory\Contracts\AccountingJournalGateway;
use ESolution\Inventory\Contracts\FindsReversalJournal;
use ESolution\Inventory\Contracts\InspectsMappingKeys;
use ESolution\Inventory\Support\AccountingCatalog;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class LaravelAccountingJournalGateway implements AccountingJournalGateway, FindsReversalJournal, InspectsMappingKeys
{
    private const JOURNAL_SERVICE = 'ESolution\\LaravelAccounting\\Services\\JournalService';

    public function __construct(private readonly Container $container) {}

    public function post(array $payload, mixed $tenantIdentity = null): string
    {
        $service = $this->journalService();
        $tenantKey = config('inventory.accounting.tenant_payload_key');
        if (is_string($tenantKey) && $tenantKey !== '' && $tenantIdentity !== null) {
            $payload[$tenantKey] = $tenantIdentity;
        }
        $journal = $service->journalByMapping($payload);
        $id = is_object($journal) ? ($journal->id ?? null) : null;
        if ($id === null) {
            throw new RuntimeException('Accounting JournalService did not return a journal id.');
        }

        return (string) $id;
    }

    public function reverse(string $journalId, string $reason, mixed $tenantIdentity = null): void
    {
        $this->journalService()->reverse($journalId, $reason);
    }

    public function findOriginalJournalId(string $sourceType, int|string $sourceId): ?string
    {
        $id = $this->journals()
            ->where('source_type', $sourceType)
            ->where('source_id', (string) $sourceId)
            ->where('is_reversal', false)
            ->value('id');

        return $id === null ? null : (string) $id;
    }

    public function findReversalJournalId(string $journalId): ?string
    {
        $id = $this->journals()
            ->where('reversal_of_id', $journalId)
            ->where('is_reversal', true)
            ->value('id');

        return $id === null ? null : (string) $id;
    }

    public function mappingKey(string $mappingKey): ?array
    {
        return (new AccountingCatalog())->mappingKey($mappingKey);
    }

    private function journals(): Builder
    {
        return AccountingCatalog::scope(DB::connection(config('inventory.accounting.connection'))
            ->table(config('accounting.table_prefix', 'acc_') . 'journal_entries'));
    }

    private function journalService(): object
    {
        if (! class_exists(self::JOURNAL_SERVICE)) {
            throw new RuntimeException('elgibor-solution/laravel-accounting is not installed.');
        }

        return $this->container->make(self::JOURNAL_SERVICE);
    }
}
