<?php

use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\ReversalRequest;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\DocumentLine;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Support\Decimal;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->installInventorySchema();
});

function exactPost(string $type, LineData $line, string $key): Document
{
    return app(InventoryManager::class)->post(new DocumentData($type, 1, '2026-08-31', [$line], $key));
}

function exactAmount(Document $document): string
{
    return Decimal::sum(StockLedger::query()->whereIn('document_line_id', $document->lines()->select('id'))->pluck('amount'));
}

it('books an exact total cost and a FIFO issue of the whole layer returns it exactly', function (): void {
    $receipt = exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: '100'), 'GR-EXACT');
    exactPost('purchase_receipt', new LineData(1, 1, 1, 1, unitCost: 7), 'GR-LATER');
    $issue = exactPost('goods_issue', new LineData(1, 1, 1, 3), 'GI-EXACT');

    expect(exactAmount($receipt))->toBe('100.000000')
        ->and(Decimal::of(DocumentLine::query()->where('document_id', $receipt->id)->value('unit_cost')))->toBe('33.333333')
        ->and(exactAmount($issue))->toBe('100.000000');
});

it('keeps a FIFO layer exact when it is consumed in slices', function (): void {
    exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: '100'), 'GR-EXACT');
    exactPost('purchase_receipt', new LineData(1, 1, 1, 1, unitCost: 7), 'GR-LATER');
    $first = exactPost('goods_issue', new LineData(1, 1, 1, 1), 'GI-1');
    $rest = exactPost('goods_issue', new LineData(1, 1, 1, 2), 'GI-2');

    expect(Decimal::add(exactAmount($first), exactAmount($rest)))->toBe('100.000000');
});

it('empties a moving average pool at exactly the received total', function (): void {
    config(['inventory.costing.default_method' => 'moving_average']);
    exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: '100'), 'GR-EXACT');

    expect(exactAmount(exactPost('goods_issue', new LineData(1, 1, 1, 3), 'GI-EXACT')))->toBe('100.000000');
});

it('rejects a negative, invalid, inconsistent or outbound total cost', function (): void {
    exactPost('purchase_receipt', new LineData(1, 1, 1, 5, unitCost: 10), 'GR-STOCK');

    expect(fn() => exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: '-1'), 'GR-NEG'))
        ->toThrow(DomainException::class, 'Total cost')
        ->and(fn() => exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: '1e2'), 'GR-SCI'))
        ->toThrow(DomainException::class, 'Total cost')
        ->and(fn() => exactPost('purchase_receipt', new LineData(1, 1, 1, 3, unitCost: 40, totalCost: '100'), 'GR-MISMATCH'))
        ->toThrow(DomainException::class, 'Total cost')
        ->and(fn() => exactPost('goods_issue', new LineData(1, 1, 1, 1, totalCost: '10'), 'GI-TOTAL'))
        ->toThrow(DomainException::class, 'Total cost')
        ->and(DB::table('inv_documents')->count())->toBe(1);
});

it('hashes the total cost canonically and leaves hashes without it unchanged', function (): void {
    $id = exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: '100'), 'GR-HASH')->id;

    expect(exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: 100.0), 'GR-HASH')->id)->toBe($id)
        ->and(fn() => exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: '100.000001'), 'GR-HASH'))
        ->toThrow(DomainException::class, 'different payload')
        ->and((new LineData(1, 1, 1, 3, unitCost: 4))->jsonSerialize())->not->toHaveKey('totalCost');
});

it('reverses an exact-total receipt to a zero value', function (): void {
    $receipt = exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: '100'), 'GR-EXACT');
    $reversal = app(InventoryManager::class)->reverse(new ReversalRequest($receipt->id, 'wrong supplier'));

    expect(exactAmount($reversal))->toBe('100.000000');
});
