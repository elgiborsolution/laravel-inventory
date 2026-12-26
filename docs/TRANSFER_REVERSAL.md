# Warehouse transfer and stock reversal

`Inventory::transfer(TransferData $data)` moves stock between warehouses or racks
in one transaction. Each line is issued at the source with the item's own costing method
(FIFO/FEFO layers, Moving Average, Weighted Average on period or batch basis, the same
value an issue takes). The destination then receives one cost layer per issued source
layer at exactly the issued amount, keeping its batch. Value is conserved to 0.000001, and
FIFO costs are not averaged across transferred layers.

```php
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\TransferData;
use ESolution\Inventory\DTO\ReversalRequest;
use ESolution\Inventory\Facades\Inventory;

$transfer = Inventory::transfer(new TransferData(
    organizationId: $organizationId,
    targetWarehouseId: $branchWarehouseId,
    trxDate: now()->toDateString(),
    externalId: "tent-schedule:{$scheduleId}:v1",
    lines: [new LineData($itemId, $uomId, $hoWarehouseId, 3)],
    sourceType: 'tent_schedule',
    sourceId: (string) $scheduleId,
));

$reversal = Inventory::reverse(new ReversalRequest(
    documentId: $transfer->id,
    reason: 'Schedule cancelled',
    externalId: "tent-schedule:{$scheduleId}:cancel-v1",
));
```

## Supported scope

- Transfer (since 4.3.0): any active stock item, any costing method and costing scope
  (warehouse or rack), any UOM for untracked items (tracked items use the base UOM).
  The source rack is `LineData::$storageLocationId`, the target rack is the line meta
  `target_storage_location_id`; each must belong to its warehouse. The target may be the
  same warehouse when the racks differ.
  - Batch: `batchId`, or meta `batches` `[{batch_id, qty}]` adding up to the line
    quantity. Each batch moves with its own layers, is validated for issue (expiry, recall,
    certificates per policy), and arrives as the same batch.
  - Serial: meta `serial_ids` (or `serialId` for one unit), one per unit. Each serial must
    be in stock at the source location, and its row moves to the target.
  - Shortages, unknown serials or batches, and negative layers at the source are rejected.
    A transfer never books negative stock. At the destination, arriving stock settles
    negative layers exactly as a receipt does (same cost adjustment, exact value carried).
  - A kit line moves its components through the same path. Tracked and rack components
    come from the kit line meta `components` (see README Bundle/Kit).
- Reversal: any costing method (FIFO/FEFO, Moving Average, Weighted Average), any
  costing scope (warehouse or rack), any UOM, and batch/serial-tracked lines. The
  reversal mirrors each original line (location, batch, serial) and restores the
  exact original cost layers and ledger amounts. For Moving/Weighted Average the
  pool is re-averaged by every movement, so a reversal is only accepted while the
  document is still the last movement in its cost pool; otherwise it is rejected
  and the correction must be posted as a new adjustment (re-posting the original
  amount could leave an emptied pool with value). The guard uses the method
  recorded on the original ledger rows (`inv_stock_ledgers.costing_method`), not
  the item's current method; pre-3.1 rows without it count as average unless the
  pool's rows match their FIFO cost layers.
- Approval (since 4.2.0): a transfer or reversal pauses only when the approval bridge reports a
  configured workflow for its module (`warehouse_transfer` or `reversal`, action `create`).
  With approval-flow installed but no workflow for the type, it posts directly. A paused document
  waits in `waiting_approval` with no stock effects; a transfer keeps its request in the
  `_transfer` document meta. On approval `ResumeApprovedDocument` executes it in one transaction,
  re-checking availability and layers at that point. A rejected reversal is always
  `cancelled` (terminal, whatever `rejection_status_map` says). A cancelled reversal releases its
  `reversal_of_id` and idempotency key (kept in `_cancelled_reversal` meta and `source_id`), so a new
  reversal request for the original is allowed. The unique `reversal_of_id` index and the original's
  row lock still allow only one active (pending or posted) reversal.
