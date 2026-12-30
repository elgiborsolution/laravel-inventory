<?php

namespace ESolution\Inventory\Commands;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Services\PostingEngine;
use ESolution\Inventory\Support\AccountingCatalog;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

final class SyncAccountingCommand extends Command
{
    protected $signature = 'inventory:accounting:sync {--list : Only list posted documents without a synced journal}';

    protected $description = 'List or re-send journals for posted Inventory documents whose accounting sync failed';

    public function handle(PostingEngine $posting): int
    {
        $failed = 0;
        $columnTenancy = AccountingCatalog::columnTenant() !== null;
        $pending = Document::query()->whereNotNull('posting_completed_at')->whereNull('accounting_synced_at')->orderBy('id');
        foreach ($pending->lazyById() as $document) {
            if ($this->option('list')) {
                $this->line("{$document->id}\t{$document->document_type}\t{$document->accounting_error}");

                continue;
            }
            try {
                $sync = fn(): ?string => $posting->syncAccounting((int) $document->id);
                // 5.x column tenancy: post each document as the tenant it was created under, never the runner's.
                $tenant = $columnTenancy && ! ($document->meta['_accounting_context']['skip'] ?? false)
                    ? AccountingCatalog::documentTenant($document) ?? $this->missingTenant($document)
                    : null;
                $journalId = $tenant === null ? $sync() : app(TenantResolver::class)->runAs($tenant, $sync);
                $this->info("Document {$document->id}: journal " . ($journalId ?? '(none required)'));
            } catch (Throwable $exception) {
                ++$failed;
                $this->error("Document {$document->id}: {$exception->getMessage()}");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** Fail closed: without its tenant the document could only be posted into the runner's ledger. */
    private function missingTenant(Document $document): never
    {
        $error = 'No stored accounting tenant (posted before tenant tracking): sync it under its tenant with PostingEngine::syncAccounting().';
        Document::query()->whereKey($document->getKey())->toBase()->update(['accounting_error' => $error]);

        throw new RuntimeException($error);
    }
}
