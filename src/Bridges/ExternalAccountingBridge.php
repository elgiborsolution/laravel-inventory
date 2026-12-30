<?php

namespace ESolution\Inventory\Bridges;

use ESolution\Inventory\Bridges\Support\MappingKeyGuard;
use ESolution\Inventory\Bridges\Support\ServiceCodeResolver;
use ESolution\Inventory\Contracts\AccountingBridge;
use ESolution\Inventory\Contracts\AccountingJournalGateway;
use ESolution\Inventory\Contracts\FindsReversalJournal;
use ESolution\Inventory\Contracts\InspectsMappingKeys;
use ESolution\Inventory\Contracts\ValidatesAccountingPosting;
use ESolution\Inventory\DTO\AccountingPostingData;
use ESolution\Inventory\Exceptions\AccountingMappingIncompleteException;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\DocumentLine;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Support\AccountingCatalog;
use ESolution\Inventory\Support\Decimal;

final class ExternalAccountingBridge implements AccountingBridge, ValidatesAccountingPosting
{
    public function __construct(
        private readonly AccountingJournalGateway $gateway,
        private readonly ServiceCodeResolver $serviceCodes,
        private readonly MappingKeyGuard $mappingKeys,
    ) {}

    public function validate(Document $document, AccountingPostingData $data): void
    {
        if ($document->document_type === 'reversal') {
            $original = Document::query()->findOrFail($document->reversal_of_id);
            // Settle first: the reversal journal can only reverse a journal that exists (or is known not to be required).
            if ($original->accounting_synced_at === null) {
                throw new \DomainException("Document {$original->id} has no settled accounting journal (pending or failed); run inventory:accounting:sync before reversing it.");
            }

            return;
        }
        $payload = $this->payload($document, $data);
        if ($payload !== null && $document->document_type === 'warehouse_transfer' && $this->gateway instanceof InspectsMappingKeys) {
            foreach (array_unique(array_column($payload['items'], 'mapping_key')) as $key) {
                if (($this->gateway->mappingKey($key)['is_dynamic'] ?? true) === false) {
                    throw new AccountingMappingIncompleteException("Transfer mapping key '{$key}' must be dynamic (is_dynamic) in laravel-accounting; otherwise it ignores the per-warehouse account and books its fixed account.");
                }
            }
        }
    }

    public function post(Document $document, AccountingPostingData $data): ?string
    {
        if ($document->document_type === 'reversal') {
            return $this->postReversal($document, $data);
        }
        $payload = $this->payload($document, $data);
        if ($payload === null) {
            return null;
        }
        // Idempotent per source document: a retry or re-sync never creates a second journal.
        $existing = $this->gateway->findOriginalJournalId($payload['source_type'], $payload['source_id']);
        if ($existing !== null) {
            return $existing;
        }

        // Serialize concurrent posters (after-commit post vs syncAccounting) on the inventory document row
        // and re-check under the lock, so inventory does not depend on an accounting-side unique index.
        return $document->getConnection()->transaction(function () use ($document, $payload, $data): string {
            Document::query()->whereKey($document->getKey())->lockForUpdate()->firstOrFail();

            $existing = $this->gateway->findOriginalJournalId($payload['source_type'], $payload['source_id']);
            if ($existing !== null) {
                return $existing;
            }
            // Only a new journal is checked: a re-sync returns the existing one even if the mapping changed.
            if ($document->document_type === 'warehouse_transfer') {
                $this->assertTransferLegsDiffer($payload['items']);
            }

            return $this->gateway->post($payload, $data->tenantIdentity);
        });
    }

    /**
     * Reverse the original document's journal through the accounting package's reversal API (idempotent when
     * the gateway can find the reversing journal). No original journal => no reversal journal is required.
     */
    private function postReversal(Document $reversal, AccountingPostingData $data): ?string
    {
        $original = Document::query()->findOrFail($reversal->reversal_of_id);
        $journalId = $this->originalJournalId($original);
        if ($journalId === null) {
            return null;
        }
        $find = fn(): ?string => $this->gateway instanceof FindsReversalJournal ? $this->gateway->findReversalJournalId($journalId) : null;
        $existing = $find();
        if ($existing !== null) {
            return $existing;
        }

        return $reversal->getConnection()->transaction(function () use ($reversal, $original, $journalId, $find, $data): ?string {
            Document::query()->whereKey($reversal->getKey())->lockForUpdate()->firstOrFail();
            $existing = $find();
            if ($existing !== null) {
                return $existing;
            }
            $context = (array) ($original->meta['_accounting_context'] ?? []);
            $this->gateway->reverse($journalId, (string) $reversal->reversal_reason, $data->tenantIdentity ?? $context['tenant_identity'] ?? null);

            return $find();
        });
    }

