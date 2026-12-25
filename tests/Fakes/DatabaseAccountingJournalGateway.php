<?php

namespace ESolution\Inventory\Tests\Fakes;

use ESolution\Inventory\Contracts\AccountingJournalGateway;
use Illuminate\Support\Facades\DB;

/** Journal store shared across worker processes (table test_journals) with a slow post to widen race windows. */
final class DatabaseAccountingJournalGateway implements AccountingJournalGateway
{
    public function post(array $payload, mixed $tenantIdentity = null): string
    {
        usleep(500000);

        return (string) DB::table('test_journals')->insertGetId([
            'source_type' => $payload['source_type'],
            'source_id' => $payload['source_id'],
        ]);
    }

    public function reverse(string $journalId, string $reason, mixed $tenantIdentity = null): void {}

    public function findOriginalJournalId(string $sourceType, int|string $sourceId): ?string
    {
        $id = DB::table('test_journals')->where('source_type', $sourceType)->where('source_id', (string) $sourceId)->value('id');

        return $id === null ? null : (string) $id;
    }
}
