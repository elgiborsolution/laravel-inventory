<?php

namespace ESolution\Inventory\Services;

final class ConfigurationDepthResolver
{
    /** Canonical top-down level order of each tree. */
    public const LEVELS = [
        'organization' => ['holding', 'company', 'business_unit', 'branch', 'outlet', 'department', 'warehouse'],
        'storage' => ['warehouse', 'zone', 'aisle', 'rack', 'shelf', 'bin', 'pallet'],
    ];

    /** @return list<string> */
    public function validate(array $config): array
    {
        $errors = [];
        foreach (self::LEVELS as $tree => $levels) {
            $unknown = array_diff(array_keys((array) ($config[$tree]['levels'] ?? [])), $levels);
            if ($unknown !== []) {
                $errors[] = ucfirst($tree) . ' levels contain unknown level(s): ' . implode(', ', $unknown) . '.';
            }
        }
        if (! (bool) ($config['organization']['levels']['warehouse'] ?? false)) {
            $errors[] = 'Organization warehouse level is mandatory.';
        }
        if (! (bool) ($config['storage']['levels']['warehouse'] ?? false)
            || ! (bool) ($config['storage']['levels']['rack'] ?? false)) {
            $errors[] = 'Storage warehouse and rack levels are mandatory.';
        }
        if (! in_array($config['costing']['scope'] ?? null, ['warehouse', 'rack'], true)) {
            $errors[] = 'Costing scope must be warehouse or rack.';
        }
        if (! in_array($config['costing']['default_method'] ?? null, ['fifo', 'weighted_average', 'moving_average'], true)) {
            $errors[] = 'Default costing method is not supported.';
        }
        if (! in_array($config['costing']['weighted_average']['basis'] ?? 'period', ['period', 'batch'], true)) {
            $errors[] = 'Weighted average basis must be period or batch.';
        }
        foreach ((array) ($config['approval']['rejection_status_map'] ?? []) as $documentType => $target) {
            if (! is_string($documentType) || ! in_array($target, ['draft', 'cancelled'], true)) {
                $errors[] = 'Approval rejection targets must be draft or cancelled.';
                break;
            }
        }

        $reservationTargets = (array) ($config['policies']['negative_stock']['applies_to'] ?? ['goods_issue']);
        if (array_diff($reservationTargets, ['goods_issue', 'reservation']) !== []) {
            $errors[] = 'Negative-stock applies_to only supports goods_issue and reservation.';
        }

        return $errors;
    }

    /**
     * A new or re-parented tree node must use an enabled level, and its parent must be an active node of a
     * higher level. Existing nodes are never re-validated, so disabling a level only affects new nodes.
     */
    public function assertNodeLevel(string $tree, string $type, ?string $parentType, bool $parentActive = true): void
    {
        $levels = self::LEVELS[$tree];
        $rank = array_search($type, $levels, true);
        if ($rank === false || ! (bool) config("inventory.{$tree}.levels.{$type}", false)) {
            throw new \DomainException(ucfirst($tree) . " level '{$type}' is not enabled.");
        }
        if ($parentType === null) {
            return;
        }
        $parentRank = array_search($parentType, $levels, true);
        if (! $parentActive || $parentRank === false || $parentRank >= $rank) {
            throw new \DomainException(ucfirst($tree) . " level '{$type}' requires an active parent of a higher level.");
        }
    }

    /** @return array{0: string, 1: int} */
    public function costingScope(int $warehouseId, ?int $locationId = null): array
    {
        $type = (string) config('inventory.costing.scope', 'warehouse');

        return $type === 'rack'
            ? ['rack', $locationId ?? throw new \DomainException('Rack scope requires a storage location.')]
            : ['warehouse', $warehouseId];
    }
}