    /**
     * Defence in depth at posting time (the mapping may have changed since validation): resolve each line's
     * account as laravel-accounting will (payload account only for a dynamic key) and fail closed, leaving the
     * error recorded for inventory:accounting:sync, when debit and credit end up on one account.
     *
     * @param list<array{mapping_key: string, amount: string, account_id: mixed}> $items
     */
    private function assertTransferLegsDiffer(array $items): void
    {
        if (! $this->gateway instanceof InspectsMappingKeys) {
            return;
        }
        $effective = [];
        foreach ($items as $item) {
            $mapping = $this->gateway->mappingKey($item['mapping_key']);
            $effective[] = (string) ($mapping === null || ($mapping['is_dynamic'] && $item['account_id'] !== null) ? $item['account_id'] : $mapping['account_id']);
        }
        if (count(array_unique($effective)) <= 1) {
            throw new \RuntimeException('Transfer journal not posted: both legs would book account ' . ($effective[0] ?? '') . ' although the warehouses map to different inventory accounts; make the warehouse_transfer mapping keys dynamic.');
        }
    }

    /**
     * Transfer journal: per inventory account, debit what it received and credit what it gave, from the ledger
     * (exact transferred value). Accounts come from `inventory.accounting.warehouse_inventory_accounts`
     * (warehouse id => account id, optional `default`) and go to dynamic mapping keys. All warehouses on one
     * account (or none configured) => no journal.
     *
     * @return array{service_code: string, trx_date: ?string, source_type: string, source_id: string, items: array<int, mixed>}|null
     */
    private function transferPayload(Document $document): ?array
    {
        $accounts = (array) config('inventory.accounting.warehouse_inventory_accounts', []);
        $entries = StockLedger::query()->whereIn('document_line_id', $document->lines()->select('id'))->orderBy('id')->get();
        $net = [];
        $resolved = [];
        foreach ($entries as $entry) {
            $account = $accounts[(int) $entry->warehouse_id] ?? $accounts['default'] ?? null;
            $resolved[(int) $entry->warehouse_id] = $account;
            if ($account !== null) {
                $amount = $entry->direction === 'in' ? Decimal::of($entry->amount) : Decimal::sub(0, $entry->amount);
                $net[(string) $account] = Decimal::add($net[(string) $account] ?? 0, $amount);
            }
        }
        if (count(array_unique(array_map(fn($account): string => (string) json_encode($account), $resolved))) <= 1) {
            return null;
        }
        $missing = array_keys($resolved, null, true);
        if ($missing !== []) {
            throw new AccountingMappingIncompleteException('Transfer accounting needs an inventory account for warehouse ' . implode(', ', $missing) . ' in inventory.accounting.warehouse_inventory_accounts.');
        }
        $serviceCode = $this->serviceCodes->resolve('warehouse_transfer');
        if ($serviceCode === null) {
            return null;
        }
        $map = (array) config('inventory.accounting.document_mapping_keys.warehouse_transfer', []);
        $lines = [];
        foreach ($net as $account => $amount) {
            $role = Decimal::cmp($amount, 0) > 0 ? 'inventory_debit' : 'inventory_credit';
            if (Decimal::cmp($amount, 0) === 0) {
                continue;
            }
            $key = $map[$role] ?? null;
            if (! is_string($key) || $key === '') {
                throw new AccountingMappingIncompleteException("Missing accounting mapping role '{$role}' for 'warehouse_transfer'.");
            }
            $lines[] = ['mapping_key' => $key, 'amount' => Decimal::abs($amount), 'account_id' => $account];
        }
        usort($lines, fn(array $a, array $b): int => strcmp($a['mapping_key'], $b['mapping_key']));
        if ($lines === []) {
            return null;
        }
        $this->mappingKeys->assertSafe($lines, $serviceCode);

        return [
            'service_code' => $serviceCode,
            'trx_date' => $document->trx_date?->toDateString(),
            'source_type' => $document->getMorphClass(),
            'source_id' => (string) $document->getKey(),
            'items' => $lines,
        ];
    }

