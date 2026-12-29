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

        // A warning, not a failure: a line only breaks posting when a document actually uses it.
        foreach ($codes as $code) {
            $unresolved = $catalog->unresolvedLines($code);
            if ($unresolved !== []) {
                $this->warn("{$code} lines without an account (map the account role, e.g. PUT account-roles/{role}): " . implode(', ', $unresolved));
            }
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

        // laravel-accounting honours the per-warehouse account only on dynamic keys.
        if ((array) config('inventory.accounting.warehouse_inventory_accounts', []) !== []) {
            foreach (['inventory_debit', 'inventory_credit'] as $role) {
                $key = config("inventory.accounting.document_mapping_keys.warehouse_transfer.{$role}");
                $mapping = is_string($key) && $key !== '' ? $catalog->mappingKey($key) : null;
                if ($mapping === null || ! $mapping['is_dynamic']) {
                    $this->error("warehouse_transfer role '{$role}' needs an existing dynamic (is_dynamic) mapping key; got '" . (is_string($key) ? $key : '') . "'.");

                    return self::FAILURE;
                }
            }
        }

        $this->info('Inventory accounting configuration is valid.');

        return self::SUCCESS;
    }
}
