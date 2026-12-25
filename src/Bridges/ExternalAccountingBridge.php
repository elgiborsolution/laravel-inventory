<?php

namespace ESolution\Inventory\Bridges;

use ESolution\Inventory\Bridges\Support\MappingKeyGuard;
use ESolution\Inventory\Bridges\Support\ServiceCodeResolver;
use ESolution\Inventory\Contracts\AccountingBridge;
use ESolution\Inventory\Contracts\AccountingJournalGateway;
use ESolution\Inventory\Contracts\ValidatesAccountingPosting;
use ESolution\Inventory\DTO\AccountingPostingData;
use ESolution\Inventory\Exceptions\AccountingMappingIncompleteException;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\DocumentLine;
use ESolution\Inventory\Models\StockLedger;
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
        $this->payload($document, $data);
    }

    public function post(Document $document, AccountingPostingData $data): ?string
    {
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

            return $this->gateway->findOriginalJournalId($payload['source_type'], $payload['source_id'])
                ?? $this->gateway->post($payload, $data->tenantIdentity);
        });
    }

    /** @return array{service_code: string, trx_date: ?string, source_type: string, source_id: string, items: array<int, mixed>}|null */
    private function payload(Document $document, AccountingPostingData $data): ?array
    {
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
        $journalId = $this->gateway->findOriginalJournalId(
            $originalDocument->getMorphClass(),
            (string) $originalDocument->getKey(),
        );
        if ($journalId === null) {
            return;
        }

        $context = (array) ($originalDocument->meta['_accounting_context'] ?? []);
        $this->gateway->reverse($journalId, $reason, $context['tenant_identity'] ?? null);
    }
}
