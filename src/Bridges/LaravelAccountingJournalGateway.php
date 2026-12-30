<?php

namespace ESolution\Inventory\Bridges;

use ESolution\Inventory\Contracts\AccountingJournalGateway;
use ESolution\Inventory\Contracts\FindsReversalJournal;
use ESolution\Inventory\Contracts\InspectsMappingKeys;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\DocumentLine;
use ESolution\Inventory\Models\Organization;
use ESolution\Inventory\Support\AccountingCatalog;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class LaravelAccountingJournalGateway implements AccountingJournalGateway, FindsReversalJournal, InspectsMappingKeys
{
    private const JOURNAL_SERVICE = 'ESolution\\LaravelAccounting\\Services\\JournalService';

    private const ROLES = 'ESolution\\LaravelAccounting\\Services\\AccountRoleService';

    public function __construct(private readonly Container $container) {}

    public function post(array $payload, mixed $tenantIdentity = null): string
    {
        $service = $this->journalService();
        $tenantKey = config('inventory.accounting.tenant_payload_key');
        if (is_string($tenantKey) && $tenantKey !== '' && $tenantIdentity !== null) {
            $payload[$tenantKey] = $tenantIdentity;
        }
        $this->assertDocumentTenant($payload);
        $journal = $service->journalByMapping($this->withRoleContext($payload));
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

    /**
     * laravel-accounting 5.x applies branch / product scoped account-role overrides from `branch_id` (also stored on
     * the journal) and `product_id`. Opt-in (inventory.accounting.role_context), because these are inventory ids and
     * only fit apps whose accounting branch / product ids are the same. Branch: the document's organization or its
     * nearest `branch` ancestor. Product: the item id, only when every line of the document is that one item (journal
     * lines are aggregated per document). Values a caller already set win. 4.x and other documents: payload unchanged.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function withRoleContext(array $payload): array
    {
        $branch = (bool) config('inventory.accounting.role_context.branch', false);
        $product = (bool) config('inventory.accounting.role_context.product', false);
        if (! ($branch || $product) || ! class_exists(self::ROLES) || ($payload['source_type'] ?? null) !== (new Document())->getMorphClass()) {
            return $payload;
        }
        $document = Document::query()->find($payload['source_id'] ?? null);
        if ($document === null) {
            return $payload;
        }
        $branchId = $branch ? $this->branchId((int) $document->organization_id) : null;
        if ($branchId !== null) {
            $payload += ['branch_id' => $branchId];
        }
        $items = $product ? DocumentLine::query()->where('document_id', $document->getKey())->distinct()->pluck('item_id') : collect();
        if ($items->count() === 1) {
            $payload['items'] = array_map(fn(array $item): array => $item + ['product_id' => (string) $items->first()], $payload['items'] ?? []);
        }

        return $payload;
    }

    /** 5.x column tenancy: never post a document into another tenant's ledger than the one it was created under. */
    private function assertDocumentTenant(array $payload): void
    {
        $current = AccountingCatalog::columnTenant();
        if ($current === null || ($payload['source_type'] ?? null) !== (new Document())->getMorphClass()) {
            return;
        }
        $document = Document::query()->find($payload['source_id'] ?? null);
        $stored = $document === null ? null : AccountingCatalog::documentTenant($document);
        if ($stored !== null && $stored !== $current) {
            throw new RuntimeException("Inventory document {$document->getKey()} belongs to accounting tenant '{$stored}'; refusing to post it as tenant '{$current}'.");
        }
    }

    private function branchId(int $organizationId): ?string
    {
        // Bounded walk: organization trees are a few levels deep (holding > company > ... > warehouse).
        for ($id = $organizationId, $depth = 0; $id !== 0 && $depth < 16; $depth++) {
            $node = Organization::query()->find($id, ['id', 'type', 'parent_id']);
            if ($node === null) {
                return null;
            }
            if ($node->type === 'branch') {
                return (string) $node->id;
            }
            $id = (int) $node->parent_id;
        }

        return null;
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
