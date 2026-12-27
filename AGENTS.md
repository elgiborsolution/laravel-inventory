# elgibor-solution/laravel-inventory

Inventory core for Laravel: scoped stock, append-only ledger, FIFO / moving / weighted-average costing,
batch and serial tracking, reservations, transfers, reversals and Stock Cards, with nine bundled
vertical modules and optional accounting and approval bridges.

## Install

```bash
composer require elgibor-solution/laravel-inventory    # PHP ^8.3, ext-bcmath, Laravel ^12|^13
php artisan inventory:install                          # publishes config/inventory.php (--force overwrites)
php artisan migrate
php artisan inventory:validate-config
```

- Core migrations are **auto-loaded** (`loadMigrationsFrom`); `inventory-migrations` publishing is optional
  (do not publish and also keep the auto-loaded copies under new names).
- Publish tags: `inventory-config` (also `inventory-core-config`, same file), `inventory-migrations`,
  `inventory-<module>-config` for `asset`, `automotive`, `food`, `healthcare`, `library`, `manufacturing`,
  `project`, `retail`, `wms`. A module is active when `config/inventory-<module>.php` exists; then its provider
  and migrations load. Run `php artisan config:clear` before publishing a module config.
- No env keys. Accounting needs `inventory.accounting.enabled = true` plus `elgibor-solution/laravel-accounting`;
  approval activates when `e-solution/laravel-approval-flow` is installed.

## Public API

Facade `ESolution\Inventory\Facades\Inventory` -> `Services\InventoryManager` (alias `inventory.manager`):

| Method | Purpose |
|---|---|
| `post(DocumentData $data): Document` | Post a stock document (receipt, issue, adjustment, count, ...) |
| `transfer(TransferData $data): Document` | Warehouse/rack transfer at exact issue value |
| `reverse(ReversalRequest $request): Document` | Exact-cost reversal of a posted document (once) |
| `resumeApproved(int $documentId): Document` | Post an approved document (exactly once) |
| `syncAccounting(int $documentId): ?string` | (Re)post the document's journal; returns journal id |
| `reserve(int $itemId, int\|float\|string $qty, int $warehouseId, string $sourceType, string $sourceId): Reservation` | Reserve stock |
| `release(int $id, int\|float\|string\|null $qty = null): Reservation` | Release a reservation (all when `$qty` is null) |
| `consume(int $id, int\|float\|string $qty, string $key, ?int $lineId = null): Reservation` | Consume a reservation; `$key` is the idempotency key |
| `availability(int $itemId, int $warehouseId): StockAvailability` | On hand, reserved, locked, available |
| `stockCard(int $itemId, int $warehouseId, ?int $storageLocationId = null): array` | Stock Card balances |
| `movements(int $itemId, string $scopeType, int $scopeId, ?string $fromDate = null, ?string $toDate = null): array` | Ledger movements |
| `valuation(string $scopeType, int $scopeId, ?int $itemId = null): array` | Stock valuation |
| `lock(int $itemId, string $scopeType, int $scopeId, int\|float\|string $qty, ?string $reason = null, ?\DateTimeInterface $expiresAt = null): StockLock` | Quantity lock |
| `freeze(?int $itemId, string $scopeType, int $scopeId, ?string $reason = null, ?\DateTimeInterface $expiresAt = null): StockLock` | Freeze a scope (all items when `$itemId` is null) |
| `unlock(int $lockId): StockLock` | Remove a lock or freeze |
| `defineKit(int $kitItemId, array $components): void` | Define kit components |
| `reserveKit(int $kitItemId, int\|float\|string $kitQty, int $warehouseId, string $sourceType, string $sourceId): array` | Reserve kit components |
| `kitAvailability(int $kitItemId, int $warehouseId): int` | Kits buildable from stock |

Use these parameter names for named arguments (the facade `@method` tags match them).