- Accounting (since 4.2.0): see "Accounting" below. Custom movement policies and cost
  overrides are rejected before committing effects.
- Reversal supports posted `purchase_receipt`, `positive_adjustment`,
  `goods_issue`, `negative_adjustment`, `scrap`, and `warehouse_transfer` documents.
  Reservation-linked fulfillment, custom line metadata, negative/adjusted cost
  layers, and reversing a reversal are not supported.
- Cross-company accounting is outside this API; the host must map and authorize
  warehouse relationships appropriate to its organization.

## Accounting

Both operations use the posting path of other documents: the journal payload is validated inside
the inventory transaction, the journal posts after commit, and a failure is stored in
`accounting_error` and retried idempotently by `php artisan inventory:accounting:sync`.

- **Transfer**: map warehouses to inventory accounts in
  `inventory.accounting.warehouse_inventory_accounts` (warehouse id => account id, optional
  `'default'`). When the source and destination resolve to the same account, no journal is needed:
  the document is marked synced with no journal. Otherwise one balanced journal debits the
  destination account and credits the source account for exactly the transferred value
  (amounts are netted per account). The service is `service_code_map.warehouse_transfer`
  (default `STOCK_TRANSFER`) and the roles `inventory_debit` / `inventory_credit` in
  `document_mapping_keys.warehouse_transfer`. Those keys must be dynamic (`is_dynamic`) in
  laravel-accounting so the account id from the payload is used. A non-dynamic key would
  book its fixed account on both legs, so the in-transaction validation and
  `inventory:accounting:validate` reject it. A gateway implementing `Contracts\InspectsMappingKeys`
  (the default one does) also re-checks at posting time: if both legs would book one account, the
  journal is not posted and the error is recorded. With accounting enabled, an
  unmapped warehouse on an inter-account transfer is rejected before any stock moves.
- **Reversal**: when the original has a journal, the reversal document posts its reversal through
  `JournalService::reverse()` (it is not re-mirrored), so the original journal is never edited.
  When the original needed no journal, neither does the reversal. When the original journal is still
  pending or failed (`accounting_synced_at` empty), the stock reversal is refused until
  `inventory:accounting:sync` settles it, so a journal cannot be posted for stock that was already
  reversed. A retry finds an existing reversal journal (`FindsReversalJournal`) instead of
  reversing twice. The **whole** original journal is reversed, including caller lines such as
  AP or tax from `additionalJournalLines`; post a separate journal if only the stock part should be
  undone. `JournalService::reverse()` takes no tenant, so `tenantIdentity` is not passed on reversal.
  Hosts that route tenants through `tenant_payload_key` must resolve the tenant (e.g. bind the
  tenant context) before calling `reverse()` or `inventory:accounting:sync`.

## Corrections and retries

A transfer requires an external ID. An identical retry returns the original
document; a changed payload using that ID is rejected. Reversal defaults to
`reversal:{documentId}` when no external ID is provided. An identical reversal
retry returns the existing reversal; a different request cannot reverse it again.
A unique database index on `reversal_of_id` reinforces this rule.

Reversal appends opposite ledger entries, restores the original cost layers, and
marks the original document reversed. It does not edit/delete original ledger
entries. Reversal uses the current date; original ledger costs, including blended
bonus costs, are retained.

An inbound layer already consumed cannot be removed, even when replacement stock
exists in another layer. Reverse dependent issues/transfers first. This stricter
provenance check prevents removing historical value from unrelated replacement
stock. Negative-stock configuration never permits transfer/reversal to overdraw.
Reservations and active stock locks reduce availability for outbound effects.

Wrap reversal, replacement transfer/receipt, and business record updates in the
same host `DB::transaction()` on the same connection. A failed replacement then
rolls back the reversal as well. Do not repost documents already represented by
legacy opening balances; legacy migration needs explicit mapping.

Stock operations lock item rows in ID order, sharing the lock anchor used by
reservations and ordinary posting. Posted events are dispatched after commit.
Direct SQL stock writes bypass these protections and are not supported.

