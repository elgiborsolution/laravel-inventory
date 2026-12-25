<?php

namespace ESolution\Inventory\Commands;

use ESolution\Inventory\Contracts\DocumentTypeRegistry;
use ESolution\Inventory\Support\AccountingCatalog;
use Illuminate\Console\Command;
use Throwable;

final class ValidateAccountingCommand extends Command
{
    private const JOURNAL_SERVICE = 'ESolution\\LaravelAccounting\\Services\\JournalService';

    protected $signature = 'inventory:accounting:validate';

    protected $description = 'Validate Inventory Accounting Bridge prerequisites and service mappings';

    public function handle(DocumentTypeRegistry $documentTypes, AccountingCatalog $catalog): int
    {
        if (! (bool) config('inventory.accounting.enabled', false)) {
            $this->info('Inventory accounting is disabled; Null Accounting Bridge is active.');

            return self::SUCCESS;
        }

        if (! class_exists(self::JOURNAL_SERVICE)) {
            $this->error('Accounting is enabled but elgibor-solution/laravel-accounting is not installed.');

            return self::FAILURE;
        }

        $map = (array) config('inventory.accounting.service_code_map', []);
        $codes = [];
        foreach ($map as $configured) {
            foreach (is_array($configured) ? $configured : [$configured] as $code) {
                if (is_string($code) && $code !== '') {
                    $codes[] = $code;
                }
            }
        }
        $codes = array_values(array_unique($codes));

        try {
            $missing = $catalog->missingServiceCodes($codes);
        } catch (Throwable $exception) {
            $this->error('Unable to validate accounting catalog: ' . $exception->getMessage());

            return self::FAILURE;
        }

        if ($missing !== []) {
            $this->error('Unknown accounting service_code: ' . implode(', ', $missing));

            return self::FAILURE;
        }

        foreach (array_keys($documentTypes->all()) as $type) {
            if (! array_key_exists($type, $map)) {
                $this->warn("Registered document type '{$type}' has no accounting mapping.");
            }
        }

        if (($map['warehouse_transfer.cross_company'] ?? null) === 'STOCK_TRANSFER') {
            if (! $catalog->hasAccountMappings('STOCK_TRANSFER')) {
                $this->warn('STOCK_TRANSFER has no account mapping template.');
            }
        }

        $this->info('Inventory accounting configuration is valid.');

        return self::SUCCESS;
    }
}
