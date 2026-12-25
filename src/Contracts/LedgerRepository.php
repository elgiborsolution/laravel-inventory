<?php

namespace ESolution\Inventory\Contracts;

use ESolution\Inventory\Models\StockLedger;

/** Append-only stock ledger. There is deliberately no update or delete operation: correct by reversal. */
interface LedgerRepository
{
    /** @param array<string, mixed> $attributes */
    public function append(array $attributes): StockLedger;

    /**
     * Ledger movements for an item in a scope (`warehouse` = inv_organizations id, `rack` = inv_storage_locations id),
     * optionally limited to document dates, in posting order.
     *
     * @return list<array{ledger_id: int, document_id: int, document_type: string, trx_date: string, direction: string, qty: float, qty_bonus: float, unit_cost: float, amount: float}>
     */
    public function movements(int $itemId, string $scopeType, int $scopeId, ?string $fromDate = null, ?string $toDate = null): array;

    /**
     * On-hand quantity and inventory value per item in a scope (negative-stock settlements included).
     *
     * @return list<array{item_id: int, qty: float, value: float}>
     */
    public function valuation(string $scopeType, int $scopeId, ?int $itemId = null): array;
}
