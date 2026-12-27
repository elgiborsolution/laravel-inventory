<?php

use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\ReversalRequest;
use ESolution\Inventory\DTO\TransferData;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Services\InventoryManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->installInventorySchema();
    DB::table('inv_organizations')->insert([
        'id' => 2, 'type' => 'warehouse', 'code' => 'WH-02', 'name' => 'Second Warehouse',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    config(['inventory.numbering.enabled' => true]);
});

function numberedReceipt(string $date = '2026-12-10', int $organization = 1, ?string $documentNo = null, ?string $externalId = null, int $uom = 1): Document
{
    return app(InventoryManager::class)->post(new DocumentData(
        type: 'purchase_receipt',
        organizationId: $organization,
        trxDate: $date,
        lines: [new LineData(1, $uom, $organization, 2, unitCost: 5)],
        externalId: $externalId,
        documentNo: $documentNo,
    ));
}

test('documents without a number get one from the per-type format, reset every month', function (): void {
    expect(numberedReceipt('2026-12-10')->document_no)->toBe('GR/2026/12/0001')
        ->and(numberedReceipt('2026-12-31')->document_no)->toBe('GR/2026/12/0002')
        ->and(numberedReceipt('2027-01-02')->document_no)->toBe('GR/2027/01/0001')
        ->and(Document::query()->where('document_no', 'GR/2026/12/0002')->value('trx_date')->toDateString())->toBe('2026-12-31');

    config(['inventory.numbering.purchase_receipt' => 'RCV-{YY}{MONTH}-{SEQ:3}']);
    expect(numberedReceipt('2026-12-11')->document_no)->toBe('RCV-2612-001');
});

test('types without their own format use the default format with the type code', function (): void {
    numberedReceipt();
    $issue = app(InventoryManager::class)->post(new DocumentData('scrap', 1, '2026-12-12', [new LineData(1, 1, 1, 1)]));

    expect($issue->document_no)->toBe('SCRAP/2026/12/0001');
});

test('a published numbering block with only enabled falls back to the default format', function (): void {
    config(['inventory.numbering' => ['enabled' => true]]);
    (fn() => $this->mergeNestedDefaults())->call(app()->getProvider(ESolution\Inventory\InventoryServiceProvider::class));

    expect(numberedReceipt()->document_no)->toBe('PURCHASE_RECEIPT/2026/12/0001');
});

test('a caller-provided number is stored as given and takes no counter', function (): void {
    $document = numberedReceipt(documentNo: 'SUPPLIER-77');

    expect($document->document_no)->toBe('SUPPLIER-77')
        ->and(DB::table('elgibor_sequences')->count())->toBe(0)
        ->and(numberedReceipt()->document_no)->toBe('GR/2026/12/0001');
});

test('an auto number a caller already took is skipped and the series stays gapless', function (): void {
    numberedReceipt(documentNo: 'GR/2026/12/0002');

    expect(numberedReceipt()->document_no)->toBe('GR/2026/12/0001')
        ->and(numberedReceipt()->document_no)->toBe('GR/2026/12/0003')
        ->and(numberedReceipt()->document_no)->toBe('GR/2026/12/0004')
        ->and(DB::table('elgibor_sequences')->where('tenant', '1')->value('last_value'))->toEqual(4);
});

test('a run of taken numbers longer than the skip limit fails clearly and leaves no document', function (): void {
    config(['inventory.numbering.purchase_receipt' => 'GR-{SEQ}']);
    foreach (range(1, 51) as $n) {
        numberedReceipt(documentNo: sprintf('GR-%04d', $n));
    }

    expect(fn() => numberedReceipt())->toThrow(DomainException::class, 'Sequence::seed()')
        ->and(Document::query()->count())->toBe(51);
});

test('document numbers are case-sensitive on every database', function (): void {
    expect(numberedReceipt(documentNo: 'gr-77')->document_no)->toBe('gr-77')
        ->and(numberedReceipt(documentNo: 'GR-77')->document_no)->toBe('GR-77')
        ->and(fn() => numberedReceipt(documentNo: 'GR-77'))->toThrow(Illuminate\Database\UniqueConstraintViolationException::class);
});

