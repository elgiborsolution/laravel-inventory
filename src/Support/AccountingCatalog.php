<?php

namespace ESolution\Inventory\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Read-only queries against laravel-accounting's services / service_accounts tables (honours accounting.table_prefix). */
final class AccountingCatalog
{
    /** @param list<string> $codes @return list<string> codes with no service row */
    public function missingServiceCodes(array $codes): array
    {
        $existing = $this->table('services')->whereIn('service_code', $codes)->pluck('service_code')->all();

        return array_values(array_diff($codes, $existing));
    }

    public function hasAccountMappings(string $serviceCode): bool
    {
        $prefix = $this->prefix();

        return $this->table('service_accounts')
            ->join($prefix . 'services', $prefix . 'services.id', '=', $prefix . 'service_accounts.service_id')
            ->where($prefix . 'services.service_code', $serviceCode)
            ->exists();
    }

    /** @return array{is_dynamic: bool, account_id: ?string}|null */
    public function mappingKey(string $mappingKey): ?array
    {
        $row = $this->table('service_accounts')->where('mapping_key', $mappingKey)->first(['is_dynamic', 'account_id']);

        return $row === null ? null : ['is_dynamic' => (bool) $row->is_dynamic, 'account_id' => $row->account_id === null ? null : (string) $row->account_id];
    }

    private function table(string $name): Builder
    {
        return DB::connection(config('inventory.accounting.connection'))->table($this->prefix() . $name);
    }

    private function prefix(): string
    {
        return (string) config('accounting.table_prefix', 'acc_');
    }
}