    /** @return array{service_code: string, trx_date: ?string, source_type: string, source_id: string, items: array<int, mixed>}|null */
    private function payload(Document $document, AccountingPostingData $data): ?array
    {
        if ($document->document_type === 'warehouse_transfer') {
            return $this->transferPayload($document);
        }
        if (in_array($document->document_type, ['stock_count', 'stock_opname'], true)
            && ! StockLedger::query()->whereIn('document_line_id', $document->lines()->select('id'))->exists()) {
            return null;
        }
        $serviceCode = $this->serviceCodes->resolve($document->document_type, $data->serviceCode);
        if ($serviceCode === null) {
            return null;
        }

        $this->mappingKeys->assertSafe($data->additionalJournalLines, $serviceCode);
        $prefix = strtolower($serviceCode);
        $inventoryLines = $data->direction === 'in'
            ? [['mapping_key' => "{$prefix}_inventory_d", 'amount' => $data->totalCost]]
            : [
                ['mapping_key' => "{$prefix}_cogs_d", 'amount' => $data->totalCost],
                ['mapping_key' => "{$prefix}_inventory_k", 'amount' => $data->totalCost],
            ];

        if (in_array($document->document_type, [
            'positive_adjustment', 'negative_adjustment', 'stock_count', 'stock_opname', 'supplier_return', 'purchase_return',
        ], true)) {
            $inventoryLines = $this->businessLines($document, $serviceCode);
        } elseif ($data->direction === 'in' && Decimal::cmp($data->totalCost, 0) > 0 && $data->additionalJournalLines === []) {
            // The receipt journal only carries the inventory debit; the caller owns the credit side.
            throw new AccountingMappingIncompleteException(
                "Inbound '{$document->document_type}' accounting requires additionalJournalLines with the credit side (e.g. payable).",
            );
        }

        return [
            'service_code' => $serviceCode,
            'trx_date' => $document->trx_date?->toDateString(),
            'source_type' => $document->getMorphClass(),
            // String key: laravel-accounting stores source_id as a string/uuid column.
            'source_id' => (string) $document->getKey(),
            'items' => array_merge($data->additionalJournalLines, $inventoryLines),
        ];
    }

    /** @return list<array{mapping_key: string, amount: string}> amounts as 6-decimal strings for laravel-accounting */
    private function businessLines(Document $document, string $serviceCode): array
    {
        $entries = StockLedger::query()->whereIn('document_line_id', $document->lines()->select('id'))->get();
        $in = Decimal::sum($entries->where('direction', 'in')->pluck('amount'));
        $out = Decimal::sum($entries->where('direction', 'out')->pluck('amount'));
        $amounts = ['inventory_debit' => $in, 'gain_credit' => $in, 'loss_debit' => $out, 'inventory_credit' => $out];
        if (in_array($document->document_type, ['supplier_return', 'purchase_return'], true)) {
            $refund = Decimal::of(0);
            foreach (DocumentLine::query()->where('document_id', $document->id)->get() as $line) {
                $net = $line->meta['_inventory_pricing']['net'] ?? null;
                if ($net === null) {
                    throw new AccountingMappingIncompleteException('Supplier return accounting requires transactionPrice (original invoice price) on every line.');
                }
                $refund = Decimal::add($refund, Decimal::mul($line->qty, $net));
            }
            // Accounting rounds each line to its scale before the balance check; round refund and cost first
            // so gain/loss (their difference) absorbs the remainder and the journal balances.
            $scale = max(0, (int) config('accounting.money.scale', 2));
            $refund = Decimal::round(Decimal::round($refund, $scale));
            $out = Decimal::round(Decimal::round($out, $scale));
            $amounts = [
                'payable_debit' => $refund, 'inventory_credit' => $out,
                'gain_credit' => Decimal::max(0, Decimal::sub($refund, $out)), 'loss_debit' => Decimal::max(0, Decimal::sub($out, $refund)),
            ];
        }
        $map = (array) config('inventory.accounting.document_mapping_keys.' . $document->document_type, []);
        $lines = [];
        foreach ($amounts as $role => $amount) {
            if (Decimal::cmp($amount, 0) <= 0) {
                continue;
            }
            $key = $map[$role] ?? null;
            if (! is_string($key) || $key === '') {
                throw new AccountingMappingIncompleteException("Missing accounting mapping role '{$role}' for '{$document->document_type}'.");
            }
            $lines[] = ['mapping_key' => $key, 'amount' => $amount];
        }
        $this->mappingKeys->assertSafe($lines, $serviceCode);

        return $lines;
    }

    public function reverse(Document $originalDocument, string $reason): void
    {
        $journalId = $this->originalJournalId($originalDocument);
        if ($journalId === null) {
            return;
        }

        $context = (array) ($originalDocument->meta['_accounting_context'] ?? []);
        $this->gateway->reverse($journalId, $reason, $context['tenant_identity'] ?? null);
    }

    /**
     * The original's journal to reverse, null when it has none. 5.x column tenancy fails closed instead of returning
     * null when the journal lives in another tenant's ledger, so a reversal is never marked synced without its journal.
     */
    private function originalJournalId(Document $original): ?string
    {
        AccountingCatalog::assertDocumentTenant($original);
        $journalId = $this->gateway->findOriginalJournalId($original->getMorphClass(), (string) $original->getKey());
        if ($journalId === null && $original->accounting_journal_id !== null && AccountingCatalog::columnTenant() !== null) {
            throw new \DomainException("Journal {$original->accounting_journal_id} of inventory document {$original->getKey()} is not in the current accounting tenant's ledger; refusing to skip its reversal.");
        }

        return $journalId;
    }
}