test('the document number migration is re-runnable after a partial run', function (): void {
    $migration = '2026_12_27_000016_add_document_no_to_inv_documents';
    Schema::table('inv_documents', fn($table) => $table->dropUnique('inv_document_number_unique'));
    DB::table('migrations')->where('migration', $migration)->delete();
    $this->artisan('migrate', ['--database' => 'testing'])->assertSuccessful();
    DB::table('migrations')->where('migration', $migration)->delete();
    $this->artisan('migrate', ['--database' => 'testing'])->assertSuccessful();

    expect(Schema::hasIndex('inv_documents', 'inv_document_number_unique', 'unique'))->toBeTrue()
        ->and(fn() => numberedReceipt(documentNo: 'X') && numberedReceipt(documentNo: 'X'))
        ->toThrow(Illuminate\Database\UniqueConstraintViolationException::class);
});

test('numbering is off by default: documents keep a null number and no counter is written', function (): void {
    config(['inventory.numbering.enabled' => false]);
    $this->refreshApplication(); // fresh config from the package file
    $this->installInventorySchema();

    expect(config('inventory.numbering.enabled'))->toBeFalse()
        ->and(numberedReceipt()->document_no)->toBeNull()
        ->and(numberedReceipt(documentNo: 'GR-MANUAL')->document_no)->toBe('GR-MANUAL')
        ->and(DB::table('elgibor_sequences')->count())->toBe(0);
});

test('the idempotency hash of a document without a number is unchanged from 4.4', function (): void {
    $data = new DocumentData('purchase_receipt', 1, '2026-12-10', [new LineData(1, 1, 1, 2, unitCost: 5)], externalId: 'GR-HASH');
    $document = app(InventoryManager::class)->post($data);

    // 4.4 hashed every DocumentData property; documentNo did not exist.
    $payload = get_object_vars($data);
    unset($payload['documentNo']);
    $payload['lines'] = array_map(fn(LineData $line): array => $line->jsonSerialize(), $data->lines);
    $payload['reservationConsumptions'] = [];

    expect($document->idempotency_hash)->toBe(hash('sha256', json_encode($payload, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)));
});

test('an idempotent retry returns the first document and takes no new number', function (): void {
    $first = numberedReceipt(externalId: 'GR-RETRY');
    $retry = numberedReceipt(externalId: 'GR-RETRY');

    expect($retry->id)->toBe($first->id)
        ->and($retry->document_no)->toBe('GR/2026/12/0001')
        ->and(numberedReceipt()->document_no)->toBe('GR/2026/12/0002');
});

test('each organization numbers its own series', function (): void {
    expect(numberedReceipt(organization: 1)->document_no)->toBe('GR/2026/12/0001')
        ->and(numberedReceipt(organization: 2)->document_no)->toBe('GR/2026/12/0001')
        ->and(numberedReceipt(organization: 1)->document_no)->toBe('GR/2026/12/0002')
        ->and(DB::table('elgibor_sequences')->pluck('tenant')->sort()->values()->all())->toBe(['1', '2']);
});

test('a failed posting releases its number', function (): void {
    expect(fn() => numberedReceipt(uom: 99))->toThrow(DomainException::class);

    expect(Document::query()->count())->toBe(0)
        ->and(numberedReceipt()->document_no)->toBe('GR/2026/12/0001');
});

test('a posting rolled back by the caller releases its number', function (): void {
    DB::beginTransaction();
    numberedReceipt();
    DB::rollBack();

    expect(numberedReceipt()->document_no)->toBe('GR/2026/12/0001');
});

test('transfers and reversals are numbered too', function (): void {
    $receipt = numberedReceipt('2026-12-10');
    $transfer = app(InventoryManager::class)->transfer(new TransferData(1, 2, '2026-12-11', 'TR-1', [new LineData(1, 1, 1, 1)]));
    $reversal = app(InventoryManager::class)->reverse(new ReversalRequest($transfer->id, 'Wrong warehouse'));

    expect($receipt->document_no)->toBe('GR/2026/12/0001')
        ->and($transfer->document_no)->toBe('TRF/2026/12/0001')
        ->and($reversal->document_no)->toBe('REV/' . now()->format('Y/m') . '/0001');
});

test('an invalid caller number is rejected', function (string $number): void {
    expect(fn() => numberedReceipt(documentNo: $number))->toThrow(DomainException::class);
})->with(['empty' => '', 'blank' => '   ', 'too long' => str_repeat('A', 129)]);
