<?php

namespace ESolution\Inventory\Support;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\Inventory\Models\Document;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Read-only queries against laravel-accounting's tables (honours accounting.table_prefix). Works with 4.x and 5.x:
 * 5.x column tenancy (accounting.tenancy.mode = column) scopes every query to the current tenant, and a mapping
 * line without its own account resolves through its account role.
 */
final class AccountingCatalog
{
    private const TENANCY = 'ESolution\\LaravelAccounting\\Support\\AccountingTenancy';

    private const ROLES = 'ESolution\\LaravelAccounting\\Services\\AccountRoleService';

    /** @param list<string> $codes @return list<string> codes with no service row */
    public function missingServiceCodes(array $codes): array
    {
        $existing = $this->table('services')->whereIn('service_code', $codes)->pluck('service_code')->all();

        return array_values(array_diff($codes, $existing));
    }

    public function hasAccountMappings(string $serviceCode): bool
    {
        $prefix = $this->prefix();

        return $this->unscoped('service_accounts')
            ->join($prefix . 'services', $prefix . 'services.id', '=', $prefix . 'service_accounts.service_id')
            ->where($prefix . 'services.service_code', $serviceCode)
            ->tap(fn(Builder $query) => self::scope($query, $prefix . 'services'))
            ->exists();
    }

    /** @return array{is_dynamic: bool, account_id: ?string}|null account_id: the line's account, else its 5.x role default */
    public function mappingKey(string $mappingKey): ?array
    {
        // first() without a column list: role_key exists only on 5.x.
        $row = $this->table('service_accounts')->where('mapping_key', $mappingKey)->first();
        if ($row === null) {
            return null;
        }
        $account = $row->account_id ?? $this->roleAccount($row->role_key ?? null);

        return ['is_dynamic' => (bool) $row->is_dynamic, 'account_id' => $account === null ? null : (string) $account];
    }

    /**
     * Non-dynamic lines of a service that resolve to no account (no account_id and an unmapped 5.x role).
     *
     * @return list<string> "mapping_key (role)"
     */
    public function unresolvedLines(string $serviceCode): array
    {
        $prefix = $this->prefix();
        $rows = $this->unscoped('service_accounts')
            ->join($prefix . 'services', $prefix . 'services.id', '=', $prefix . 'service_accounts.service_id')
            ->where($prefix . 'services.service_code', $serviceCode)
            ->tap(fn(Builder $query) => self::scope($query, $prefix . 'services'))
            ->get([$prefix . 'service_accounts.*']);
        $unresolved = [];
        foreach ($rows as $row) {
            if (! $row->is_dynamic && $row->account_id === null && $this->roleAccount($row->role_key ?? null) === null
                && ! $this->hasBranchOverrides($row->role_key ?? null)) {
                $unresolved[] = $row->mapping_key . ' (' . ($row->role_key ?? 'no role') . ')';
            }
        }

        return $unresolved;
    }

    /** Scope a query on an accounting table to the current tenant when 5.x runs in column tenancy mode. */
    public static function scope(Builder $query, ?string $table = null): Builder
    {
        return class_exists(self::TENANCY) ? (self::TENANCY)::scope($query, $table) : $query;
    }

    /** 5.x column tenancy: the current accounting tenant ('' when none is set); null when not in column mode. */
    public static function columnTenant(): ?string
    {
        if (! class_exists(self::TENANCY) || ! (self::TENANCY)::columnMode()) {
            return null;
        }

        return (string) app(TenantResolver::class)->current();
    }

    /** The accounting tenant a document was created under (5.x column tenancy), null for older or non-column documents. */
    public static function documentTenant(Document $document): ?string
    {
        $tenant = ((array) ($document->meta['_accounting_context'] ?? []))['accounting_tenant'] ?? null;

        return $tenant === null || $tenant === '' ? null : (string) $tenant;
    }

    /** 5.x column tenancy: fail closed on a document recorded under another accounting tenant than the current one. */
    public static function assertDocumentTenant(Document $document): void
    {
        $current = self::columnTenant();
        $stored = self::documentTenant($document);
        if ($current !== null && $stored !== null && $stored !== $current) {
            throw new \DomainException("Inventory document {$document->getKey()} belongs to accounting tenant '{$stored}'; refusing to use it as tenant '{$current}'.");
        }
    }

    private function roleAccount(?string $role): ?string
    {
        return $role !== null && $role !== '' && class_exists(self::ROLES) ? app(self::ROLES)->resolve($role) : null;
    }

    /** With role_context.branch on, a role mapped only per branch resolves for those branches' documents. */
    private function hasBranchOverrides(?string $role): bool
    {
        return $role !== null && $role !== '' && class_exists(self::ROLES) && config('inventory.accounting.role_context.branch', false)
            && $this->table('account_roles')->where('role_key', $role)->where('scope_type', 'branch')->whereNotNull('account_id')->exists();
    }

    private function table(string $name): Builder
    {
        return self::scope($this->unscoped($name));
    }

    /** For joins: the caller scopes with a qualified table. */
    private function unscoped(string $name): Builder
    {
        return DB::connection(config('inventory.accounting.connection'))->table($this->prefix() . $name);
    }

    private function prefix(): string
    {
        return (string) config('accounting.table_prefix', 'acc_');
    }
}
