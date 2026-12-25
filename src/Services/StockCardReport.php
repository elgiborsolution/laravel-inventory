<?php

namespace ESolution\Inventory\Services;

use ESolution\Inventory\Models\CostAdjustment;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Support\Decimal;

/** Posting-order audit report; transaction dates are labels, not a recosting order. Amounts are 6-decimal strings. */
final class StockCardReport
{
    /** @return list<array<string, mixed>> */
    public function forItem(int $itemId, int $warehouseId, ?int $storageLocationId = null): array
    {
        $entries = StockLedger::query()->with('documentLine.document')
            ->where('item_id', $itemId)->where('warehouse_id', $warehouseId)
            ->when($storageLocationId !== null, fn($q) => $q->where('storage_location_id', $storageLocationId))
            ->orderBy('id')->get();
        $zero = Decimal::of(0);
        $quantity = $zero;
        $value = $zero;
        $sales = $zero;
        $salesQuantity = $zero;
        $completeSalesPricing = true;
        $rows = [];
        // One line may consume multiple layers. Aggregate without duplicating sale revenue.
        foreach ($entries->groupBy(fn(StockLedger $entry): string => $entry->document_line_id . ':' . $entry->direction) as $group) {
            $entry = $group->first();
            $line = $entry->documentLine;
            $document = $line->document;
            $direction = $entry->direction;
            $qty = Decimal::sum($group->pluck('qty'));
            $amount = Decimal::sum($group->pluck('amount'));
            $bonus = Decimal::sum($group->pluck('qty_bonus'));
            $signedQty = $direction === 'in' ? $qty : Decimal::sub(0, $qty);
            $quantity = Decimal::add($quantity, $signedQty);
            $settlement = $direction === 'in' ? Decimal::of(CostAdjustment::query()
                ->whereIn('receipt_layer_id', $group->pluck('cost_layer_id'))->sum('amount_delta')) : $zero;
            $value = Decimal::sub(Decimal::add($value, $direction === 'in' ? $amount : Decimal::sub(0, $amount)), $settlement);
            $pricing = $line->meta['_inventory_pricing'] ?? null;
            $isSale = $direction === 'out' && in_array($document->document_type, ['sale', 'sales_delivery'], true);
            $isPurchase = in_array($document->document_type, ['purchase', 'purchase_receipt'], true);
            $price = $pricing['price'] ?? ($isPurchase ? $line->unit_cost : null);
            $price = $price === null ? null : Decimal::of($price);
            $discount = Decimal::of($pricing['discount'] ?? 0);
            $net = isset($pricing['net']) ? Decimal::of($pricing['net']) : $price;
            $total = $net === null ? null : Decimal::mul(Decimal::sub($qty, $bonus), $net);
            $profit = $isSale ? ($total === null ? null : Decimal::sub($total, $amount)) : $zero;
            if ($isSale) {
                $completeSalesPricing = $completeSalesPricing && $total !== null;
                $sales = Decimal::add($sales, $total ?? 0);
                $salesQuantity = Decimal::add($salesQuantity, $qty);
            }
            $balanceAverage = Decimal::cmp($quantity, 0) > 0 ? Decimal::div($value, $quantity) : $zero;
            $rows[] = [
                'document_id' => $document->id,
                'document_line_id' => $line->id,
                'date' => $document->trx_date->toDateString(),
                'document_ref' => $document->external_id,
                'description' => $document->document_type,
                'direction' => $direction,
                'qty' => $qty,
                'signed_qty' => $signedQty,
                'sales_price' => $price,
                'discount_amount' => $discount,
                'nett_price' => $net,
                'total_trx' => $total,
                'in_amount' => $direction === 'in' ? $amount : $zero,
                'out_amount' => $direction === 'out' ? $amount : $zero,
                'cogs' => $direction === 'out' ? $amount : $zero,
                'profit_unit' => $profit === null ? null : (Decimal::cmp($qty, 0) > 0 ? Decimal::div($profit, $qty) : $zero),
                'profit_amount' => $profit,
                'balance_qty' => $quantity,
                'balance_amount' => $value,
                // Display convention from the business specification, distinct from balance cost.
                'average_cost' => $isSale ? $zero : $balanceAverage,
                'balance_average_cost' => $balanceAverage,
                'running_total_sales' => $completeSalesPricing ? $sales : null,
                'running_avg_sales' => $completeSalesPricing ? (Decimal::cmp($salesQuantity, 0) > 0 ? Decimal::div($sales, $salesQuantity) : $zero) : null,
                'cost_adjustment_amount' => $settlement,
            ];
        }

        return $rows;
    }
}