DTOs (`DTO\`), constructor parameters in order (`?` = nullable with default):
- `DocumentData(string $type, int $organizationId, string $trxDate, array $lines, ?string $externalId, string $sourceType = 'inventory', ?string $sourceId, ?string $partyType, ?string $partyId, array $meta = [], array $additionalJournalLines = [], ?string $accountingServiceCode, mixed $tenantIdentity = null, string $approvalAction = 'create', array $approvalData = [], array $approvalMetadata = [], array $reservationConsumptions = [], ?string $documentNo = null)`
- `LineData(int $itemId, int $uomId, int $warehouseId, int|float|string $qty, ?int $storageLocationId, int|float|string $qtyBonus = 0.0, int|float|string|null $unitCost, ?int $batchId, ?int $serialId, array $meta = [], int|float|string|null $transactionPrice, int|float|string $discountPerUnit = 0.0, int|float|string|null $totalCost)`
- `TransferData(int $organizationId, int $targetWarehouseId, string $trxDate, string $externalId, array $lines, string $sourceType = 'inventory', ?string $sourceId)`
- `ReversalRequest(int $documentId, string $reason, ?string $externalId)` Models in `Models\` (tables `inv_*`).

Contracts (`Contracts\`) for host extension through the container: `CostingDriver`, `MovementPolicy`,
`MovementPolicyRegistry`, `DocumentTypeRegistry`, `AccountingBridge`, `AccountingJournalGateway`,
`ApprovalBridge`, `ApprovalWorkflowGateway`, `ItemRepository`, `LedgerRepository`, `ReservationRepository`.
Full method list: `docs/SOURCE_REFERENCE.md` (generated).

Commands: `inventory:validate-config`, `inventory:modules`, `inventory:accounting:validate`,
`inventory:accounting:sync [--list]`, `inventory:approval:validate`, `inventory:reorder:check`.

Routes: none. The package registers no HTTP routes.

## Config (`config/inventory.php`)

- `organization.levels`, `storage.levels`: enabled organization and storage depth.
- `costing`: `default_method` (`fifo`), `scope` (`warehouse`/`rack`), `weighted_average.basis`. `negative_stock_cost` is present but **not read by any code** (reserved; changing it has no effect).
- `inventory_model.default`: movement model (`standard`).
- `kits.explode_on_receipt`: explode kit receipts into components.
- `idempotency.mode`: `return_existing` for retried `post()`.
- `policies`: `posting`, `negative_stock` (`block`/`allow`, `applies_to`), `certificate`, `reservation` protection.
- `accounting`: `enabled`, `connection`, `tenant_payload_key`, `document_mapping_keys`, `service_code_map`,
  `warehouse_inventory_accounts`.
- `approval`: `register_approvable_types`, `rejection_status_map` (`draft` or `cancelled` per type).
- `numbering`: `enabled` (default `false`), `default` format, one format per document type (`purchase_receipt`,
  `warehouse_transfer`, `reversal`, ...). Tokens are laravel-support `Sequence` tokens plus `{TYPE}`.
- `events.after_commit`: present but **not read by any code**. Events always dispatch after the outer transaction commits; setting it to `false` has no effect.

## Permissions

None. No routes, gates or ability checks exist in this package. Host apps that expose inventory endpoints
authorize them with their own `Inventory.<Resource>.<Action>` permissions.

## Events

| Event | When | Payload |
|---|---|---|
| `Events\DocumentPosted` | Once per document reaching `posted` (post, approved resume, transfer, reversal), after the outer transaction commits; never for rolled-back or approval-paused documents | `document` |
| `Events\AccountingSyncFailed` | After commit, when the journal call failed; stock stays posted, retry with `inventory:accounting:sync` | `document`, `exception` |
| `Events\ReorderPointReached` | After commit, once per newly opened reorder notification | `notification` |

Delivery is in-process; a listener that fails after commit is not retried. No webhooks.
Approval callbacks arrive as writes to `inv_documents.approval_status` (by approval-flow); the
`DocumentApprovalObserver` locks the row, so a repeated callback is a no-op.

## Testing in apps

No fake shipped in `src/`. Bind your own test doubles for `Contracts\AccountingJournalGateway` and
`Contracts\ApprovalWorkflowGateway` (see `tests/Fakes/FakeAccountingJournalGateway.php` and
`FakeApprovalWorkflowGateway.php` in this repo for the shape), or leave the optional packages absent so the
Null bridges post without external calls. Run the real migrations (SQLite works) and call the facade.

## Invariants (do not break)

- Quantities and money are bcmath numeric strings via `Support\Decimal` (scale 6, matching `decimal(24,6)`;
  intermediate scale 12; rounded half away from zero). Never float. `Decimal::of()` rejects NaN, INF and
  scientific notation. Costing drivers take and return numeric strings (since 4.0).
- Posted ledger rows are append-only (model guards); corrections only through `reverse()`, one pending or
  posted reversal per document.
- Every state change runs in a DB transaction with row locks plus DB constraints; failure leaves no partial effect.
- Idempotency: `post()` per `(organization_id, source_type, external_id)` (different payload rejected);
  `transfer()`/`reverse()` per external id; `consume()` per `(reservation, key)`; `resumeApproved()` and
  `syncAccounting()` exactly once. `reserve()`, `lock()`, `freeze()`, partial `release()` are **not** idempotent.
- Core writes only `inv_*` tables; verticals depend on Core only, never on each other (architecture tests).
- **Accounting bridge** (`Bridges\ExternalAccountingBridge` + `LaravelAccountingJournalGateway`): after commit
  the bridge calls laravel-accounting `JournalService::journalByMapping(['service_code', 'trx_date',
  'source_type' => Document morph class, 'source_id' => document id, 'items' => [{mapping_key, amount,
  account_id?}]])`. Amounts are 6-decimal strings; laravel-accounting rounds each to its `money.scale` (2).
  Before posting it looks up an existing non-reversal journal by `source_type`+`source_id` and locks the
  document row, so it is idempotent without an accounting-side unique index. Reversals call
  `JournalService::reverse($journalId, $reason)` and find the reversing journal by `reversal_of_id`. An
  original whose journal is pending or failed must be synced before it can be reversed. Transfer mapping keys
  must be dynamic (`is_dynamic`). Failures are stored in `inv_documents.accounting_error` and fire `AccountingSyncFailed`.
- **Approval bridge** (`ExternalApprovalBridge` + `LaravelApprovalWorkflowGateway`): calls approval-flow
  `WorkflowEngine::checkApprovalRequired(module: document_type, action, data, detailData, tenantId)`; when
  `required` it needs `workflow_id` and `rule_id`, then `submit(...)` with `approvableType` = Document morph class.
  Core owns `status`; approval-flow owns `approval_status`. Approved -> resume posting once; rejected -> mapped
  `draft`/`cancelled` (reversals always `cancelled`).
- Both bridges absent or disabled must not change stock-posting results (Null bridges).
- Released migrations are immutable: new migration for schema changes, with rerun-safe guards (no
  `Schema::hasForeignKey`, it is missing on older Laravel 12).
- **Numbering** (`Services\DocumentNumbering`): a caller `documentNo` is stored verbatim and draws no counter. Otherwise,
  when `numbering.enabled`, the number comes from `Sequence::next($format, (string) organization_id, trxDate)` inside
  the posting transaction, after the locking reads and before `Document::create`, so a rollback releases it. Never
  draw it outside the transaction, use `nextWithGaps`, or omit the tenant (queued jobs would share the `''`
  counter). Inserts go through `DocumentNumbering::create()`: an auto number a caller already took
  (`inv_document_number_unique`) rolls back a savepoint and draws the next one, at most 50 times. `document_no` is
  case-sensitive (binary collation on MySQL/MariaDB). Lock rows by explicit ids, not `whereIn(subquery)` +
  `lockForUpdate()` (MariaDB then locks the whole table). A null `documentNo` is excluded from the idempotency hash (4.4 hashes stay valid). Module records with
  caller-supplied numbers (library, manufacturing, asset, ...) are not auto-numbered: their number is the retry key.
- Depends on `elgibor-solution/laravel-support` ^1.2 (`InstallsPackage` for `inventory:install`, `Sequence` for
  numbering); no routes,
  no envelope, no tenancy resolver: the tenant is the caller-supplied `DocumentData::$tenantIdentity`.

## Working on this repo

- `composer test` (Pest + Testbench), `composer analyse` (Larastan), `composer format:check` (php-cs-fixer),
  `composer docs:check` (regenerate with `php tools/reference.php > docs/SOURCE_REFERENCE.md` after changing
  public `src/` signatures or migrations), `composer check` (all four),
  `composer validate --strict`, `composer audit`, `vendor/bin/esol-lint readme README.md`,
  `vendor/bin/esol-lint money src packages`. PHPStan is level 5 with `phpstan-baseline.neon` (regenerate last;
  fix new findings instead of baselining).
- Tests: `tests/Feature`, `tests/Unit`, `tests/Architecture`, one `tests/<Module>Feature` per module; fakes in `tests/Fakes`.
- CI: PHP 8.3/8.4 x Laravel 12/13 (README and money lint in the 8.4/13 cell); full suite and concurrency on MySQL 8.4 and PostgreSQL 16;
  real accounting + approval packages job; coding standard; distribution tooling (Python).
- CHANGELOG.md (Keep a Changelog); SemVer, tags without prefix (`4.3.1`). Breaking change -> major, with a
  section in `UPGRADE.md`. Open work: GitHub issues (P1) and `docs/ROADMAP.md`.
