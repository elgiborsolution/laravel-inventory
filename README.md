# Laravel Inventory

`elgibor-solution/laravel-inventory` provides an extensible Laravel Inventory
Core with scoped stock, append-only ledger, costing layers, tracking, document
workflow, Stock Cards, and reservations. The package keeps its public namespace
at `ESolution\Inventory`.

Accounting and approval are optional bridges. Inventory Core does not implement
a General Ledger and does not own journal tables.

## Installation

Requires **Laravel 12 or 13** and PHP **8.2 or later** for Core and all nine modules. The selected Laravel
version and other dependencies may require a newer PHP version.

Core now bundles all nine modules with runtime autoload. Install Core once;
activate a module by publishing its configuration, then migrate on the next
Artisan invocation. No module Composer require or activation boolean is needed.
Existing published module configuration activates that module after upgrading.

```bash
php artisan config:clear
php artisan vendor:publish --tag=inventory-wms-config
php artisan migrate
php artisan inventory:modules
```

Panduan Bahasa Indonesia: [instalasi project baru dan project lama](docs/INSTALLATION.md),
termasuk aktivasi modul, konfigurasi, migrasi data lama,
integrasi Accounting/Approval, verifikasi, dan deployment.
Lihat [kegunaan, fungsi, dan fitur sembilan modul](docs/INSTALLATION.md#51-kegunaan-fungsi-dan-fitur-sembilan-modul)
untuk contoh penggunaan dan batas tanggung jawab aplikasi host.

```bash
composer require elgibor-solution/laravel-inventory
php artisan vendor:publish --tag=inventory-config
php artisan migrate
php artisan inventory:validate-config
```

For a local path repository, require the development version after registering
the repository in the host project's `composer.json`:

```bash
composer require elgibor-solution/laravel-inventory:@dev
```

Module code lives in `packages/*` inside the installed Core package. The Core
manifest replaces the old standalone module package names to avoid duplicate
classes. See the [upgrade guide](docs/INSTALLATION.md) before switching an existing
installation with separately installed modules.

## Service usage reference

Panduan [input, hasil service, error, dan retry](docs/SALES_PURCHASING_INTEGRATION.md#panduan-input-dan-hasil-service)
memuat contoh Core dan navigasi ke service kesembilan modul. JSON model adalah
proyeksi contoh, bukan kontrak endpoint HTTP bawaan. Untuk extension points lihat
[service internal](docs/ECOSYSTEM_RELEASE.md#referensi-service-internal).

## Configuration

The published `config/inventory.php` controls organization/storage depth,
costing scope, negative-stock policy, idempotency, optional bridges, and
after-commit behavior. When upgrading, compare and merge configuration changes
manually to preserve project-specific values; do not force-overwrite host config.

Accounting is off by default:

```php
'accounting' => [
    'enabled' => false,
    'connection' => null,
    'tenant_payload_key' => null,
    'service_code_map' => [
        'purchase_receipt' => 'PURCHASE_CREDIT',
        'warehouse_transfer.intra_company' => null,
    ],
],
```

When enabling it, install `elgibor-solution/laravel-accounting` in the host
project and validate deployment prerequisites:

```bash
php artisan inventory:accounting:validate
```

See [Accounting Bridge](docs/ACCOUNTING_BRIDGE.md) for mapping, transaction,
tenant, and reversal behavior.

Approval Flow is also optional. When `e-solution/laravel-approval-flow` is
installed, validate its identity resolver, status field, service-auth posture,
and published workflows:

```bash
php artisan inventory:approval:validate
```

See [Approval Bridge](docs/APPROVAL_BRIDGE.md) for submit, callback, status
ownership, rejection, cancellation, and idempotent resume behavior.

approval-flow only writes the approval status to models listed in
`approval-flow.approvable_types` (or the morph map). When approval-flow is
installed, Inventory adds `Document` to that list automatically, keyed by
`Document::getMorphClass()` (the type the bridge submits; the id is the document
key as a string), as
`['model' => Document::class, 'tenant_column' => 'organization_id']`.
Existing host entries are kept. To manage the list yourself, set
`inventory.approval.register_approvable_types` to `false`.

Tenant ownership: approval-flow checks a document's `organization_id` against
the tenant id from the app's approval-flow `IdentityResolver`, so **that tenant
id must equal the Inventory `organization_id`** of the documents the user may
submit. If your tenant model differs, register the entry yourself. You can set
`'tenant_scoped' => false` to disable the check, but this is not recommended:
any user allowed to submit approvals could then target any Inventory document.

For Sales reservation, atomic partial fulfillment, walk-in sale, Purchasing
receipt, and availability examples, see
[Sales and Purchasing Integration](docs/SALES_PURCHASING_INTEGRATION.md).

The optional Retail vertical is bundled under the historical
`elgibor-solution/laravel-inventory-retail` package under `packages/retail`.
See [Retail package documentation](packages/retail/README.md) for stock-bearing
variant matrices, Consignment, POS, and E-Commerce integration.

The optional WMS vertical is bundled under the historical
`elgibor-solution/laravel-inventory-wms` package under `packages/wms`. See
[WMS package documentation](packages/wms/README.md) for put-away/picking
strategies, tasks, waves, LPNs, replenishment, cross-docking, and the TMS
integration pattern.

The optional Manufacturing vertical is bundled under the historical
`elgibor-solution/laravel-inventory-manufacturing` package under
`packages/manufacturing`. See [Manufacturing package documentation](packages/manufacturing/README.md)
for immutable versioned BOMs, atomic production orchestration, WIP chaining,
variance tracking, and the accounting blocker.

The optional Healthcare vertical is bundled under the historical
`elgibor-solution/laravel-inventory-healthcare` package under
`packages/healthcare`. See [Healthcare package documentation](packages/healthcare/README.md)
for the tracking preset, Core-owned deterministic FEFO, controlled expired
receipts, COA enforcement, recall veto, and forward traceability.

The optional Food vertical is bundled under the historical
`elgibor-solution/laravel-inventory-food` package under `packages/food`. See
[Food package documentation](packages/food/README.md) for immutable versioned
Recipes, idempotent MTO triggers, atomic RecipeBatch actual-cost roll-up, the
Halal tracking preset, optional Core FEFO, and the accounting blocker.

The optional Asset vertical is bundled under the historical
`elgibor-solution/laravel-inventory-asset` package under `packages/asset`. See
[Asset package documentation](packages/asset/README.md) for serialized checkout,
portable active-allocation protection, Reservation-based loans, derived overdue
notification, and the documented Core serial-status limitation.

The optional Project vertical is bundled under the historical
`elgibor-solution/laravel-inventory-project` package under `packages/project`.
See [Project package documentation](packages/project/README.md) for exact
Reservation-backed allocations, replenishment, atomic reallocation, partial
material draw, and allocation reporting without new stock behavior or presets.

The bundled [Library module](packages/library/README.md) provides
per-copy circulation, reservation-backed ready Holds, renewals, derived overdue,
and fine records. Waiting Holds do not reserve stock.

The optional Automotive package under `packages/automotive` provides serial
Compliance tracking, ordinary Core work-order parts issues, and usage reporting.
See [Automotive documentation](packages/automotive/README.md) for external
references and the fail-closed accounting decision.

## Posting example

```php
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\Facades\Inventory;

$document = Inventory::post(new DocumentData(
    type: 'purchase_receipt',
    organizationId: $organizationId,
    trxDate: now()->toDateString(),
    externalId: 'GR-001',
    lines: [
        new LineData(
            itemId: $itemId,
            uomId: $uomId,
            warehouseId: $warehouseId,
            qty: 10,
            unitCost: 5000,
        ),
    ],
));
```

When the exact line total is known (e.g. 100.000000 for 3 units), pass
`totalCost: '100'` instead of `unitCost`: the ledger amount and the cost layer take
exactly that total and `unit_cost` is the derived 6-decimal display value. Inbound
lines only; a negative value is rejected.

With Accounting Bridge enabled, caller-owned financial lines can be forwarded
without Core calculating revenue or tax:

```php
additionalJournalLines: [
    ['mapping_key' => 'purchase_credit_ap_k', 'amount' => 50000],
],
```

## Costing, locks, reorder and queries

- **Costing method** resolves per line: `inv_policy_overrides` row with
  `policy_type = costing` and `value = {"method": ...}` for item+location, then
  item, then location; then `inv_items.costing_method`; then
  `inventory.costing.default_method`. Methods: `fifo`, `fefo`, `moving_average`
  (recalculated on every receipt) and `weighted_average`
  (`inventory.costing.weighted_average.basis`: `period` = opening balance before
  the period plus receipts in the period up to the document date, period = the
  organization's `inv_inventory_calendars` row else the calendar month; `batch` =
  average of the open cost layers consumed; reversals and reversed documents are
  not period receipts). Average methods never issue into negative stock. Unknown
  methods are rejected. One cost pool uses one method: location (rack) overrides
  require `inventory.costing.scope = rack` and are otherwise rejected at creation,
  at posting and by `inventory:validate-config`.
- **Reversal of average-costed documents** is accepted only while the document is
  still the last movement in its cost pool; after a later movement post a
  correcting adjustment instead. The check uses the method recorded on each ledger
  row (`inv_stock_ledgers.costing_method`), not the item's current method.
- **Locks and freezes:** `Inventory::lock($itemId, 'warehouse'|'rack', $scopeId, $qty)`
  keeps that quantity out of outbound movements (and out of `availability()`);
  `Inventory::freeze(?$itemId, $scopeType, $scopeId)` blocks every movement at the
  scope except `stock_count`/`stock_opname`; `Inventory::unlock($id)` ends either
  (idempotent; the row is kept as history). A warehouse-level line is checked
  against locks on any rack of that warehouse.
- **Reorder:** add `inv_reorder_rules` (item, warehouse, `reorder_point`) and
  schedule `php artisan inventory:reorder:check` (use the scheduler's
  `withoutOverlapping()`). At most one open notification exists per rule; it
  resolves when available stock rises above the point. `Events\ReorderPointReached`
  is dispatched after commit. Inventory never creates purchase documents.
- **Queries:** `Inventory::availability()`, `stockCard()`, `movements($itemId,
  $scopeType, $scopeId, $from, $to)` and `valuation($scopeType, $scopeId, ?$itemId)`.
  Repository contracts `ItemRepository`, `LedgerRepository` (append-only) and
  `ReservationRepository` can be rebound.
- **Tracking** rules resolve from the item category's `policies.tracking`, overridden
  key by key by the item's `tracking`. Certificates attach only to an existing
  Batch or Serial. Postings move the `inv_serials` row with the stock, inside the
  posting transaction and with the row locked. A receipt (or the inbound side of a
  transfer) sets `in_stock` at the line's warehouse/storage location. An issue
  requires `in_stock` at that location and sets `issued`. `reverse()` restores the
  previous state, and rejects the reversal if the serial has moved since.
- **Bundle/Kit:** an item with `item_type = 'kit'` holds no stock; its bill lives in
  `inv_kit_components`. Define it with `Inventory::defineKit($kitId, [['item_id' =>
  $componentId, 'qty' => 2, 'uom_id' => $uomId], ...])` (qty per one kit base unit;
  components must be stock items, qty > 0, no self or cyclic reference).
  `Inventory::kitAvailability($kitId, $warehouseId)` returns whole kits: the minimum
  over components of floor(available ÷ qty per kit), net of reservations and locks.
  An outbound kit line (issue, sale, delivery) is expanded in the same transaction
  into one component line per component (meta `_kit`), costed by each component's
  own method; the kit line gets `_kit_cost` (sum of component costs) and no ledger or
  Stock Card rows. If any component is short the whole posting rolls back.
  `reverse()` reverses the component movements. `Inventory::reserveKit()` reserves
  every component (`reserve()` rejects a kit); to fulfil, pass one
  `ReservationConsumptionData` per component reservation with the kit's `lineNo`.
  Receiving a kit is rejected unless `inventory.kits.explode_on_receipt` is `true`,
  which receives the components and splits the kit cost by each component's
  `cost_share` (default equal per component line; half-up rounding, remainder on
  the last component). A kit bill cannot be changed while its components have open
  reservations.

  *Transfer a kit:* pass the kit as a `transfer()` line. Each component moves with
  its own costing method (FIFO, FEFO, Moving or Weighted Average): the component
  qty is kit qty × qty per kit (rounded once), and the destination receives exactly
  the value issued at the source, so the network value is conserved. The kit line
  gets no ledger rows. Reservations and locks on the components apply as for a
  plain transfer, and `reverse()` reverses the component lines.

  ```php
  Inventory::transfer(new TransferData(1, $targetWarehouseId, '2026-12-27', 'TR-KIT-1', [
      new LineData($kitId, $uomId, $sourceWarehouseId, 3),
  ]));
  ```

  For rack-located components, give a component's `source_storage_location_id` and
  `target_storage_location_id` in the kit line meta `components` (transfer lines only).
  Each must belong to its warehouse.

  *Count a kit:* a kit line in a `stock_count`/`stock_opname` document counts its
  components, and each component gets its own variance. The kit line meta `mode` is
  required. `replace` sets each component's count to counted kits × qty per kit (any
  loose units are counted as missing). `add_to_loose` adds each component's separately
  counted `loose_qty`, which is required for every component (0 if none). A component
  counted both directly and through a kit, or through two kits, is rejected as ambiguous.

  ```php
  new LineData($kitId, $uomId, $warehouseId, 2, meta: ['mode' => 'add_to_loose', 'components' => [
      ['item_id' => $componentA, 'loose_qty' => 1],
      ['item_id' => $componentB, 'loose_qty' => 0],
  ]]);
  ```

  *Tracked components:* a component whose item requires a batch
  (`batch_required_on_receipt`) or serials (`serial_required_on_receipt`/
  `serial_required_on_issue`) must be listed in the kit line's meta, otherwise the
  posting is rejected. This applies to issue, receipt, transfer and count:

  ```php
  new LineData($kitId, $uomId, $warehouseId, 2, meta: ['components' => [
      ['item_id' => $batchedId, 'batch_id' => 70],
      ['item_id' => $serialisedId, 'serial_ids' => [11, 12, 13, 14]], // one serial per unit
  ]]);
  ```

  A serial component gets one line per serial and cannot carry bonus quantity. A
  batch component in a count is counted for that batch only. A serial component in a
  count lists the counted serials (one per counted unit) and is counted like a direct
  serial count (see *Count serials* below).
- **Count serials (since 4.3.0):** a `stock_count`/`stock_opname` line for a
  serial-tracked item lists the counted serials in meta `serial_ids`, one per counted
  unit (`qty` = number of serials), at the line's warehouse or rack. At posting, the
  serials in stock there but not counted are issued as count loss and get status `lost`.
  Only a `lost` serial counted again is received as found, at the line's `unitCost` or
  else the pool average. A sold, issued or reversed-away serial, an unknown serial, one
  of another item, or one in stock elsewhere (transfer it instead) is rejected. A rack
  count is refused while serials of the item have no rack in that warehouse; count them
  at warehouse level, which covers every rack. `_stock_count` records
  `missing_serial_ids` and `found_serial_ids`. The 4.3.0 migration marks existing
  `issued` serials whose last movement was a count loss `lost`.

  ```php
  new LineData($itemId, $baseUomId, $warehouseId, 2, $rackId, meta: ['serial_ids' => [11, 14]]);
  ```
- **Transfers and destination references:** the transfer destination is a warehouse
  only (`TransferData::$targetWarehouseId`); there is no polymorphic destination
  reference. Link the business document (e.g. a transfer order) with
  `source_type`/`source_id`.
- **Trees:** creating or re-parenting an `Organization`/`StorageLocation` requires an
  enabled level under an active parent of a higher level; disabling a level only
  affects new nodes.

### Events

| Event | Dispatched |
|---|---|
| `Events\DocumentPosted` | Once per document reaching `posted` (post, approved resume, transfer, reversal), after the outer transaction commits; never for rolled-back or approval-paused documents. |
| `Events\AccountingSyncFailed` | After commit, when the external journal call failed (the document stays posted). |
| `Events\ReorderPointReached` | After commit, once per newly opened reorder notification. |

### Retry and idempotency

| Operation | Retry behaviour |
|---|---|
| `post()` | Idempotent per `(organization_id, source_type, external_id)`; a different payload with the same key is rejected. Without `externalId` every call creates a document. |
| `transfer()` / `reverse()` | Idempotent per external ID (reversal default `reversal:{id}`); a document can be reversed once. |
| `resumeApproved()` | Exactly once; duplicates return the posted document. |
| `consume()` | Idempotent per `(reservation, idempotency key)`; a different payload is rejected. |
| `syncAccounting()` | Idempotent per source document. |
| `release($id)` | Full release (no quantity) is safe to retry: a second call is rejected because nothing remains. A partial `release($id, $qty)` is **not** idempotent. |
| `reserve()`, `lock()`, `freeze()` | **Not** idempotent: a retry creates another row. After an unknown outcome look the row up (reservations by `source_type`/`source_id`) before retrying. |
| `unlock()`, `inventory:reorder:check` | Idempotent. |

All of these run in a database transaction with row locks; a failure leaves no partial effect.

## HTTP routes and permissions

The package registers no HTTP routes; permission guards are therefore N/A. Host
applications that expose inventory endpoints must authorize them with
`Inventory.<Resource>.<Action>` permissions (e.g. `Inventory.Documents.Post`).

## Upgrading

### 4.0 (from 3.x)

Major release: quantity and money math now uses bcmath on decimal strings (6 decimals,
half-up; division at 12 decimals before the final rounding) instead of float, in Core and
in the bundled modules (`packages/*`, which now require Core `^4.0`). No migration.
Compare returned values with `ESolution\Inventory\Support\Decimal::cmp()` or `bccomp()`,
not `===` or float casts.

- **Return types changed from float to string** (6-decimal numeric strings such as
  `"8.000000"`). Arithmetic and loose comparisons (`<`, `==`) on them still work in PHP,
  but strict checks (`=== 8.0`, `is_float()`) and JSON output (`"8.000000"` instead of
  `8`) change:
  - `StockAvailability::$onHandQty`, `$reservedQty`, `$lockedQty`, `$availableQty` and
    `availableQty()`;
  - `Inventory::valuation()` (`qty`, `value`), `movements()` (`qty`, `qty_bonus`,
    `unit_cost`, `amount`) and every amount/quantity in `stockCard()` rows;
  - `CostingResult::$quantity`, `$unitCost`, `$amount` and its allocations;
  - `AccountingPostingData::$totalCost` and the `amount` of the journal lines sent to
    laravel-accounting (which parses strings with bcmath);
  - `Item::baseUnitsPer()`, `Item::toBaseQty()`, `KitService::componentQty()`,
    `Reservation::$remaining_qty`, `StockLedger::signedTotals()`;
  - the `_inventory_pricing` and `_stock_count` line metadata values;
  - bundled modules: Project `AllocationData::$qty` and `AllocationTotals`, Retail
    `ConsignmentPosition`, WMS `PickingRequest`/`PutAwayRequest`/`PickingSuggestion::$qty`,
    `LocationInventory::quantity()` and `LocationCandidates::occupiedQty()`/`itemQty()`,
    Manufacturing `BomComponentData::$qty`/`ProductionOrderData::$plannedQty`, Food
    `RecipeComponentData::$qty`/`RecipeBatchData::$plannedQty`.
  Decimal model attributes (Core ledgers, layers, document lines, stock cards,
  reservations, locks, kit components, reorder rules, and the bundled modules' BOM/Recipe,
  Production Order, WMS, consignment and Project models) are cast with
  `ESolution\Inventory\Support\DecimalCast`: 6-decimal strings on every driver,
  SQLite included (previously floats there, and `float` casts in the bundled modules).
  A subclass that overrides `Item::baseUnitsPer()`/`toBaseQty()` with a `float` return
  type must change it to `string`.
- **Inputs accept `int|float|string`.** `LineData`, `ReservationConsumptionData`,
  `reserve()`, `reserveKit()`, `release()`, `consume()`, `lock()` and the bundled modules'
  quantity/cost parameters and DTOs take decimal strings;
  pass strings for exact values (a float such as `123456789012.345678` has already lost
  digits). Non-numeric strings, NaN, INF and scientific notation (`1e5`) are rejected.
- `ReservationRepository::activeRemaining()` now returns `int|float|string`; existing
  implementations returning `float` stay valid.
- `CostingDriver::issue()`/`receipt()` take numeric strings (`string $quantity`, etc.)
  instead of `float`. A custom driver must change those parameter types to `string` (or a
  wider `int|float|string`) and should compute with `Decimal`/bcmath.
- Idempotency hashes use canonical 6-decimal strings, so `5`, `5.0`, `'5'` and
  `'5.000000'` are the same payload. Hashes of documents and reservation consumptions
  posted under 3.x change: let in-flight retries finish (or abandon them) before
  upgrading, or a retry spanning the upgrade is rejected as a different payload.
- An issue that empties a costing pool now takes the pool's exact remaining value (FIFO
  included, previously average costing only), so a pool at quantity 0 is worth exactly 0.
  Receipt ledger amounts are the exact `qty × unitCost`; the layer unit cost is that amount
  ÷ (paid + bonus quantity) rounded to 6 decimals.

### 3.1

Run the new migrations. They add `inv_stock_locks.mode`, the reorder tables,
composite batch/serial ownership foreign keys, and CHECK constraints (triggers on
SQLite) for reservation totals and `scope_type` (`warehouse`/`rack`). Existing rows
that violate them make the migration fail; fix them first.

- Items resolving to `weighted_average` were silently costed as FIFO before; they
  are now valued by Weighted Average. Unknown costing methods are now rejected.
- Rows in `inv_stock_locks` (previously only reducing `availability()`) now block
  outbound movement of the locked quantity.
- Category `policies.tracking` now applies to its items.
- Creating `Certificate`, `Organization` and `StorageLocation` models now validates
  ownership and level configuration (see above).
- New nullable `inv_stock_ledgers.costing_method` records the method that costed
  each movement; older rows stay NULL.
- New table `inv_kit_components` and `item_type = 'kit'` (see Bundle/Kit). The
  package now requires `ext-bcmath`.

### 3.0

- **Laravel 11 support dropped** (every 11.x release is blocked by security
  advisories). Requires Laravel 12 or 13, PHP ^8.2.
- **Units of measure are converted.** Lines in a non-base UOM are posted to the
  ledger, cost layers and Stock Card in base units (`qty × factor`, unit cost
  `÷ factor`) using `inv_uom_conversions` (direct or inverse row). Stock lines
  whose UOM has no conversion to the item's base UOM are now rejected. Add the
  missing conversion rows before upgrading.
- **Fulfilment issues respect reservations.** Document types listed in
  `inventory.policies.reservation.protect_on` (default `goods_issue`,
  `sales_delivery`, `sale`, `work_order_parts_issue`) may not consume stock
  reserved for a different `source_type`/`source_id` (unless negative stock
  is `allow`). Stock counts, adjustments and write-offs are never blocked. Issue
  fulfilment documents with the reservation's source reference.
- **Accounting is posted after commit.** Run the new migration (it adds
  `accounting_journal_id`, `accounting_synced_at` and `accounting_error` to
  `inv_documents`, and marks already-posted documents as synced). Mapping errors
  still roll back. An external accounting failure no longer throws: the document
  stays posted, the error is logged and stored in `accounting_error`, and
  `Events\AccountingSyncFailed` is dispatched. Retry with
  `php artisan inventory:accounting:sync` (`--list` shows pending documents) or
  `Inventory::syncAccounting($documentId)`. Both are idempotent, and the method
  must be called outside a DB transaction (a REPEATABLE READ snapshot could miss
  a journal created by another worker).
  Documents posted before the upgrade have no `_accounting_context.skip` flag;
  don't manually re-sync pre-upgrade ownership-neutral (consignment) receipts.
  Units are converted and rounded to 6 decimals; batch/serial-tracked lines must
  use the base UOM. Inbound journals must include the credit side in
  `additionalJournalLines`. `source_id` is sent as a string; on PostgreSQL use
  the laravel-accounting release with a string `source_id` column.
- Negative-stock cost layers are dated by the document `trx_date`.
- Custom `AccountingBridge` implementations may implement
  `Contracts\ValidatesAccountingPosting` to validate inside the transaction.

## Development checks

For atomic warehouse and rack transfers of any stock item and exact-cost corrections, see
[Transfer and reversal](docs/TRANSFER_REVERSAL.md). Since 4.3.0 a transfer line takes any costing
method and scope, batches, serials and racks:

```php
new LineData($itemId, $baseUomId, $sourceWarehouseId, 5, $sourceRackId, meta: [
    'batches' => [['batch_id' => 70, 'qty' => 4], ['batch_id' => 71, 'qty' => 1]], // or batchId: 70
    'target_storage_location_id' => $targetRackId,
]);
new LineData($itemId, $baseUomId, $sourceWarehouseId, 2, meta: ['serial_ids' => [11, 12]]); // or serialId: 11 for one unit
```

Since 4.2.0 they work with the
Accounting and Approval bridges: they pause only for a configured approval workflow, a transfer
journals only between different warehouse inventory accounts
(`inventory.accounting.warehouse_inventory_accounts`), and a reversal posts the reversal of the
original journal. The reversal undoes the whole original journal, AP and tax lines included, and
`tenantIdentity` is not passed on reversal: resolve the tenant before calling `reverse()`
(see [Transfer and reversal](docs/TRANSFER_REVERSAL.md#accounting)). Transfer mapping keys must be
dynamic; `inventory:accounting:validate` checks this. A rejected or cancelled reversal is terminal and does not block a new
reversal request; only one pending or posted reversal per document is allowed.

See the [ecosystem installation and release runbook](docs/ECOSYSTEM_RELEASE.md),
[generated API/schema reference](docs/SOURCE_REFERENCE.md), and
[release notes and known limitations](docs/RELEASE_NOTES.md). `composer release:preflight`
checks the release register `IMPLEMENTATION_TODO.md`; it does not replace the release evidence in the runbook.

```bash
composer check
composer audit
composer validate --strict
composer release:preflight
```

Concurrency tests run real parallel PHP workers and need an isolated database:
`INVENTORY_TEST_DATABASE=inventory_test_x INVENTORY_TEST_DRIVER=mysql|pgsql
INVENTORY_TEST_HOST=… INVENTORY_TEST_PASSWORD=… vendor/bin/pest tests/Feature/Phase1ConcurrencyTest.php`
(CI runs them on MySQL 8.4 and PostgreSQL 16).

The fresh baseline migrations are intended for new installations. Migration of
legacy production data is outside the baseline package.

## License

Apache-2.0
