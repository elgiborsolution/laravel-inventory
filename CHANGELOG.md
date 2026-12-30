# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [4.6.0] - 2026-12-30

### Added
- Accounting bridge supports laravel-accounting 5.x besides 4.x: lookups honour 5.x column tenancy, mapping lines
  without an account resolve through their account role, and `inventory:accounting:validate` warns about lines of
  the configured services that resolve to no account. CI runs the real-package tests against 4.x and 5.x.
- With laravel-accounting 5.x the bridge can send `branch_id` (the document's branch organization) and, for
  single-item documents, `product_id`, so branch / product scoped account-role overrides apply. Opt-in via
  `inventory.accounting.role_context` (`INVENTORY_ACCOUNTING_SEND_BRANCH` / `INVENTORY_ACCOUNTING_SEND_PRODUCT`, off by
  default): they are inventory ids, so enable them only when accounting uses the same branch / product ids.
- In 5.x column tenancy, documents record the accounting tenant they were created under;
  `inventory:accounting:sync` posts each one as that tenant and the gateway refuses a cross-tenant post or reversal
  (reversing another tenant's document throws before any stock change). Documents
  created before this release have no recorded tenant and are skipped by sync (with an `accounting_error`) until
  posted under the right tenant, see docs/ACCOUNTING_BRIDGE.md.

## [4.5.0] - 2026-12-27

Minor release, opt-in feature. Upgrade notes: [UPGRADE.md](UPGRADE.md#from-44-to-45).

### Added
- Document numbers: new nullable column `inv_documents.document_no` (unique per `organization_id`) and the optional
  last parameter `DocumentData::$documentNo`. A caller-provided number is stored as given (non-blank, at most 128
  characters) and draws no counter.
- Auto-numbering with laravel-support's `Sequence`, off by default (`inventory.numbering.enabled`). When enabled, a
  document posted without a number gets one from `inventory.numbering.<type>` (defaults such as
  `GR/{YEAR}/{MONTH}/{SEQ:4}`, `TRF/...` for transfers, `REV/...` for reversals; other types fall back to
  `numbering.default`, `{TYPE}/{YEAR}/{MONTH}/{SEQ:4}`). The number is drawn inside the posting transaction, so a
  rolled-back posting releases it and the series stays gapless; each organization has its own series (tenant =
  `organization_id`) and the date comes from the document's `trxDate` (reversals: the reversal date). An auto
  number that a caller already used is skipped (up to 50 in a row) without leaving a gap.
- `document_no` is case-sensitive on every database (binary collation on MySQL/MariaDB). On PostgreSQL the
  migration builds its unique index concurrently, without blocking writes.
- Scope: documents created by `post()`, `transfer()` and `reverse()`, including documents the bundled modules post
  through `Inventory::post()`. Module records whose caller-supplied number is also their retry key (library holds,
  loans and fines, manufacturing orders, asset checkouts and similar) are not auto-numbered.

### Changed
- Requires `elgibor-solution/laravel-support` ^1.2 (its migration creates `elgibor_sequences`).
- The idempotency hash leaves out a null `documentNo`, so retries of documents posted by 4.4 still match.
- Posting locks its items by explicit id instead of a subquery, so MariaDB locks only those rows; CI also runs the
  full suite and the concurrency tests on MariaDB 11.4.

## [4.4.0] - 2026-12-26

Minor release, no API change. Upgrade notes: [UPGRADE.md](UPGRADE.md#from-43-to-44).

### Added
- `php artisan inventory:install [--force]`: publishes `inventory-config` (an existing file is kept unless
  `--force`) and prints the next steps. Built on `elgibor-solution/laravel-support` ^1.1 (new dependency).
- `UPGRADE.md` (the README "Upgrading" notes moved there), `docs/ROADMAP.md`, `.github/dependabot.yml`,
  `.github/CODEOWNERS` (no required review).

### Changed
- Requires PHP ^8.3 (Composer keeps PHP 8.2 hosts on 4.3.x); bundled module manifests too. CI runs PHP 8.3/8.4 x
  Laravel 12/13; the coding-standard job uses PHP 8.3.
- PHPStan level 3 -> 5 with a baseline of the existing findings; README headings and money lint in CI.
- README sections follow the shared skeleton (Installation, Configuration, Permissions, Events, Testing, Upgrading).

### Removed
- `IMPLEMENTATION_TODO.md`: every P0/acceptance/gate/blocker item was already checked; the 11 open P1 items are
  GitHub issues #30, #31, #32, #33, #34, #35, #36, #37, #38, #39, #40, the P2 and vertical-deferred items are in `docs/ROADMAP.md`.
- `tools/release-preflight.php`, the `composer release:preflight` script and its CI / distribution workflow steps
  (they only read that checklist).
- `docs/ECOSYSTEM_RELEASE.md`: its still-valid content (package ownership, APIs, troubleshooting, release
  evidence, security notes, internal service reference) moved to `docs/INSTALLATION.md` sections 11-16.
- The local Windows path in the `docs/INSTALLATION.md` path-repository example (now `../laravel-inventory`).

## [4.3.2] - 2026-12-26

### Added
- `AGENTS.md` (with `CLAUDE.md` pointing to it) and `llms.txt`: install, publish tags, facade API, config
  keys, events, money/quantity rules and the accounting and approval bridge contracts.

### Fixed
- Supplier/purchase returns with a refund above book cost could fail to post their journal with
  "Journal is not balanced" (off by 0.01): accounting rounds each line to its money scale, and the
  gain line was the unrounded difference. Refund and book cost are now rounded to
  `accounting.money.scale` (default 2) before the gain/loss is computed, so the gain/loss line absorbs
  the remainder. Affected documents stuck with `accounting_error` can be re-synced with
  `inventory:accounting:sync` after upgrading.
- Facade `@method` tags for `release`/`consume` now use the real parameter names (named arguments).

### Fixed (documentation)
- Removed stale release status. `docs/ECOSYSTEM_RELEASE.md` said "NOT release-ready" and the README called
  the package an unreleased baseline; Core has been released since 3.1.0 and `composer release:preflight`
  passes. `IMPLEMENTATION_TODO.md` is kept (it is the preflight input) with a corrected status header and
  without local Windows paths; the same paths were removed from `docs/architecture/GOVERNANCE.md`.
  `docs/RELEASE_NOTES.md` now points to this CHANGELOG for 3.1.0 and later.
- No config or publish-tag change. The package registers no routes, so no `permissions` config key
  is added; `inventory-config` already exists.

## [4.3.1] - 2026-12-26

### Fixed
- Migration `2026_12_25_000011_add_inventory_integrity_constraints` can be re-run after a partial
  failure. MySQL DDL is not transactional, so a run that stopped halfway left some unique indexes,
  foreign keys or CHECK constraints in place and the rerun failed on them. Each step now checks
  whether its index, foreign key, CHECK constraint (MySQL/PostgreSQL) or trigger (SQLite) already
  exists and only creates what is missing.

## [4.3.0] - 2026-12-26

### Added
- `transfer()` accepts every stock item. Batch-tracked lines name a batch (`batchId`) or several
  (meta `batches` `[{batch_id, qty}]`). Each batch moves with its own layers, is validated for issue
  (expiry, recall, certificates) and arrives as the same batch. Serial-tracked lines list meta
  `serial_ids` (or one `serialId`), one per unit; serial rows move. Moving and Weighted Average (period
  and batch basis) transfer at the exact issue value, and the destination receives exactly that amount.
  The source rack is the line storage location, the target rack is meta `target_storage_location_id`;
  racks may differ within one warehouse. Rack costing scope is supported. Reversal restores all of these
  exactly, including serial rows and batch layers.
- The destination gets one layer per issued source layer, so FIFO cost tiers are not blended.
- Serial stock counts: a count line for a serial-tracked item lists meta `serial_ids`. Missing serials
  are issued as count loss with the new serial status `lost`. Only a `lost` serial can be counted back
  in as found; sold, issued, reversed-away, unknown and elsewhere-in-stock serials are rejected. A rack
  count is refused while serials of the item have no rack in that warehouse. Kit count lines accept
  counted `serial_ids` for serial components. A migration marks existing `issued` serials whose last
  movement was a count loss `lost`.
- A transfer arriving at a warehouse with negative layers settles them as a receipt does. Previously
  it was refused.

### Changed
- Plain transfer lines and kit components share one path (`PostingEngine::transferSlice()`, which
  replaces `transferComponent()`). A transfer never books negative stock, even under
  `negative_stock.mode = allow`.

## [4.2.0] - 2026-12-26

### Added
- `transfer()` and `reverse()` work with the Accounting and Approval bridges. Approval pauses them
  only when a workflow is configured for `warehouse_transfer` or `reversal`. If approval-flow is installed
  but has no workflow for the type, they post directly. On approval `ResumeApprovedDocument` posts them.
- Transfer journals: map warehouses with `inventory.accounting.warehouse_inventory_accounts`. A transfer
  between different accounts posts one balanced journal: debit destination, credit source, exact
  transferred value. Service `service_code_map.warehouse_transfer` (default `STOCK_TRANSFER`), roles
  `inventory_debit`/`inventory_credit` in `document_mapping_keys.warehouse_transfer` (dynamic keys). Within
  one account the transfer is recorded as synced with no journal.
- Reversal journals: a reversal posts the reversal of the original journal through
  `JournalService::reverse()`. It uses the same post-commit and `inventory:accounting:sync` retry path.
  The optional `Contracts\FindsReversalJournal` gateway interface (implemented by the laravel-accounting
  gateway) makes the retry idempotent. An original whose journal is pending or failed must be synced
  before it can be reversed.
- Transfer mapping keys must be dynamic (`is_dynamic`). Otherwise laravel-accounting ignores the
  per-warehouse account. The in-transaction validation and `inventory:accounting:validate` reject
  non-dynamic keys. At posting time, the optional `Contracts\InspectsMappingKeys` gateway check
  refuses a new journal whose two legs would book one account and records the error. A re-sync of
  an already journaled transfer returns the existing journal.
- A reversal reverses the whole original journal, including AP and tax lines. `tenantIdentity` is not
  passed to `JournalService::reverse()`: hosts must resolve the tenant before calling `reverse()`.
- A config published before 4.2.0 gets the new nested defaults
  (`service_code_map.warehouse_transfer` = `STOCK_TRANSFER`, `warehouse_inventory_accounts` = `[]`).
  `mergeConfigFrom()` only merges top-level keys. A value the host sets, even `null`, still wins.
- A rejected reversal is always cancelled (terminal). A cancelled reversal releases the original
  (`reversal_of_id` and its idempotency key move to `_cancelled_reversal` meta), so the original can be
  reversed again by a new request. Only one pending or posted reversal per document is allowed, enforced
  by the unique `reversal_of_id` index and the original's row lock.

### Fixed
- Receiving a serial that is already in stock is rejected. It used to move the serial silently.
  Transfers and reversals still move serials.

## [4.1.0] - 2026-12-27

### Added
- Kit lines in `transfer()`: each component moves with its own costing method (FIFO, FEFO, Moving or
  Weighted Average). Component qty is kit qty × qty per kit, rounded once, and the destination receives
  exactly the value issued at the source. The kit line gets no ledger rows. Component reservations and
  locks apply as for a plain transfer, and `reverse()` reverses the component lines.
- Kit lines in stock counts: each component gets its own variance. The kit line meta `mode` is required:
  `replace` counts components at counted kits × qty per kit. `add_to_loose` adds each component's counted
  `loose_qty`, which is required for every component. A component counted both directly and through a kit,
  or by two kits, is rejected as ambiguous.
- Kit transfer components can carry `source_storage_location_id`/`target_storage_location_id`, which are
  validated against their warehouses.
- Batch/serial-tracked kit components: pass `meta: ['components' => [['item_id' => …, 'batch_id' => …] or
  ['item_id' => …, 'serial_ids' => […]]]]` on the kit line for issue, receipt, transfer and count. If a
  required entry is missing, the posting is rejected. A serial component gets one line per serial. Serial
  components cannot be counted through a kit. The idempotency hash canonicalises this meta: ids as strings,
  `serial_ids` sorted, components ordered by item.

### Fixed
- Serial records now move with the stock. Postings (receipt, issue/sale, transfer including kits) update
  the `inv_serials` row inside the transaction, with the row locked in id order: a receipt sets `in_stock`
  at the line's warehouse/location, and an issue requires `in_stock` there and sets `issued`. `reverse()`
  restores the previous state. Before, a serial could be issued twice, and after a transfer it could not
  be issued at its new warehouse. Hosts that set serial status themselves should drop those writes.

## [4.0.1] - 2026-12-26

### Added
- `LineData` optional named parameter `totalCost` (inbound lines only, non-negative decimal): the ledger
  amount and cost layer take exactly that total; `unit_cost` is the derived 6-decimal display value. Part
  of the idempotency hash (canonical 6-decimal string); hashes of lines without it are unchanged.
- Migration indexing `inv_stock_ledgers.cost_layer_id` on PostgreSQL/SQLite (MySQL already has the
  foreign-key index). Run `php artisan migrate`.

### Fixed
- Production Order and Recipe batch receipts book the exact consumption cost (3 units from 100.000000
  were booked as 99.999999).
- Kit receipt component shares sum exactly to the parent line total.
- A FIFO issue that empties a cost layer takes the layer's remaining value, so consuming a whole layer
  returns exactly what it was received at. FIFO slices never book a negative amount (sub-micro unit costs,
  or layers skewed by earlier average costing).
- Warehouse transfers carry the exact value consumed at the source to the destination, so the network
  value is conserved.
- Batch-basis Weighted Average left a batch at quantity 0 with a non-zero value when its layers had
  different costs. Issues are still priced at the average of the open layers being consumed (exact receipt
  cost); the issue that empties the batch or pool now takes its whole remaining value, so quantity 0 means
  value 0 and no value goes negative.

## [4.0.0] - 2026-12-25

### Upgrading from 3.x
- Amounts and quantities are 6-decimal numeric strings (e.g. `"8.000000"`), no longer floats:
  availability, valuation, movements, Stock Card rows, `CostingResult`, `AccountingPostingData::$totalCost`,
  `Item::toBaseQty()`/`baseUnitsPer()`, `Reservation::$remaining_qty`, and the bundled modules' DTOs,
  reports and decimal model attributes. Compare them with `Decimal::cmp()` or `bccomp()`, not `===`
  or float casts; JSON output carries strings.
- Inputs accept `int|float|string`; pass strings for exact values. NaN, INF, scientific notation and
  non-numbers are rejected.
- Decimal model attributes are 6-decimal strings on every driver (`DecimalCast`), SQLite included.
- Custom `CostingDriver` implementations must take `string` (numeric-string) parameters instead of `float`.
- Idempotency hashes are computed from canonical 6-decimal strings (`5` = `5.0` = `'5.000000'`); hashes of
  3.x postings change, so finish in-flight retries before upgrading.
- Bundled modules require Core `^4.0`; `dev-main` is `4.x-dev`.
- Details in README "Upgrading → 4.0".

### Changed
- Quantity and money math uses bcmath on 6-decimal strings (half-up rounding, 12-decimal
  intermediate division) instead of float, via the new `ESolution\Inventory\Support\Decimal`,
  in Core and in every bundled module (Project, Retail, WMS, Manufacturing, Food, Asset, Library).
- Amounts handed to laravel-accounting are decimal strings.

### Fixed
- Values above ~1e8 with decimals lost digits when persisted (PHP casts floats to 14 significant digits),
  e.g. `3 × 123456789.123457` was stored as `370370367.37038`. Also affected Production Order /
  RecipeBatch costs, consignment reference values and WMS LPN contents.
- Availability comparisons misfired on float residue: after receiving 0.3 and issuing 0.1 twice,
  reserving the remaining 0.1 was refused (`0.09999999999999998 < 0.1`).
- An issue that empties a FIFO pool takes the remaining value, so a pool at quantity 0 is worth exactly 0
  (blended bonus receipts could leave `-0.000001`); bonus quantity split across layers no longer drifts.
- Reversals re-post the original ledger amounts exactly.
- Kit components with an inverse UOM factor are multiplied by the kit quantity before rounding
  (factor 1/3, 3 kits issue 1.000000, not 0.999999).

## [3.1.1] - 2026-12-25

### Fixed
- Bundled vertical modules (`packages/*`) now require Core `^3.0`; they still declared `^2.0`, contradicting Core 3.x.
- `tools/distribute.py` accepts any major release tag and checks modules against that major; it rejected every 3.x tag, so the Composer catalog could not be published.
- `dev-main` branch alias is `3.x-dev`; installation guide says 3.x.

## [3.1.0] - 2026-12-25

Release-gate pass for the Core scope (Phases 0–4). Every checked item in
`IMPLEMENTATION_TODO.md` now cites its code and test; vertical phases are deferred
to the vertical packages (`- [~]`). Product decisions of 2026-12-25 are recorded
in the checklist (see "Decisions"); `composer release:preflight` is clear.

### Added
- Weighted Average posting: `inventory.costing.weighted_average.basis` = `period`
  (inventory calendar period, else calendar month) or `batch` (open cost layers).
- Costing-method precedence: `costing` policy override for item+location, item,
  location, then `inv_items.costing_method`, then the config default.
- Stock locks and freezes are enforced at warehouse/rack scope:
  `Inventory::lock()`, `freeze()`, `unlock()`; migration adds `inv_stock_locks.mode`.
- Deduplicated reorder notifications: `inv_reorder_rules`, `inv_reorder_notifications`,
  `inventory:reorder:check`, `Events\ReorderPointReached` (after commit).
- `ItemRepository`, append-only `LedgerRepository`, `ReservationRepository` contracts;
  `Inventory::movements()` and `Inventory::valuation()` scoped queries.
- Category `policies.tracking` defaults for item tracking.
- Database constraints: batch/serial ownership composite foreign keys, reservation
  totals CHECK, `scope_type` CHECK (`warehouse`/`rack`); triggers on SQLite.
- Bundle/Kit (FR-07): `item_type = 'kit'` with `inv_kit_components`;
  `Inventory::defineKit()`, `kitAvailability()`, `reserveKit()`; kit issues expand
  into component movements in the same transaction (each component's own costing,
  kit cost = sum, no kit ledger/Stock Card rows) and reverse by component; kit
  receipts are rejected unless `inventory.kits.explode_on_receipt` is enabled
  (cost split by `cost_share`, default equal per component line). A kit bill
  cannot change while component reservations are open.
  Requires `ext-bcmath`.
- Tests: full suite on MySQL 8.4 and PostgreSQL 16 in CI, real
  `elgibor-solution/laravel-accounting` and `e-solution/laravel-approval-flow`
  fixtures ("Optional packages" job), parallel approval submit/callback,
  reservation, and lock races.

### Fixed
- Items configured for `weighted_average` were silently costed as FIFO.
- Stock locks only reduced reported availability and never blocked a movement.
- Certificates could reference anything; they now require an existing Batch or Serial.
- Organization/storage nodes are validated against enabled levels and parent order.
- MySQL rollback of the unique reversal index migration failed (error 1553).
- Reversal now also supports rack scope, average costing and batch/serial lines;
  an average-costed document is reversible only while it is the last movement in
  its cost pool (otherwise rejected; correct with an adjustment). The check uses
  the method recorded on the ledger row (new `inv_stock_ledgers.costing_method`),
  so changing an item's method later cannot bypass it.
- Location (rack) costing overrides under warehouse costing scope mixed methods in
  one pool; they now require `costing.scope = rack` and are rejected otherwise.
- Weighted Average period basis counted reversals and reversed receipts as receipts.
- Multi-warehouse postings, transfers and reversals take warehouse locks in id order
  so they cannot deadlock with a freeze or lock.

### Changed
- Unknown costing methods are rejected instead of falling back to FIFO.
- See README "Upgrading 3.1" before migrating: new constraints fail on existing
  invalid rows.

### Decisions (approved by product owner 2026-12-25)
- Accounting: keep the post-commit journal with recorded failure and idempotent
  retry (`inventory:accounting:sync`); AC-20 and the posting order are reworded.
- BLOCK-01: approval rejection returns every type to Draft by default; override per
  type with `inventory.approval.rejection_status_map` (draft or cancelled).
- BLOCK-05: transfer destination is a warehouse only; link documents via
  `source_type`/`source_id`.
- BLOCK-07: Bundle/Kit built in this release (see Added).

## [3.0.0] - 2026-12-25

### Fixed
- Line quantities and unit costs in a non-base UOM are converted to the item's
  base UOM via `inv_uom_conversions`; lines without a conversion path are rejected.
- Fulfilment issues (`inventory.policies.reservation.protect_on`) no longer consume
  quantity reserved for other source documents; counts and adjustments are unaffected.
- Reservation links compare base-unit quantities; converted quantities are rounded to 6 dp.
- Accounting journals are posted after the inventory transaction commits, so
  deadlock retries/rollbacks cannot leave orphan or duplicate journals; posting
  is idempotent per `(source_type, source_id)`, serialized by a lock on the
  inventory document row with a re-check under the lock.
- `source_id` is sent to accounting as a string; the journal lookup honours
  `accounting.table_prefix`.
- Balance and Stock Card totals are aggregated in SQL instead of loading every
  ledger row under the item lock.
- `inventory:accounting:validate` queried a non-existent `service_code` column on
  service accounts; it now joins services by `service_id` and honours `accounting.table_prefix`.
- Negative-stock cost layers use the document `trx_date` (FIFO order for
  backdated documents).

### Added
- Inventory `Document` is auto-registered in `approval-flow.approvable_types`
  (tenant column `organization_id`) when approval-flow is installed (opt out: `inventory.approval.register_approvable_types`).
- `Inventory::syncAccounting($documentId)` and `inventory:accounting:sync` to retry
  failed post-commit journals; migration adding `accounting_journal_id`,
  `accounting_synced_at`, `accounting_error` to `inv_documents`;
  `Events\AccountingSyncFailed` (failures are recorded, not thrown).
- Batch/serial-tracked lines must use the item's base UOM.
- `Contracts\ValidatesAccountingPosting` (optional, in-transaction validation).
- Inbound journals without caller credit lines are rejected before posting.
- Real multi-process concurrency tests (FIFO, reservation, negative stock,
  Stock Card, approval resume) and a MySQL/PostgreSQL CI job; the test harness
  supports `INVENTORY_TEST_DRIVER=pgsql`.

### Removed
- Laravel 11 support (all 11.x releases carry security advisories); requires
  Laravel 12 or 13 and PHP ^8.2.

### Changed (breaking)
- See README "Upgrading": UOM conversion, reservation-aware issues, and
  post-commit accounting semantics.
