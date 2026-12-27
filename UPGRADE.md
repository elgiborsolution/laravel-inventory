# Upgrade guide

## From 4.4 to 4.5

Minor release. Existing calls behave as before: numbering is off by default and `DocumentData::$documentNo` is
optional.

- Requires `elgibor-solution/laravel-support` ^1.2 (installed automatically).
- Run `php artisan migrate`: adds `inv_documents.document_no` (nullable, unique per organization, case-sensitive)
  and the `elgibor_sequences` counter table from laravel-support. On PostgreSQL the unique index is built
  concurrently (writes continue) and the migration can be re-run after an interruption. On MySQL/MariaDB the column
  and index are added online but take a brief metadata lock at start and end, which waits for open transactions on
  `inv_documents`: run it outside peak hours.
- To number documents automatically, set `inventory.numbering.enabled` to `true` (copy the new `numbering` block
  into your published `config/inventory.php`). A published block without per-type formats uses `numbering.default`
  for every type, which gives long prefixes such as `PURCHASE_RECEIPT/2026/12/0001`; copy the per-type entries to
  get `GR/...`. Formats are per document type (`numbering.<type>`, fallback `numbering.default`); tokens are those of laravel-support's `Sequence` (`{YEAR}`, `{YY}`, `{MONTH}`, `{DAY}`,
  `{SEQ:n}`, plus `{TYPE}`). Counters are per organization and keyed by the expanded format, so `{MONTH}` resets
  the series every month.
- While enabled, postings of the same type, organization and period wait for each other on the counter row until
  commit. Leave it off if you number documents yourself.
- Passing `documentNo` stores that number unchanged (with or without numbering enabled); it must be unique per
  organization. An auto number already taken this way is skipped.
- Already numbering documents in the same format? Continue the series with `Sequence::seed($format, $lastValue,
  (string) $organizationId, $date)` (once per organization and period, outside a transaction) before enabling.

## From 4.3 to 4.4

Minor release, no API, config, migration or event change.

- Requires PHP ^8.3 and Laravel 12 or 13. Composer keeps PHP 8.2 hosts on 4.3.x.
- New dependency `elgibor-solution/laravel-support` ^1.1 (installed automatically). It conflicts with
  `dedoc/scramble <0.13`: apps still on Scramble 0.12 stay on 4.3.x until they upgrade Scramble.
- New command
  `php artisan inventory:install` (publishes `inventory-config`, keeps an existing file unless `--force`).
- `IMPLEMENTATION_TODO.md`, `docs/ECOSYSTEM_RELEASE.md`, `tools/release-preflight.php` and the
  `composer release:preflight` script were removed. Open work: [docs/ROADMAP.md](docs/ROADMAP.md) and the GitHub
  issues; the runbook content moved to [docs/INSTALLATION.md](docs/INSTALLATION.md) (sections 11-16).

## From 3.x to 4.0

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

## From 3.0 to 3.1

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
  ownership and level configuration (see README "Costing, locks, reorder and queries").
- New nullable `inv_stock_ledgers.costing_method` records the method that costed
  each movement; older rows stay NULL.
- New table `inv_kit_components` and `item_type = 'kit'` (see Bundle/Kit). The
  package now requires `ext-bcmath`.

## From 2.x to 3.0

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
