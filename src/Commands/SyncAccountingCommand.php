<?php

namespace ESolution\Inventory\Commands;

use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Services\PostingEngine;
use Illuminate\Console\Command;
use Throwable;

final class SyncAccountingCommand extends Command
{
    protected $signature = 'inventory:accounting:sync {--list : Only list posted documents without a synced journal}';

    protected $description = 'List or re-send journals for posted Inventory documents whose accounting sync failed';

    public function handle(PostingEngine $posting): int
    {
        $failed = 0;
        $pending = Document::query()->whereNotNull('posting_completed_at')->whereNull('accounting_synced_at')->orderBy('id');
        foreach ($pending->lazyById() as $document) {
            if ($this->option('list')) {
                $this->line("{$document->id}\t{$document->document_type}\t{$document->accounting_error}");

                continue;
            }
            try {
                $journalId = $posting->syncAccounting((int) $document->id);
                $this->info("Document {$document->id}: journal " . ($journalId ?? '(none required)'));
            } catch (Throwable $exception) {
                ++$failed;
                $this->error("Document {$document->id}: {$exception->getMessage()}");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
