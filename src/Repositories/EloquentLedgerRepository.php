<?php

namespace ESolution\Inventory\Repositories;

use ESolution\Inventory\Contracts\LedgerRepository;
use ESolution\Inventory\Models\CostAdjustment;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;

final class EloquentLedgerRepository implements LedgerRepository
{
    public function append(array $attributes): StockLedger
    {
        return StockLedger::create($attributes);
    }

    public function movements(int $itemId, string $scopeType, int $scopeId, ?string $fromDate = null, ?string $toDate = null): array
    {
        return $this->scoped($scopeType, $scopeId)->with('documentLine.document')->where('item_id', $itemId)
            ->when($fromDate !== null || $toDate !== null, fn(Builder $query) => $query->whereHas(
                'documentLine.document',
                fn(Builder $document) => $document
                    ->when($fromDate !== null, fn(Builder $q) => $q->whereDate('trx_date', '>=', (string) $fromDate))
                    ->when($toDate !== null, fn(Builder $q) => $q->whereDate('trx_date', '<=', (string) $toDate)),
            ))
            ->orderBy('id')->get()
            ->map(fn(StockLedger $entry): array => [
                'ledger_id' => (int) $entry->id,
                'document_id' => (int) $entry->documentLine->document->id,
                'document_type' => (string) $entry->documentLine->document->document_type,
                'trx_date' => $entry->documentLine->document->trx_date->toDateString(),
                'direction' => (string) $entry->direction,
                'qty' => Decimal::of($entry->qty),
                'qty_bonus' => Decimal::of($entry->qty_bonus ?? 0),
                'unit_cost' => Decimal::of($entry->unit_cost),
                'amount' => Decimal::of($entry->amount),
            ])->values()->all();
    }

    public function valuation(string $scopeType, int $scopeId, ?int $itemId = null): array
    {
        $itemIds = $this->scoped($scopeType, $scopeId)->when($itemId !== null, fn(Builder $q) => $q->where('item_id', $itemId))
            ->distinct()->orderBy('item_id')->pluck('item_id');
        $rows = [];
        foreach ($itemIds as $id) {
            [$qty, $value] = StockLedger::signedTotals($this->scoped($scopeType, $scopeId)->where('item_id', $id));
            $value = Decimal::sub($value, CostAdjustment::query()->where('item_id', $id)
                ->where('scope_type', $scopeType)->where('scope_id', $scopeId)->sum('amount_delta'));
            $rows[] = ['item_id' => (int) $id, 'qty' => $qty, 'value' => $value];
        }

        return $rows;
    }

    /** @return Builder<StockLedger> */
    private function scoped(string $scopeType, int $scopeId): Builder
    {
        return match ($scopeType) {
            'warehouse' => StockLedger::query()->where('warehouse_id', $scopeId),
            'rack' => StockLedger::query()->where('storage_location_id', $scopeId),
            default => throw new \InvalidArgumentException('Ledger scope must be warehouse or rack.'),
        };
    }
}