## Verification

```bash
php vendor/bin/pest tests/Feature/TransferReversalTest.php
```

For real database tests, create a disposable database whose name starts with
`inventory_test_`, then set `INVENTORY_TEST_DATABASE`. Optional variables are
`INVENTORY_TEST_HOST`, `INVENTORY_TEST_PORT`, `INVENTORY_TEST_USER`,
`INVENTORY_TEST_PASSWORD`, and `INVENTORY_TEST_PREFIX` (e.g. `es_`).

```bash
php vendor/bin/pest tests/Feature/TransferReversalTest.php tests/Feature/TransferConcurrencyTest.php
```

**The selected test database is reset with `migrate:fresh` for each scenario.**
Never select an application database. Concurrency tests launch independent PHP
processes to verify competing transfers, identical retries and double reversal.
Without the dedicated database configuration, concurrency tests are skipped.


## Input dan hasil service

Ikuti [konvensi hasil](SALES_PURCHASING_INTEGRATION.md#konvensi-contoh-dan-error).
API facade menggunakan `TransferReversalService` secara internal. Persyaratan FIFO,
Supported scope di atas berlaku (sejak 4.3.0 semua item stock, metode costing, batch, serial dan rak); bridge Accounting/Approval didukung sejak 4.2.0.

| DTO / parameter | Tipe / default | Fungsi |
|---|---|---|
| TransferData.organizationId | int, wajib | Organisasi pemilik dokumen. |
| targetWarehouseId | int, wajib | Gudang tujuan aktif, berbeda dari setiap gudang sumber. |
| trxDate | string, wajib | Tanggal valid YYYY-MM-DD. |
| externalId | string, wajib | Kunci retry nonkosong, maksimal 128 byte. |
| lines | list<LineData>, wajib | Item/gudang sumber, qty positif maksimal 6 desimal, UOM dasar; tanpa bonus/lokasi/tracking/meta/harga override. |
| sourceType / sourceId | string='inventory' / ?string=null | Referensi host. |
| ReversalRequest.documentId | int, wajib | ID dokumen asal posted yang didukung. |
| reason | string, wajib | Alasan nonkosong. |
| externalId | ?string=null | Default reversal:{documentId}. |

Payload aplikasi transfer sebelum konversi menjadi TransferData:

```json
{"organizationId":1,"targetWarehouseId":2,"trxDate":"2026-10-08","externalId":"TR-001","lines":[{"itemId":1,"uomId":1,"warehouseId":1,"qty":3}]}
```

Gunakan pemanggilan pada awal dokumen ini. Untuk menampilkan hasil:

```php
$result = ['id' => $transfer->id, 'document_type' => $transfer->document_type,
    'status' => $transfer->status->value,
    'lines' => $transfer->lines->map(fn($line) => [
        'warehouse_id' => (int) $line->warehouse_id, 'qty' => (float) $line->qty,
    ])->all()];
```

Proyeksi transfer satu item menghasilkan dua line (sumber lalu tujuan):

```json
{"id":2,"document_type":"warehouse_transfer","status":"posted","lines":[{"warehouse_id":1,"qty":3},{"warehouse_id":2,"qty":3}]}
```

Proyeksi reversal setelah `Inventory::reverse(new ReversalRequest(2, 'Batal'))`:

```json
{"id":3,"document_type":"reversal","status":"posted","reversal_of_id":2,"reversal_reason":"Batal"}
```

Kedua hasil asli adalah Document dengan lines. Arah mutasi tersedia pada ledger;
qty line tidak dibuat negatif. Reversal juga mengubah dokumen asal menjadi reversed.
Contoh error: `Insufficient available stock for transfer or reversal.` atau
`Original stock has been consumed or adjusted; reverse dependent movements first.`
Semua kaki transfer/reversal rollback bersama. Retry dan batas pembatalan mengikuti
Corrections and retries, bukan mengirim transaksi baru setiap terjadi timeout.
