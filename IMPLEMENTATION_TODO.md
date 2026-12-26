# Inventory Ecosystem — Master Implementation Checklist

> Status: Core released (3.1.0 onward; current release in CHANGELOG.md). Every P0, acceptance-criterion,
> gate and blocker entry in scope is checked, so `composer release:preflight` passes. Remaining `- [ ]`
> items are P1/P2 follow-up work, not release blockers.  
> Purpose: release register read by `tools/release-preflight.php`; keep the checkbox format.  
> Composer package: `elgibor-solution/laravel-inventory`  
> PHP namespace: `ESolution\Inventory`  
> Requirement IDs (PRD/TSD/AC) refer to the original product and technical specifications, which are kept
> outside this repository.

## How to Use This Checklist

- A task is complete only when its implementation, automated tests, and referenced acceptance criteria pass.
- Priority: **P0** blocks dependent work/release, **P1** is required before GA, **P2** may follow after the owning phase's MVP.
- Dependencies are written as `Depends on: Phase N` or a specific task/gate.
- Requirement references use their original IDs. Read the referenced PRD/TSD before implementation; this checklist does not replace them.
- Do not mark an AC complete from manual inspection alone. Each AC requires an automated test named after the AC, for example `test_ac_04_posted_ledger_is_immutable`.
- A phase is complete only after its **Exit Gate** is checked.
- Legacy code is reference material only. Do not preserve a legacy behavior that conflicts with PRD/TSD.
- `- [~]` marks an item deferred out of this release's scope, with a one-line reason. Vertical phases (5–13) and cross-vertical items are deferred to the vertical packages; see "Deferred to vertical packages (not part of Core release)". `tools/release-preflight.php` only blocks on `- [ ]`.
- A checked item ends with `*(evidence: implementing code, tests/…::"test name")*`.

## Definition of Done

- [x] **P0** Code follows one-way dependency rules: vertical → Core; no vertical imports another vertical. *(evidence: packages/*/composer.json require Core only; tests/Architecture/DependencyBoundariesTest::"keeps the <Vertical> package dependent on Core only…", tests/Architecture/Phase14CatalogTest::"Phase14 complete catalog has independent dependencies unique tables and migration names")*
- [x] **P0** Core contains no vertical namespace imports and no Core FK points into a vertical table. *(evidence: tests/Architecture/DependencyBoundariesTest::"prevents Core from importing vertical namespaces", ::"prevents Core migrations from owning or referencing vertical or external tables", ::"keeps Core writes inside its own inv_ tables (external tables are read-only lookups)")*
- [x] **P0** Posted ledger entries are append-only; correction is implemented only through reversal. *(evidence: src/Models/StockLedger.php (save/delete guards), src/Contracts/LedgerRepository.php (append only), src/Services/TransferReversalService.php::reverse; tests/Feature/Phase1ConstraintTest::"exposes no model path for updating or deleting posted ledger entries", tests/Feature/Phase1AcceptanceCriteriaTest::"AC-04 posted ledger entries reject mutation", ::"AC-04 correction is represented by a linked reversal document")*
- [x] **P0** Every state-changing public operation is transactional, validates its domain invariants, and has retry/idempotency behavior documented and tested. *(evidence: README.md "Retry and idempotency" (per-operation contract); tests/Feature/PostingEngineTest::"it returns the existing document for an identical idempotent retry…", tests/Feature/Phase1AcceptanceCriteriaTest::"AC-05 document creation is idempotent and rejects payload conflict", tests/Feature/TransferReversalTest::"it reverses a transfer exactly and prevents a second reversal", tests/Feature/PostingEngineTest::"it resumes an approved document exactly once when delivery is repeated", tests/Feature/Phase4SalesPurchasingIntegrationTest::"fulfillment retry returns the same document without duplicate consumption", ::"reserve is not idempotent and full release is safe to retry, as documented", tests/Feature/Phase2AccountingBridgeTest::"journal posting is idempotent per source document", tests/Feature/Phase1AcceptanceCriteriaTest::"AC-14 …" / "AC-16 quantity locks …" (unlock and reorder check idempotent))*
- [x] **P0** Concurrency-sensitive paths use database constraints and row locks; application-level `exists()` checks are not the sole guard. *(evidence: item/document/reservation/warehouse row locks in src/Services/{PostingEngine,ReservationService,StockLockService,TransferReversalService}.php plus unique/CHECK/composite-FK constraints in database/migrations/*000004*, *000006*, *000007*, *000010*, *000011*; tests/Feature/Phase1ConcurrencyTest (7 multi-process races), tests/Feature/TransferConcurrencyTest, tests/Feature/Phase3ApprovalConcurrencyTest, tests/Feature/Phase4SalesPurchasingIntegrationTest::"parallel reservation availability enforcement", tests/Feature/Phase1ConstraintTest, run on MySQL/PostgreSQL CI job "Full suite + concurrency")*
- [x] **P0** Every PRD acceptance criterion in scope has an automated test and traceable test name. *(evidence: every in-scope AC has a test whose name starts with its ID: tests/Feature/Phase1AcceptanceCriteriaTest (AC-01–AC-23), tests/Feature/Phase2AccountingBridgeTest (AC2-01–AC2-09), tests/Feature/Phase3ApprovalBridgeTest (AC3-01–AC3-11), tests/Feature/Phase4SalesPurchasingIntegrationTest (AC4-01–AC4-07))*
- [x] **P1** Events use after-commit semantics; listeners never observe transactions that may roll back. *(evidence: src/Events/DocumentPosted.php::dispatchAfterCommit, src/Services/ReorderService.php; tests/Feature/DocumentPostedCommitTest (both), tests/Feature/Phase1AcceptanceCriteriaTest::"AC-22 domain events emit at documented lifecycle points")*
- [x] **P1** Package passes Pest/Testbench, Larastan, coding-standard, migration, install, and compatibility CI jobs. *(evidence: .github/workflows/ci.yml jobs: PHP 8.2/L12 + 8.3/L13 test (validate, audit, pest, docs:check, phpstan), Full suite + concurrency (MySQL, PostgreSQL), Optional packages (real accounting/approval), Coding standard, Distribution tooling)*
- [x] **P1** Public contracts, config keys, commands, events, migrations, and upgrade notes are documented. *(evidence: README.md ("Costing, locks, reorder and queries", "Events", "Retry and idempotency", "Upgrading 3.1"), docs/SOURCE_REFERENCE.md (generated; `composer docs:check`), CHANGELOG.md)*
- [x] **P1** Both optional bridges can be disabled or absent without changing stock-posting correctness. *(evidence: tests/Feature/Phase1AcceptanceCriteriaTest::"AC-18 …", ::"AC-19 …", tests/Feature/Phase2AccountingBridgeTest::"AC2-01 …" (both), tests/Feature/Phase3ApprovalBridgeTest::"AC3-01 …", tests/Feature/Phase14EcosystemTest (Null bridges asserted for Core and each module))*

---

## Phase 0 — Governance, Legacy Audit, and Greenfield Baseline

**References:** PRD-0, TSD-0, developer guide.  
**Depends on:** none.

### Design

- [x] **P0** Record PRD-0/TSD-0 as governance authority and define a change process for contradictions.
- [x] **P0** Freeze the target identity as Composer `elgibor-solution/laravel-inventory` and namespace `ESolution\Inventory` while translating placeholder `vendor` namespaces consistently.
- [x] **P0** Produce a legacy disposition map: retain conceptually, replace, or remove each current model, action, driver, service, config key, and migration.
- [x] **P0** Confirm fresh baseline v1 migrations; explicitly exclude migration of existing legacy production data.
- [x] **P0** Define package boundaries for Core, bridges, and nine independently installable vertical packages.
- [x] **P0** Define table-prefix ownership: `inv_*` for Core and a unique prefix for each vertical; external accounting/approval tables remain externally owned.
- [x] **P1** Define semantic versioning, external dependency re-audit triggers, supported Laravel/PHP/database matrix, and release branches.

### Legacy Removal/Replacement

> Decommission tasks are executed atomically in their owning Core/bridge phase.
> Removing legacy classes or migrations before replacements exist would leave the
> package unusable, so these tasks do not block the Phase 0 repository-foundation gate.

- [x] **P0** Remove the internal `JournalPoster`/`JournalManager` design from the target architecture; replace it with optional Accounting/Null bridges. *(evidence: no JournalPoster/JournalManager in src/; src/Bridges/{NullAccountingBridge,ExternalAccountingBridge}.php bound conditionally in src/InventoryServiceProvider.php; tests/Feature/Phase2AccountingBridgeTest::"AC2-09 Core owns no internal journal engine or schema", ::"AC2-01 disabled accounting uses Null Bridge and makes no external call")*
- [x] **P0** Replace the legacy combined `AverageDriver` with distinct Weighted Average and Moving Average drivers. *(evidence: src/Drivers/Costing/{WeightedAverageDriver,MovingAverageDriver}.php, no AverageDriver; tests/Unit/CostingDriversTest::"it keeps weighted average and moving average as separate drivers", tests/Feature/Phase1AcceptanceCriteriaTest::"AC-01 Weighted Average posts through the Posting Engine with the period basis", ::"AC-01 Moving Average posts through the Posting Engine")*
- [x] **P0** Replace legacy document/action orchestration with `PostingEngine`, registered Document Types, workflow transitions, and policy gates.
- [x] **P0** Replace the two legacy migrations with fresh Core baseline migrations matching TSD-0/TSD-1.
- [x] **P1** Preserve only verified reusable algorithms from legacy code; rewrite tests against the new contracts rather than legacy implementation details.

### CI and Repository Baseline

- [x] **P0** Add Pest, Orchestra Testbench, Larastan, coding-standard, and test database configuration.
- [x] **P0** Add CI rule that fails if Core imports a vertical namespace or a vertical imports another vertical. *(evidence: CI `composer test` runs tests/Architecture/DependencyBoundariesTest and tests/Architecture/Phase14CatalogTest over Core and every bundled packages/* module. Separately distributed vertical repositories do not exist yet; each must copy the guard when created.)*
- [x] **P0** Add install tests for Core-only, bridges absent, and config-cached execution.
- [x] **P1** Add dependency audit and Composer validation jobs.

### Acceptance Criteria

- [x] **ACG-01** Package dependency direction and cross-package FK rules pass static/schema inspection tests. *(evidence: tests/Architecture/DependencyBoundariesTest (Core and per-module dependency/FK/reference rules), tests/Architecture/Phase14CatalogTest)*
- [x] **ACG-02** Every package follows the naming, provider, migration, and installation conventions. *(evidence: tests/Architecture/DependencyBoundariesTest ("…inside its namespace and table prefix"), tests/Architecture/Phase14CatalogTest (unique tables/migration names), tests/Feature/Phase14EcosystemTest (providers, publish paths, migrations), tests/Feature/BundledModulesTest)*
- [x] **ACG-03** Configuration-depth behavior is consistent across packages. *(evidence: depth lives only in Core (src/Services/ConfigurationDepthResolver.php); tests/Architecture/DependencyBoundariesTest::"leaves configuration depth to Core: no bundled package defines or overrides organization/storage levels", tests/Feature/Phase1AcceptanceCriteriaTest::"AC-02 …", ::"AC-03 …", ::"AC-08 …")*
- [x] **ACG-04** Core MVP tests pass before Phase 2 modules are enabled. *(evidence: .github/workflows/ci.yml runs the Core suite on every push; real optional packages run in a separate "Optional packages" job)*
- [x] **ACG-05** Core and every vertical work with Accounting and Approval disabled. *(evidence: tests/Feature/Phase14EcosystemTest (asserts Null bridges and posts for Core and each bundled module), tests/Feature/Phase1AcceptanceCriteriaTest::"AC-18 …", ::"AC-19 …")*
- [x] **ACG-06** Cross-package installation and migration order succeeds. *(evidence: tests/Feature/Phase14EcosystemTest (install/migrate/rollback/reinstall incl. full catalog) on SQLite and MySQL/PostgreSQL CI job "Full suite + concurrency")*
- [x] **ACG-07** Core and external approval statuses retain separate ownership. *(evidence: tests/Feature/Phase1AcceptanceCriteriaTest::"AC-21 Core document status remains separate from approval status", tests/Feature/Phase3ApprovalBridgeTest::"AC3-07 …", ::"AC3-08 Core and external approval status columns retain separate ownership")*

### Exit Gate

- [x] **P0 GATE-0** Architecture decisions, package boundaries, baseline CI, and legacy disposition are approved; no unresolved identity/schema decision remains.

---

## Phase 1 — Core Inventory

**References:** PRD-1 FR-01–FR-33, TSD-1, PRD-0/TSD-0.  
**Depends on:** GATE-0.

### Design and Public Contracts

- [x] **P0** Define `CostingDriver`, `MovementPolicy`, and `DocumentTypeRegistry` contracts with stable signatures.
- [x] **P0** Define repository contracts for Items, Ledger, and Reservations; Ledger exposes no update/delete operation. *(evidence: src/Contracts/{ItemRepository,LedgerRepository,ReservationRepository}.php, src/Repositories/Eloquent*.php; tests/Feature/Phase1CoreServicesTest::"it binds Item, Ledger and Reservation repositories and the Ledger contract has no update or delete operation")*
- [x] **P0** Define DTOs for document headers/lines, posting context, costing results, and reversal requests.
- [x] **P0** Define `PostingEngine`, `WorkflowEngine`, `PolicyEngine`, `ConfigurationDepthResolver`, `ReservationService`, and `StockCardManager` responsibilities.
- [x] **P0** Define standard Document Types and their allowed transition maps.
- [ ] **P1** Define public facade methods and extension registration for Document Types, costing drivers, movement policies, events, and hooks.

### Schema — Fresh Baseline

- [x] **P0** Create organization and storage trees with valid parent/child level constraints (FR-01–FR-03). *(evidence: database/migrations/2026_08_31_000001_create_inv_structure_tables.php (parent FKs), src/Models/{Organization,StorageLocation}.php + src/Services/ConfigurationDepthResolver.php::assertNodeLevel; tests/Feature/Phase1AcceptanceCriteriaTest::"AC-02 organization and storage trees enforce enabled levels and parent/child order")*
- [x] **P0** Create master-data tables for categories, groups, UoMs/conversions, brands, items/types, variants, reasons, and inventory calendars (FR-04–FR-06).
- [x] **P0** Create batches, serials, and certificates with tracking indexes and ownership constraints (FR-25–FR-26).
- [x] **P0** Create documents and lines with workflow status, approval status, scoped source/party references, bonus quantity, warehouse/location, batch, serial, and metadata (FR-12–FR-19).
- [x] **P0** Add `posted_at`, reversal linkage, and a posting-attempt/idempotent completion marker to protect approved-document resume and retries.
- [x] **P0 PATCH-IDEMPOTENCY** Replace global `external_id` uniqueness with `(organization_id, source_type, external_id)`; store a canonical payload hash and reject same-key/different-payload retries.
- [x] **P0** Create append-only stock ledger and cost layers with document-line traceability and `batch_id` available in Core baseline.
- [x] **P0 PATCH-SCOPE** Create scoped Stock Cards using `item_id`, `scope_type`, `scope_id`, `as_of`; enforce a composite unique key.
- [x] **P0 PATCH-RESERVATION** Create Reservations with `reserved_qty`, `consumed_qty`, `released_qty`, status, source reference, warehouse, and timestamps; derive remaining quantity from these columns.
- [x] **P0** Create policy overrides and immutable audit trails.
- [ ] **P1** Add explicit named foreign keys, indexes for posting/costing/reporting queries, and database portability tests.

### Organization, Storage, and Configuration

- [x] **P0** Implement configurable organization/storage levels without schema branching.
- [x] **P0** Validate parent-enabled-before-child and mandatory warehouse/rack minimums during install/config validation. *(evidence: src/Services/ConfigurationDepthResolver.php::validate (mandatory warehouse/rack, unknown levels) and ::assertNodeLevel (enabled level under an active higher-level parent); tests/Feature/Phase1AcceptanceCriteriaTest::"AC-02 organization and storage depth retain mandatory minimums", ::"AC-02 organization and storage trees enforce enabled levels and parent/child order", tests/Feature/PackageBootTest::"it exposes a successful configuration validation command")*
- [x] **P0** Ensure disabling a level affects new transactions only and never deletes historical data. *(evidence: nodes are validated only on create/re-parent (src/Models/{Organization,StorageLocation}.php); tests/Feature/Phase1AcceptanceCriteriaTest::"AC-03 disabling a configured level does not delete historical rows")*
- [ ] **P1** Implement sector preset merge order with explicit project overrides winning.

### Documents, Workflow, and Posting

- [x] **P0** Implement document creation and line validation inside a transaction.
- [x] **P0** Implement allowed state transitions and immutable status audit entries.
- [x] **P0** Implement posting order: validate → approval gate → costing → movement ledger → Stock Card → Posted → in-transaction accounting mapping validation → journal posted after commit (idempotent; a failure is recorded on the document and retried by `inventory:accounting:sync`). *(Amended from the PRD order (accounting trigger before Stock Card, rollback on accounting failure); decision approved by product owner 2026-12-25. evidence: src/Services/PostingEngine.php::completePosting, ::syncAccounting; tests/Feature/Phase2AccountingBridgeTest::"AC2-06 external failure after commit is recorded, keeps stock, and the sync command retries once", tests/Feature/Phase1AcceptanceCriteriaTest::"AC-20 accounting failure after commit is recorded without losing the stock posting", tests/Feature/Phase2AccountingBridgeTest::"AC2-08 …" (mapping failure rolls back))*
- [x] **P0** Implement reversal as a new linked document; reject edits/deletes to posted ledger effects. *(evidence: src/Services/TransferReversalService.php::reverse (linked document, exact layer restore, unique reversal_of_id), src/Models/StockLedger.php guards; tests/Feature/Phase1AcceptanceCriteriaTest::"AC-04 …" (both), tests/Feature/TransferReversalTest::"it reverses rack-scoped average-cost and batch-tracked documents exactly and rejects average reversals after a later movement" (an issue sits between the receipt and its reversal), tests/Feature/CostPoolIntegrityTest::"an average-costed receipt cannot be reversed after a later movement re-averaged its pool" (Moving and Weighted Average; FIFO/FEFO restore exact layers, average methods only while the document is the pool's last movement), ::"the reversal guard uses the costing method recorded at posting, not the current one", ::"legacy ledger rows without a recorded method are reversible only when the pool was costed like FIFO" (`inv_stock_ledgers.costing_method`, database/migrations/2026_12_25_000013…), tests/Feature/Phase1StandardDocumentsTest::"reversal creates opposite immutable effects". Scope: docs/TRANSFER_REVERSAL.md — since 4.2.0 reversal runs with the Accounting and Approval bridges, see Open Decisions)*
- [x] **Transfer for every stock item (4.3.0)** Batch (named batches, own layers, expiry/recall/certificate validation), serial (serial rows move), Moving/Weighted Average (period and batch basis) at the exact issue value with value conserved, rack-level source/target and rack costing scope, exact reversal of each; kit transfers share the same per-slice path. *(evidence: src/Services/TransferReversalService.php::transferLine, ::moveItem; src/Services/PostingEngine.php::transferSlice; tests/Feature/TransferAllItemsTest (batch, serial, moving average, weighted average batch/period, rack-to-rack, rack scope, reversals), tests/Feature/TransferConcurrencyTest::"lets only one of a serial transfer and an issue of the same serial win" (MySQL/PostgreSQL))*
- [x] **Serial stock count (4.3.0)** Direct serial counts and serial-tracked kit components: missing serials issued as count loss, known found serials received, unknown or elsewhere-in-stock serials rejected. *(evidence: src/Services/PostingEngine.php::countSerials, ::assertCountedSerials; tests/Feature/TransferAllItemsTest::"counts serials directly: missing serials are a count loss, known ones found are received, others rejected", ::"counts a kit with serial-tracked components by their counted serials")*
- [x] **Tenda prerequisite scope** Implement atomic untracked standard FIFO warehouse transfer and exact-layer linked reversal with bridges disabled; verify rollback, retry, value conservation and concurrent requests on MariaDB with a table prefix. See `docs/TRANSFER_REVERSAL.md` for exclusions. This does not close the general reversal or release gate.
- [x] **P0 PATCH-RESUME** Implement `ResumeApprovedDocument` service/job that locks the document, checks approval/posting markers, resumes at costing exactly once, and safely no-ops on duplicate delivery.
- [x] **P0 PATCH-RESUME** Add unique posting-completion protection and concurrency tests for two workers resuming the same approved document. *(evidence: inv_documents.posting_marker unique (database/migrations/2026_08_31_000004…), PostingEngine::resumeApproved locks the document; tests/Feature/Phase1ConcurrencyTest::"two workers resuming one approved document post it exactly once", tests/Feature/Phase3ApprovalConcurrencyTest::"two approval callbacks resume one document exactly once" (MySQL/PostgreSQL CI job "Full suite + concurrency"))*
- [x] **P1** Dispatch domain events only after commit and register deterministic veto/transition hooks. *(evidence: src/Events/DocumentPosted.php, src/Services/WorkflowEngine.php::onTransition; tests/Feature/DocumentPostedCommitTest, tests/Feature/Phase1AcceptanceCriteriaTest::"AC-22 …", tests/Feature/Phase1CoreServicesTest::"it runs transition hooks only for their registered document type")*

### Costing and Stock Control

- [x] **P0** Implement FIFO with ordered row locking and bounded retry on lock contention.
- [x] **P0** Implement true Weighted Average as period/batch aggregate behavior defined by configuration. *(evidence: src/Services/PostingEngine.php::weightedAverageCost (`inventory.costing.weighted_average.basis` period|batch; period receipts exclude reversals and reversed documents, transfer-ins count at carried cost); tests/Feature/CostPoolIntegrityTest::"weighted average period basis ignores reversed receipts and reversal movements", tests/Feature/Phase1AcceptanceCriteriaTest::"AC-01 Weighted Average posts through the Posting Engine with the period basis", ::"AC-01 Weighted Average uses the inventory calendar period when one is defined", ::"AC-01 Weighted Average batch basis averages the open cost layers")*
- [x] **P0** Implement Moving Average recalculated after each receipt; do not alias it to Weighted Average. *(evidence: src/Services/PostingEngine.php (receive/issue average branch); tests/Feature/Phase1AcceptanceCriteriaTest::"AC-01 Moving Average posts through the Posting Engine", tests/Feature/BusinessCalculationsTest::"it recalculates average after an intervening issue and clears value…", tests/Unit/CostingDriversTest::"it recalculates the moving average on receipt and issues at the current average"; WA≠MA asserted in the WA tests)*
- [x] **P0** Resolve costing by item+scope with item/location override precedence. *(evidence: src/Services/CostingMethodResolver.php (item+location > item > location override > item column > config; one method per cost pool: location overrides require `costing.scope = rack`, rejected at override creation, at posting and by `inventory:validate-config`); tests/Feature/Phase1CoreServicesTest::"it resolves costing by item and location with item+location, item, location, item column, config precedence", ::"it posts with the costing method resolved for the line location", tests/Feature/CostPoolIntegrityTest::"a rack costing override cannot mix methods inside a warehouse cost pool", ::"rack costing overrides apply when each rack is its own cost pool" (both assert an empty pool has zero value))*
- [x] **P0 PATCH-NEGATIVE** Define `last_known_cost`; reject negative-stock issue if no prior valid cost exists, even when quantity policy allows negative stock.
- [x] **P0 PATCH-NEGATIVE** Represent negative consumption explicitly and settle/revalue it on the next receipt using new adjustment records without mutating posted ledger rows.
- [x] **P0** Implement available quantity as on-hand minus active reservation balance minus locks. *(evidence: src/Services/StockAvailabilityService.php; tests/Feature/Phase4SalesPurchasingIntegrationTest::"stock locks are included in the available quantity calculation", tests/Feature/Phase1AcceptanceCriteriaTest::"AC-16 quantity locks keep locked stock out of outbound movement at warehouse and rack scope", ::"AC-23 …")*
- [x] **P0** Implement negative-stock block/allow, inventory locks, and freeze behavior with scope-level concurrency protection. *(evidence: src/Services/StockLockService.php (item + warehouse row locks; multi-warehouse postings, transfers and reversals take warehouse locks up front in id order, transactions retry on deadlock), tests/Feature/CostPoolIntegrityTest::"posting locks the warehouses of all its lines in ascending id order", PostingEngine/TransferReversalService call assertMovementAllowed; tests/Feature/Phase1AcceptanceCriteriaTest::"AC-15 …", ::"AC-16 quantity locks …", ::"AC-16 freeze blocks every movement at its scope except stock counts", tests/Feature/Phase1ConcurrencyTest::"two workers cannot post the same negative-stock issue inconsistently", ::"a concurrent stock lock and issue never leave locked quantity above on-hand")*
- [ ] **P1** Implement Standard Cost, Specific Identification, and Actual Cost after the three MVP drivers are stable.
- [x] **FR-07** Define Bundle/Kit items: item_type `kit` is non-stocked; components (component item, qty per kit, UOM) live in `inv_kit_components` and are validated (no self or cyclic reference, qty > 0, components are stock items, one row per component). *(evidence: database/migrations/2026_12_25_000012_create_inv_kit_components.php, src/Services/KitService.php::define; tests/Feature/BundleKitTest::"FR-07 kit definitions reject self, cyclic, non-stock and non-positive components")*
- [x] **FR-07** Kit availability = min over components of floor(component available ÷ qty per kit), using the available-quantity service (on-hand − reservations − locks) per warehouse; bcmath. *(evidence: src/Services/KitService.php::availability, InventoryManager::kitAvailability; tests/Feature/BundleKitTest::"FR-07 kit availability is the minimum whole kits over components, net of reservations")*
- [x] **FR-07** Issuing/selling a kit line expands into component movements in the same posting transaction with each component's own costing; kit cost = sum of component costs (`_kit_cost`); the kit parent gets no ledger or Stock Card rows; a short component rolls back the whole posting. *(evidence: src/Services/PostingEngine.php::expandKits, ::recordKitCosts; tests/Feature/BundleKitTest::"FR-07 issuing a kit explodes into FIFO component movements and the kit costs their sum", ::"FR-07 issuing a kit uses each component costing method (Moving Average)", ::"FR-07 a short component blocks negative stock and rolls back the whole kit posting")*
- [x] **FR-07** Reversal reverses the component movements; reserving a kit reserves its components and a fulfilment consumes them; receiving a kit is rejected unless `inventory.kits.explode_on_receipt` is enabled (cost split by `cost_share`, default equal per component line, half-up with the remainder on the last component); the bill cannot change while component reservations are open. *(evidence: src/Services/TransferReversalService.php::reverse, src/Services/KitService.php::reserve, ::splitCost, ::define, InventoryManager::reserveKit; tests/Feature/BundleKitTest::"FR-07 reversing a kit issue reverses its component movements", ::"FR-07 reserving a kit reserves its components and a fulfilment consumes them", ::"FR-07 receiving a kit is rejected unless explosion on receipt is enabled", ::"FR-07 kit receipt cost follows cost_share weights with the rounding remainder on the last component", ::"FR-07 a kit bill cannot change while its components have open reservations")*
- [x] **FR-07** Kit postings lock component rows in one deterministic id order, read before the transaction and re-checked under lock. *(evidence: src/Services/KitService.php::lockItems; tests/Feature/Phase1ConcurrencyTest::"FR-07 concurrent kit issues sharing a component cannot oversell it" (MySQL/PostgreSQL CI job "Full suite + concurrency"))*

### Tracking and Domain Integrity

- [x] **P0 PATCH-TRACKING** Validate `batch.item_id` and `serial.item_id` equal the document-line item.
- [x] **P0 PATCH-TRACKING** Validate serial warehouse/location, availability status, one-unit semantics, and serial count equals tracked quantity.
- [x] **P0 PATCH-TRACKING** Validate batch expiry, recall state, and certificate policy before posting. *(evidence: src/Services/TrackingPolicy.php::validateLine; tests/Feature/Phase1StandardDocumentsTest::"it rejects an expired batch on outbound posting", ::"it rejects recalled or blocked batches on outbound posting", tests/Feature/Phase1AcceptanceCriteriaTest::"AC-10 certificate requirements block invalid posting")*
- [x] **P0** Implement certificate attachment only to Batch/Serial and enforce required certificate type/validity. *(evidence: src/Models/Certificate.php (saving guard), src/Services/TrackingPolicy.php (required type/validity); tests/Feature/Phase1AcceptanceCriteriaTest::"AC-13 certificates cannot attach without a valid tracking identity", ::"AC-10 …")*
- [ ] **P1** Implement deterministic tracking validation errors suitable for API consumers.

### Reservation and Reporting Core

- [x] **P0** Implement transactional `reserve`, `release`, and repeated partial `consume` operations with row locks.
- [x] **P0 PATCH-RESERVATION** Reject over-consumption/over-release and require a fulfillment idempotency key for each consume operation.
- [x] **P0 PATCH-RESERVATION** Link reservation consumption to Goods Issue/document line and support exact audit/reporting without inferring state from unrelated ledger rows.
- [x] **P0** Ensure Reservation operations never write ledger/cost layers or invoke either bridge.
- [x] **P0** Implement scoped Ledger, Stock Card, valuation, movement, and available-stock query services. *(evidence: src/Repositories/EloquentLedgerRepository.php (movements, valuation), src/Services/{StockCardReport,StockAvailabilityService}.php via InventoryManager; tests/Feature/Phase1CoreServicesTest::"it queries scoped ledger movements and valuation for warehouse and rack scopes", tests/Feature/BusinessCalculationsTest::"it matches the business example through posting and reports…")*
- [ ] **P1** Implement reorder notification deduplication, scheduled checks, and reconciliation commands.

### Tests

- [x] **P0** Unit-test all costing formulas, policy precedence, workflow transitions, depth resolution, and tracking validators. *(evidence: tests/Unit/CostingDriversTest (FIFO, WA, MA formulas and guards), tests/Feature/Phase1CoreServicesTest (policy and costing precedence, workflow transitions, depth/scope resolution), tests/Feature/Phase1AcceptanceCriteriaTest AC-02/AC-09/AC-10/AC-13 (depth and tracking validators))*
- [x] **P0** Feature-test every standard Receipt, Issue, Transfer, Adjustment, Count, reversal, and non-stock/service line. *(evidence: tests/Feature/PostingEngineTest::"it posts FIFO receipt and issue with immutable ledger effects", tests/Feature/Phase1StandardDocumentsTest::"it posts positive and negative adjustments…", ::"standard transfer posts balanced outbound and inbound legs atomically", ::"stock count posts only the calculated variance", ::"reversal creates opposite immutable effects", tests/Feature/Phase1AcceptanceCriteriaTest::"AC-07 service lines do not affect stock ledger")*
- [x] **P0** Concurrency-test FIFO layer consumption, negative stock, reservation consumption, Stock Card updates, and approval resume. *(evidence: tests/Feature/Phase1ConcurrencyTest::"two workers cannot consume the same FIFO layer quantity", ::"…cannot over-consume one reservation", ::"…cannot post the same negative-stock issue inconsistently", ::"…cannot create conflicting Stock Card rows", ::"two workers resuming one approved document post it exactly once" (MySQL/PostgreSQL CI job "Full suite + concurrency"))*
- [x] **P0** Constraint-test scoped idempotency, Stock Card uniqueness, reservation totals, batch/serial ownership, and ledger immutability. *(evidence: tests/Feature/Phase1ConstraintTest::"database enforces scoped document idempotency keys", ::"it enforces scoped Stock Card uniqueness", ::"database rejects reservation totals where consumed plus released exceeds reserved", ::"database guarantees batch and serial ownership matches document item", ::"it exposes no model path for updating or deleting posted ledger entries")*
- [x] **P1** Test events after commit, config cache, supported databases, and Core install without either external package. *(evidence: tests/Feature/DocumentPostedCommitTest, tests/Feature/PackageBootTest::"it keeps published configuration serializable for config cache", tests/Feature/BundledModulesTest::"published module boots with cached configuration", MySQL/PostgreSQL CI job "Full suite + concurrency", tests/Feature/Phase2AccountingBridgeTest::"AC2-01 absent optional package uses Null Bridge…", tests/Feature/Phase3ApprovalBridgeTest::"AC3-01 …")*

### Acceptance Criteria

- [x] **AC-01** Core receipt/issue works under FIFO, Weighted Average, and Moving Average. *(evidence: tests/Feature/Phase1AcceptanceCriteriaTest::"AC-01 FIFO receipt and issue update quantity and value", ::"AC-01 Weighted Average posts through the Posting Engine with the period basis", ::"AC-01 Moving Average posts through the Posting Engine")*
- [x] **AC-02** Organization and storage depth can be configured while mandatory minimums remain valid. *(evidence: tests/Feature/Phase1AcceptanceCriteriaTest::"AC-02 organization and storage depth retain mandatory minimums", ::"AC-02 organization and storage trees enforce enabled levels and parent/child order")*
- [x] **AC-03** Disabling levels preserves historical data. *(evidence: tests/Feature/Phase1AcceptanceCriteriaTest::"AC-03 disabling a configured level does not delete historical rows")*
- [x] **AC-04** Posted ledger effects are immutable and reversible only by reversing document. *(evidence: tests/Feature/Phase1AcceptanceCriteriaTest::"AC-04 posted ledger entries reject mutation", ::"AC-04 correction is represented by a linked reversal document")*
- [x] **AC-05** Document creation is idempotent.
- [x] **AC-06** Party/source polymorphic references work without external FKs.
- [x] **AC-07** Non-stock and service lines do not affect inventory ledger.
- [x] **AC-08** Costing scope changes grouping without schema changes.
- [x] **AC-09** Batch/serial/expiry tracking is enforced only where configured. *(evidence: tests/Feature/Phase1AcceptanceCriteriaTest::"AC-09 tracking is enforced only when configured", ::"AC-09 batch and serial ownership mismatch is rejected")*
- [x] **AC-10** Certificate requirements block invalid posting. *(evidence: tests/Feature/Phase1AcceptanceCriteriaTest::"AC-10 certificate requirements block invalid posting")*
- [x] **AC-11** Purchase bonus quantity blends cost correctly.
- [x] **AC-12** Sale bonus quantity consumes total quantity and remains separately reportable.
- [x] **AC-13** Certificates cannot attach without valid tracking identity. *(evidence: tests/Feature/Phase1AcceptanceCriteriaTest::"AC-13 certificates cannot attach without a valid tracking identity" (model-level guard; raw SQL bypasses it))*
- [x] **AC-14** Reorder notification is deduplicated and creates no purchase document. *(evidence: tests/Feature/Phase1AcceptanceCriteriaTest::"AC-14 reorder notification is deduplicated and creates no purchase document")*
- [x] **AC-15** Negative-stock block/allow behavior and cost treatment are correct.
- [x] **AC-16** Locks/freeze prevent prohibited movements at the correct scope. *(evidence: tests/Feature/Phase1AcceptanceCriteriaTest::"AC-16 quantity locks keep locked stock out of outbound movement at warehouse and rack scope", ::"AC-16 freeze blocks every movement at its scope except stock counts")*
- [x] **AC-17** Custom contracts and Document Types register without Core patches. *(evidence: tests/Feature/Phase1AcceptanceCriteriaTest::"AC-17 custom document types register without patching Core", tests/Feature/Phase1CoreServicesTest::"it runs transition hooks only for their registered document type", MovementPolicyRegistry used by tests/RetailFeature consignment)*
- [x] **AC-18** Posting proceeds when approval is disabled/not required.
- [x] **AC-19** Posting proceeds when accounting is disabled.
- [x] **AC-20** An accounting mapping failure rolls back the stock posting; an external journal failure after commit is recorded on the document, stock stays posted, and `inventory:accounting:sync` posts the journal exactly once. *(Reworded from "Accounting failure rolls back stock posting"; decision approved by product owner 2026-12-25. evidence: tests/Feature/Phase2AccountingBridgeTest::"AC2-06 external failure after commit is recorded, keeps stock, and the sync command retries once", tests/Feature/Phase1AcceptanceCriteriaTest::"AC-20 accounting failure after commit is recorded without losing the stock posting", tests/Feature/Phase2AccountingBridgeTest::"AC2-08 …")*
- [x] **AC-21** Core alone owns `Document.status`.
- [x] **AC-22** Domain events are emitted at the documented lifecycle point. *(evidence: tests/Feature/Phase1AcceptanceCriteriaTest::"AC-22 domain events emit at documented lifecycle points" (README "Events"))*
- [x] **AC-23** Reservation operations update availability without ledger/bridge effects. *(evidence: tests/Feature/Phase1AcceptanceCriteriaTest::"AC-23 reservation changes availability state without ledger effects", tests/Feature/Phase4SalesPurchasingIntegrationTest::"AC4-04 reservation operations never invoke accounting or approval bridges")*

### Open Decisions

- [x] **P0 BLOCKER** Confirm approval rejection target per Document Type: Draft for every type by default; projects override per type via `inventory.approval.rejection_status_map` (draft or cancelled only). *(decision approved by product owner 2026-12-25. evidence: src/Observers/DocumentApprovalObserver.php, src/Services/ConfigurationDepthResolver.php::validate; tests/Feature/Phase3ApprovalBridgeTest::"AC3-06 rejected callback applies default and configured Core targets" (Draft default, Cancelled override), ::"AC3-06 an invalid rejection target is rejected by config validation and at runtime", tests/Feature/RealOptionalPackagesTest::"real approval rejection applies the configured Core rejection target")*
- [x] **P1** Resolve destination polymorphic reference requirements separately from destination warehouse: destination is a warehouse only, with no polymorphic destination reference; callers link the business document via `source_type`/`source_id`. *(decision approved by product owner 2026-12-25. evidence: src/DTO/TransferData.php (targetWarehouseId, sourceType, sourceId), README.md "Transfers and destination references")*
- [x] **P1** Lock down `scope_type`/`scope_id` validation and type mapping at service and database boundaries. *(evidence: CHECK scope_type IN (warehouse, rack) on cost layers, Stock Cards, cost adjustments, stock locks (database/migrations/2026_12_25_000011…); warehouse ⇒ inv_organizations.id, rack ⇒ inv_storage_locations.id, validated by ConfigurationDepthResolver::costingScope and StockLockService; tests/Feature/Phase1ConstraintTest::"database restricts polymorphic costing and lock scopes to warehouse or rack", tests/Feature/Phase1AcceptanceCriteriaTest::"AC-16 quantity locks …")*
- [x] **P2** Specify Bundle/Kit component derivation before implementing FR-07: non-stocked kit parent with component lines (item, qty per kit, UOM); availability = min over components of floor(available ÷ qty per kit); issue explodes into component movements in the same transaction; receipt rejected unless configured. *(decision approved by product owner 2026-12-25. evidence: see FR-07 under "Costing and Stock Control")*
- [x] **P1** Decide whether stock reversals are approval-gated and how Core reversal triggers the accounting reversal. Decision (4.2.0): a reversal (module `reversal`) or transfer (module `warehouse_transfer`) is approval-gated only when a workflow is configured for its module, and posts on approval through `ResumeApprovedDocument`. After commit, a reversal posts the reversal of the original journal via `JournalService::reverse()` (idempotent through `FindsReversalJournal`, retried by `inventory:accounting:sync`). An original with a pending or failed journal must be settled by `inventory:accounting:sync` before its stock can be reversed; an original without a journal needs no reversal journal. Transfers journal only between different warehouse inventory accounts. *(evidence: src/Services/TransferReversalService.php::pausedForApproval, ::resumeApproved, ::finish; src/Bridges/ExternalAccountingBridge.php::postReversal, ::transferPayload; tests/Feature/TransferReversalBridgesTest::"pauses a reversal for a configured approval workflow and reverses on approval", ::"reverses the original journal through the accounting reversal API, leaving the original untouched", ::"requires the original journal to settle before a reversal", ::"posts a transfer when approval-flow is installed but no transfer workflow is configured", ::"posts one balanced transfer journal when the warehouses use different inventory accounts", ::"records a failed transfer journal and posts it once on retry"; tests/Feature/RealOptionalPackagesTest::"real accounting journals a transfer between inventory accounts and reverses it through the reversal API", ::"real approval pauses a configured transfer and a receipt reversal, then posts them with their journals" (real packages CI job); docs/TRANSFER_REVERSAL.md "Accounting")*
- [x] **P1** Amend PRD-1/PRD-2 for post-commit accounting (3.0.0): keep the post-commit journal with recorded failure and idempotent retry; AC-20 and the posting-order item are reworded to the implemented order. *(decision approved by product owner 2026-12-25. evidence: tests/Feature/Phase2AccountingBridgeTest::"AC2-06 external failure after commit is recorded, keeps stock, and the sync command retries once", tests/Feature/Phase1AcceptanceCriteriaTest::"AC-20 accounting failure after commit is recorded without losing the stock posting")*

### Exit Gate

- [x] **P0 GATE-1** AC-01–AC-23 pass; P0 patches pass concurrency/constraint tests; Core works standalone. *(evidence: tests/Feature/Phase1AcceptanceCriteriaTest (AC-01–AC-23, AC-20 as amended), tests/Feature/Phase1ConcurrencyTest and tests/Feature/Phase1ConstraintTest on MySQL/PostgreSQL (CI job "Full suite + concurrency"), Null-bridge standalone tests listed under Phase 1 Tests)*

---

## Phase 2 — Accounting Bridge

**References:** PRD-2 FR2-01–FR2-09, AC2-01–AC2-09; TSD-2.  
**Depends on:** GATE-1.

### Design, Implementation, and Tests

- [x] **P0** Implement conditional real/Null Accounting Bridge binding; external package remains optional.
- [x] **P0** Remove all internal journal migrations, models, account mapping, and posting logic from the target Core.
- [x] **P0** Map Core Document Types to verified external `service_code` values; fail closed for missing mappings.
- [x] **P0** Forward only inventory-computed quantity/cost plus caller-supplied financial fields; do not implement GL logic.
- [x] **P0** Propagate accounting exceptions so the posting transaction rolls back.
- [x] **P0** Implement linked accounting reversal and prevent double reversal.
- [x] **P1** Pass tenant identity through without coupling it to Core organization hierarchy.
- [x] **P1** Re-audit external package signatures/config whenever its major version changes.
- [x] **P0** Contract-test Null, successful post, mapping failure, locked period, rollback, and reversal paths. *(Stub contract is green; real external-package fixture remains required by GATE-2.)*

### Acceptance Criteria

- [x] **AC2-01** Bridge is optional and Null bridge makes no external call.
- [x] **AC2-02** Verified service mapping is used.
- [x] **AC2-03** Correct inventory valuation payload is forwarded.
- [x] **AC2-04** Caller-supplied additional lines are forwarded without Core accounting logic.
- [x] **AC2-05** Tenant pass-through follows project resolution.
- [x] **AC2-06** External exception rolls back posting.
- [x] **AC2-07** Reversal links correctly and cannot be duplicated.
- [x] **AC2-08** Missing mapping fails closed with a diagnostic error.
- [x] **AC2-09** Core contains no internal accounting schema/engine.

### Exit Gate

- [x] **P0 GATE-2** AC2-01–AC2-09 pass against stubs and the verified external package test fixture. *(evidence: stub suite tests/Feature/Phase2AccountingBridgeTest; real elgibor-solution/laravel-accounting fixture tests/Feature/RealOptionalPackagesTest::"real accounting only posts a balanced journal through the real JournalService", ::"…rejects an unmapped service code…", ::"…fails closed before posting when Core has no service mapping", ::"real accounting reversal creates one linked reversing journal and rejects a second reversal" (CI job "Optional packages", SQLite/MySQL/PostgreSQL))*

---

## Phase 3 — Approval Bridge

**References:** PRD-3 FR3-01–FR3-11, AC3-01–AC3-11; TSD-3.  
**Depends on:** GATE-1; integrates with PATCH-RESUME.

### Design, Implementation, and Tests

- [x] **P0** Implement conditional real/Null Approval Bridge binding and exact verified call signatures.
- [x] **P0** Maintain dual-column ownership: Core owns `status`; external package owns `approval_status`.
- [x] **P0** Submit exactly once and pause the posting pipeline at Waiting Approval.
- [x] **P0** Route approved status to `ResumeApprovedDocument`; do not merely write `Approved` and stop.
- [x] **P0** Apply configured rejection target per Document Type after blocker decision is approved. *(evidence: tests/Feature/Phase3ApprovalBridgeTest::"AC3-06 rejected callback applies default and configured Core targets" (Draft default, Cancelled override), ::"AC3-06 an invalid rejection target is rejected by config validation and at runtime", tests/Feature/RealOptionalPackagesTest::"real approval rejection applies the configured Core rejection target")*
- [x] **P0** Do not automatically equate external cancelled status with Core cancellation.
- [x] **P0** Validate IdentityResolver, service-auth behavior, status-field config, matching rules, and published workflows.
- [x] **P1** Provide `inventory:approval:validate` and clear diagnostics for runtime prerequisites.
- [x] **P0** Test duplicate submit, duplicate approval events, concurrent resume, rejection, cancellation, missing identity, and unpublished workflows. *(evidence: tests/Feature/Phase3ApprovalBridgeTest (AC3-03–AC3-10), tests/Feature/Phase3ApprovalConcurrencyTest::"two workers submitting one approval-gated document create one ApprovalInstance", ::"two approval callbacks resume one document exactly once" against the real e-solution/laravel-approval-flow (CI job "Optional packages"))*

### Acceptance Criteria

- [x] **AC3-01** Null bridge posts without pause/call.
- [x] **AC3-02** No matching rule posts immediately.
- [x] **AC3-03** Matching rule submits once and pauses.
- [x] **AC3-04** Retry does not create duplicate ApprovalInstance.
- [x] **AC3-05** Approval resumes and completes posting exactly once.
- [x] **AC3-06** Rejection applies configured Core target.
- [x] **AC3-07** External cancellation does not overwrite Core status automatically.
- [x] **AC3-08** Status-column ownership remains isolated.
- [x] **AC3-09** Unpublished workflow produces a diagnosable error.
- [x] **AC3-10** Identity/service-auth prerequisites are validated.
- [x] **AC3-11** Bridge behavior survives configured tenant resolution.

### Exit Gate

- [x] **P0 GATE-3** AC3-01–AC3-11 and approval-resume concurrency tests pass. *(evidence: tests/Feature/Phase3ApprovalBridgeTest (AC3-01–AC3-11), tests/Feature/RealOptionalPackagesTest, tests/Feature/Phase3ApprovalConcurrencyTest (MySQL/PostgreSQL CI); BLOCK-01 approved 2026-12-25)*

---

## Phase 4 — Reservation / Sales-Purchasing Integration

**References:** PRD-4 FR4-01–FR4-08, AC4-01–AC4-07; TSD-4.  
**Depends on:** GATE-1.

### Design, Implementation, and Tests

- [x] **P0** Publish reference Sales integration for reserve, cancel/release, partial fulfillment, and walk-in sale.
- [x] **P0** Wrap Goods Issue posting and reservation consumption in the same transaction, including deferred consumption during Approval pause/resume.
- [x] **P0** Publish Purchasing integration that bypasses Reservation and posts Goods Receipt directly.
- [x] **P0** Use fulfillment idempotency keys and exact consumption linkage added by PATCH-RESERVATION.
- [x] **P0** Test retries, partial shipments, over-consumption, failed Goods Issue/accounting rollback, release, and zero bridge calls.

### Acceptance Criteria

- [x] **AC4-01** Sales confirmation reserves and decreases availability only.
- [x] **AC4-02** Fulfillment posts issue and consumes matching reservation atomically.
- [x] **AC4-03** Release restores availability without ledger effects.
- [x] **AC4-04** Reservation operations never invoke bridges.
- [x] **AC4-05** Repeated partial consumption closes only when exhausted.
- [x] **AC4-06** Walk-in issue works without prior reservation.
- [x] **AC4-07** Purchasing receipt requires no reservation.

### Exit Gate

- [x] **P0 GATE-4** AC4-01–AC4-07 and retry/concurrency tests pass. *(evidence: AC4-01–AC4-07 in tests/Feature/Phase4SalesPurchasingIntegrationTest; retry tests; ::"parallel reservation availability enforcement" and tests/Feature/Phase1ConcurrencyTest on MySQL/PostgreSQL CI job "Full suite + concurrency")*

---

## Phase 14 — Ecosystem Integration, Documentation, and Release

**References:** PRD-0/TSD-0 governance and ACG-01–ACG-08.  
**Depends on:** GATE-1; release scope determines required vertical gates.

### Integration Matrix

Phase 14 evidence: `Phase14EcosystemTest` covers 17 installation/coexistence smoke
cases (Core, each bundled module, six pairs, full catalog) on SQLite, MySQL and
PostgreSQL; `RealOptionalPackagesTest` runs Core against the real Accounting and
Approval packages in the CI "Optional packages" job. Combined vertical domain
workflows are not covered here.

- [x] **P0** Test Core alone with both bridges absent.
- [x] **P0** Test Core with Accounting only, Approval only, and both enabled. *(evidence: tests/Feature/RealOptionalPackagesTest::"real accounting only …", ::"real approval only pauses, then the real approve call resumes posting exactly once", ::"real approval and real accounting both enabled post the journal only after final approval" (CI job "Optional packages"))*
- [x] **P0** Verify installation order, migration order, config publishing, config cache, uninstall behavior, and no table-prefix collisions. *(evidence: tests/Feature/Phase14EcosystemTest (install, migrate, migrate:rollback = uninstall, reinstall; Core, each module, pairs, full catalog), tests/Feature/BundledModulesTest (publishing, cached config), tests/Feature/PackageBootTest, tests/Architecture/Phase14CatalogTest (unique tables/migration names), on SQLite and MySQL/PostgreSQL CI job "Full suite + concurrency")*
- [x] **P0** Verify Core writes no table owned by another package; Core baseline owns `inv_cost_layers.batch_id`. *(evidence: tests/Architecture/DependencyBoundariesTest::"keeps Core writes inside its own inv_ tables (external tables are read-only lookups)", ::"prevents Core migrations from owning or referencing vertical or external tables"; database/migrations/2026_08_31_000005… creates `inv_cost_layers.batch_id`, asserted by tests/Feature/Phase14EcosystemTest. The vertical-side half is deferred below.)*

### Quality and Performance

- [x] **P0** Run full unit/feature/contract/concurrency/constraint test suites on every supported database. *(evidence: .github/workflows/ci.yml: full `pest` suite on SQLite (PHP 8.2/L12, 8.3/L13) and on MySQL 8.4 + PostgreSQL 16 ("Full suite + concurrency"); docs/architecture/SUPPORTED_VERSIONS.md)*
- [x] **P0** Verify posting rollback across costing, ledger, accounting failure, approval pause/resume, and Stock Card updates. *(evidence: tests/Feature/BusinessCalculationsTest::"it blocks negative moving-average stock and rolls back the whole posting", tests/Feature/Phase4SalesPurchasingIntegrationTest::"failed Goods Issue rolls back both stock effects and reservation consumption", tests/Feature/Phase3ApprovalBridgeTest::"AC3-09 …", tests/Feature/Phase2AccountingBridgeTest::"AC2-08 …" (mapping failure rolls back), tests/Feature/BundleKitTest::"FR-07 a short component blocks negative stock and rolls back the whole kit posting"; an external journal failure after commit is recorded and retried, not rolled back, per the AC-20 amendment (decision approved by product owner 2026-12-25): tests/Feature/Phase2AccountingBridgeTest::"AC2-06 external failure after commit is recorded, keeps stock, and the sync command retries once", tests/Feature/Phase1AcceptanceCriteriaTest::"AC-20 accounting failure after commit is recorded without losing the stock posting")*
- [ ] **P1** Benchmark hot ledger, cost-layer, Stock Card, reservation, FEFO, and reporting queries against target data volumes.
- [ ] **P1** Verify queue retries, after-commit events, scheduler overlap locks, and command idempotency.
- [ ] **P1** Run security review for multi-organization scoping, polymorphic references, mass assignment, authorization extension points, and file attachments.

### Documentation and Release

- [x] **P0** Rewrite README for the greenfield architecture and remove legacy internal-journal claims/examples.
- [ ] **P1** Document installation, package combinations, public API, config, commands, events, contracts, database ownership, and troubleshooting.
- [x] **P1** Publish migration/schema reference and generated API documentation.
- [x] **P1** Record known limitations and fail-closed modules explicitly in release notes.
- [x] **P0** Block release while any P0 task, MVP AC, required gate, or blocker for an enabled feature is open. (`composer release:preflight`; tag CI rejects open blockers, no publishing automation.)
- [ ] **P1** Tag release only after clean install from an empty database and the complete release matrix succeeds.

### Final Acceptance Gates

- [x] **ACG-01** One-way dependency/static boundary checks pass across the complete catalog. *(evidence: tests/Architecture/DependencyBoundariesTest (Core and per-module dependency/FK/reference rules), tests/Architecture/Phase14CatalogTest)*
- [x] **ACG-02** Naming/install/migration conventions pass across the complete catalog. *(evidence: tests/Architecture/DependencyBoundariesTest ("…inside its namespace and table prefix"), tests/Architecture/Phase14CatalogTest (unique tables/migration names), tests/Feature/Phase14EcosystemTest (providers, publish paths, migrations), tests/Feature/BundledModulesTest)*
- [x] **ACG-03** Configuration-depth behavior remains backward-safe. *(evidence: depth lives only in Core (src/Services/ConfigurationDepthResolver.php); tests/Architecture/DependencyBoundariesTest::"leaves configuration depth to Core: no bundled package defines or overrides organization/storage levels", tests/Feature/Phase1AcceptanceCriteriaTest::"AC-02 …", ::"AC-03 …", ::"AC-08 …")*
- [x] **ACG-04** Core gate is green before optional package release. *(evidence: GATE-1, GATE-2, GATE-3 and GATE-4 checked; CI jobs PHP 8.2/L12 + 8.3/L13, Full suite + concurrency (MySQL, PostgreSQL), Optional packages)*
- [x] **ACG-05** All enabled modules operate with bridges disabled. *(evidence: tests/Feature/Phase14EcosystemTest (asserts Null bridges and posts for Core and each bundled module), tests/Feature/Phase1AcceptanceCriteriaTest::"AC-18 …", ::"AC-19 …")*
- [x] **ACG-06** Ecosystem installation/migration sequence is reproducible. *(evidence: tests/Feature/Phase14EcosystemTest (install/migrate/rollback/reinstall incl. full catalog) on SQLite and MySQL/PostgreSQL CI job "Full suite + concurrency")*
- [x] **ACG-07** External status/data ownership boundaries remain intact. *(evidence: tests/Feature/Phase1AcceptanceCriteriaTest::"AC-21 Core document status remains separate from approval status", tests/Feature/Phase3ApprovalBridgeTest::"AC3-07 …", ::"AC3-08 Core and external approval status columns retain separate ownership")*
- [x] **P0 RELEASE-GATE** All required gates and acceptance criteria are green; no enabled feature has an unresolved blocker. *(evidence: Core gates GATE-0–GATE-4 and ACG items checked with tests; BLOCK-01/05/07 decided 2026-12-25; vertical gates deferred (`- [~]`); `composer release:preflight` clear; CI green on the release PR)*

---

## Deferred to vertical packages (not part of Core release)

> Scope decision (2026-12-25): the Core release (`elgibor-solution/laravel-inventory`)
> covers Phases 0–4 and the Core-side halves of cross-package rules. Vertical phases
> and cross-vertical items belong to the separately distributed `laravel-inventory-*`
> packages, which do not exist as repositories yet (only `suggest`ed / `replace`d in
> composer.json). Items marked `- [~]` are deferred, not done; already-checked vertical
> items keep their `[x]`. The bundled modules under `packages/` keep their tests in this
> repository.

### Cross-vertical items

- [~] **ACG-08** All nine verticals can be installed independently and in supported combinations. *(Deferred: independent installability is a property of the separately distributed `laravel-inventory-*` packages; the bundled modules are smoke-tested together by tests/Feature/Phase14EcosystemTest.)*
- [~] **P1** Test each vertical independently against Core. *(Deferred: per-vertical release testing; bundled modules are covered by tests/Feature/Phase14EcosystemTest.)*
- [~] **P1** Test representative combinations: Retail+Manufacturing, Healthcare+Retail/Consignment, WMS+Healthcare, Food+WMS, Asset+Project, Library+Retail. *(Deferred: per-vertical release testing; these pairs run in tests/Feature/Phase14EcosystemTest.)*
- [~] **ACG-08** Every vertical is independently installable and combinable. *(Deferred: independent installability is a property of the separately distributed `laravel-inventory-*` packages; the bundled modules are smoke-tested together by tests/Feature/Phase14EcosystemTest.)*
- [~] **BLOCK-02 / P0** Verify/add external accounting service codes before enabling Manufacturing. *(Deferred: gates enabling the Manufacturing accounting path (fail-closed until then), not Core.)*
- [~] **BLOCK-03 / P0** Verify/add external accounting service codes before enabling Food. *(Deferred: gates enabling the Food accounting path (fail-closed until then), not Core.)*
- [~] **BLOCK-04 / P0** Verify Automotive accounting service-code coverage before enabling its bridge path. *(Deferred: gates the Automotive accounting path (fail-closed until then), not Core.)*
- [~] **P0** Verify no vertical package writes tables owned by another package. *(Deferred: vertical-side half; bundled modules currently write Core tables only through Core models (e.g. item presets, `PolicyOverride`) — to be ruled on per vertical release.)*

### Phase 5 — Retail Vertical

**References:** PRD-5 FR5-01–FR5-10, AC5-01–AC5-08; TSD-5.  
**Depends on:** GATE-1, GATE-4.

#### Design, Schema, and Implementation

- [x] **P1** Package Retail independently with no sibling vertical dependency.
- [x] **P1** Model Product Family, variant axes/options, and stock-bearing variants as distinct Core Items.
- [x] **P1** Implement variant matrix generation with deterministic SKU uniqueness and bulk-safe behavior.
- [x] **P1** Implement Consignment Movement Policy, item/location resolution, ownership-neutral receipt, sale tracking, and settlement records.
- [x] **P1** Keep settlement accounting project-owned; do not call Accounting Bridge from Retail settlement logic.
- [x] **P1** Document POS and E-Commerce reservation/fulfillment reference flows.

#### Tests and Acceptance Criteria

- [x] **AC5-01** Generated variants are independently stock tracked.
- [x] **AC5-02** Sibling variant availability is isolated.
- [x] **AC5-03** Consignment receipt updates physical stock.
- [x] **AC5-04** Consignment receipt does not assert owned valuation.
- [x] **AC5-05** Consignment sale/settlement traceability is correct.
- [x] **AC5-06** Item/location policy override precedence works.
- [x] **AC5-07** POS flow uses ordinary Core posting.
- [x] **AC5-08** E-Commerce flow uses Core Reservation unchanged.

#### Exit Gate

- [~] **P1 GATE-5** AC5-01–AC5-08 pass with both bridges disabled. *(Deferred: owned by the Retail vertical release; the bundled Retail AC suite passes with Null bridges and GATE-4 is now closed.)*

### Phase 6 — WMS Vertical

**References:** PRD-6 FR6-01–FR6-11, AC6-01–AC6-07; TSD-6.  
**Depends on:** GATE-1.

#### Design, Schema, and Implementation

- [x] **P1** Package WMS independently and implement its vertical-owned tables/migrations.
- [x] **P1** Finalize `PutAwayStrategy` and `PickingStrategy` promotion/ownership before coding dependent strategies.
- [x] **P1** Implement Fixed/Dynamic/Random/Dedicated/Nearest/Empty-Bin strategies and FIFO/FEFO picking suggestions.
- [x] **P1** Implement Task, Wave, Pallet/LPN orchestration through workflow hooks without replacing Core posting.
- [x] **P1** Implement internal replenishment scheduler and Cross Docking Movement Policy.
- [x] **P2** Publish TMS integration pattern without adding a hard dependency.

#### Tests and Acceptance Criteria

- [x] **AC6-01** Put-away strategies produce valid deterministic locations.
- [x] **AC6-02** Picking strategies produce valid deterministic suggestions.
- [x] **AC6-03** Tasks and waves reflect document transitions without duplicate side effects.
- [x] **AC6-04** Pallet/LPN quantities and locations remain consistent.
- [x] **AC6-05** Replenishment creates only intended internal work.
- [x] **AC6-06** Cross docking changes routing without corrupting costing/ledger.
- [x] **AC6-07** WMS has no sibling vertical dependency.

#### Exit Gate

- [x] **P1 GATE-6** AC6-01–AC6-07 and hook-idempotency tests pass.

### Phase 7 — Manufacturing Vertical

**References:** PRD-7 FR7-01–FR7-11, AC7-01–AC7-08; TSD-7.  
**Depends on:** GATE-1.

#### Design, Schema, and Implementation

- [x] **P1** Implement immutable versioned BOMs and validate allowed component/output Item Types.
- [x] **P1** Implement Production Order orchestration using ordinary Production Consumption/Receipt actions.
- [x] **P1** Roll actual component CostResult into output receipt unit cost.
- [x] **P1** Support MTS/MTO/BTO/ATO source linkage and chained WIP without a new Movement Policy.
- [x] **P1** Record scrap/yield variance without mutating posted movements.
- [x] **P0 BLOCKER** Keep Manufacturing accounting disabled/fail-closed until verified service codes exist. *(Guard rejects completion before stock effects whenever Core/Manufacturing accounting is enabled or a non-Null bridge is resolved; verified service codes remain intentionally unavailable.)*

#### Tests and Acceptance Criteria

- [x] **AC7-01** BOM version used by production remains immutable/traceable.
- [x] **AC7-02** Consumption reduces valid component stock.
- [x] **AC7-03** Receipt creates output stock from actual rolled-up cost.
- [x] **AC7-04** Production pair is transactionally consistent.
- [x] **AC7-05** MTO/BTO/ATO source references remain traceable.
- [x] **AC7-06** Multi-stage WIP chaining works.
- [x] **AC7-07** Variance records are correct and immutable.
- [x] **AC7-08** No sibling dependency or duplicate Core posting logic exists.

#### Exit Gate

- [x] **P1 GATE-7** AC7-01–AC7-08 pass; accounting remains explicitly fail-closed until blocker resolution.

### Phase 8 — Healthcare Vertical

**References:** PRD-8 FR8-01–FR8-08, AC8-01–AC8-09; TSD-8.  
**Depends on:** GATE-1; Core owns `inv_cost_layers.batch_id`.

#### Design, Schema, and Implementation

- [x] **P1** Publish Healthcare preset for mandatory batch, FEFO, COA, and expiry behavior.
- [x] **P1 PATCH-FEFO** Implement deterministic FEFO: non-null expiry first, `expires_at ASC`, `received_at ASC`, `id ASC`.
- [x] **P1 PATCH-FEFO** Exclude expired/recalled batches; place null expiry last or reject it when Healthcare policy requires expiry.
- [x] **P1** Implement expiry enforcement gate on Goods Issue while allowing controlled expired receipt for disposal tracking.
- [x] **P1** Implement Recall records, batch-specific posting veto, and forward trace.
- [x] **P1** Keep FEFO independent from WMS physical picking.

#### Tests and Acceptance Criteria

- [x] **AC8-01** Healthcare preset merges correctly.
- [x] **AC8-02** FEFO consumes earliest valid expiry regardless of receipt order.
- [x] **AC8-03** FEFO works with WMS absent.
- [x] **AC8-04** Expired Goods Issue is blocked.
- [x] **AC8-05** Controlled expired receipt remains traceable.
- [x] **AC8-06** Recall blocks only the recalled batch.
- [x] **AC8-07** Recall forward trace identifies affected outbound documents.
- [x] **AC8-08** COA policy is enforced.
- [x] **AC8-09** Healthcare has no sibling vertical dependency.

#### Exit Gate

- [x] **P1 GATE-8** AC8-01–AC8-09 and deterministic FEFO tests pass.

### Phase 9 — Food Vertical

**References:** PRD-9 FR9-01–FR9-12, AC9-01–AC9-09; TSD-9.  
**Depends on:** GATE-1.

#### Design, Schema, and Implementation

- [x] **P1** Implement immutable versioned Recipes and component Item Type validation.
- [x] **P1** Register `recipe_consumption` and `recipe_receipt` using ordinary Core actions.
- [x] **P1** Implement Made-to-Order transition hook with duplicate-trigger protection.
- [x] **P1** Implement Made-to-Stock RecipeBatch pairing consumption and receipt atomically with actual cost roll-up.
- [x] **P1** Publish Food preset with Halal certificate policy.
- [x] **P1** Do not import Manufacturing or Healthcare; document optional project-provided FEFO.
- [x] **P0 BLOCKER** Keep Food accounting disabled/fail-closed until verified service codes exist.

#### Tests and Acceptance Criteria

- [x] **AC9-01** Recipe versions remain immutable/traceable.
- [x] **AC9-02** Recipe Document Types post through Core correctly.
- [x] **AC9-03** Made-to-Order trigger runs exactly once.
- [x] **AC9-04** RecipeBatch pairs consumption/receipt consistently.
- [x] **AC9-05** Output cost uses actual component cost.
- [x] **AC9-06** Food preset and Halal policy merge correctly.
- [x] **AC9-07** Invalid component types are rejected.
- [x] **AC9-08** Accounting gap fails closed.
- [x] **AC9-09** Food has no sibling vertical dependency.

#### Exit Gate

- [x] **P1 GATE-9** AC9-01–AC9-09 pass; accounting blocker remains explicit.

### Phase 10 — Asset Vertical

**References:** PRD-10 FR10-01–FR10-11, AC10-01–AC10-09; TSD-10.  
**Depends on:** GATE-1, GATE-4.

#### Design, Schema, and Implementation

- [x] **P1** Publish Asset preset with serial tracking.
- [x] **P1** Implement Check-Out records wrapping one Core Reservation; check-in releases it without ledger effects.
- [x] **P0 PATCH-CHECKOUT** Move availability/double-check checks inside one transaction and lock the Serial row before creating a checkout.
- [x] **P0 PATCH-CHECKOUT** Enforce one active allocation per serial using a portable unique active-allocation table/key, not `exists()` alone.
- [x] **P1** Keep overdue status derived at read time and scheduled detection notification-only.
- [x] **P1** Keep Check-Out record authoritative for loan status; document Core serial-status limitation.

#### Tests and Acceptance Criteria

- [x] **AC10-01** Asset preset enables required tracking.
- [x] **AC10-02** Check-out reserves exactly one valid serialized Asset.
- [x] **AC10-03** Check-in releases reservation without stock movement.
- [x] **AC10-04** On-hand stays unchanged throughout loan.
- [x] **AC10-05** Invalid Item Type/serial is rejected.
- [x] **AC10-06** Concurrent checkout cannot double-allocate a serial.
- [x] **AC10-07** Overdue detection is derived and notification-only.
- [x] **AC10-08** Asset adds no Document Type/MovementPolicy/CostingDriver.
- [x] **AC10-09** Asset has no sibling vertical dependency and works with bridges disabled.

#### Exit Gate

- [x] **P0 GATE-10** AC10-01–AC10-09 and double-checkout concurrency tests pass.

### Phase 11 — Project Vertical

**References:** PRD-11 FR11-01–FR11-11, AC11-01–AC11-09; TSD-11.  
**Depends on:** GATE-1, GATE-4.

#### Design, Schema, and Implementation

- [x] **P1** Implement ProjectAllocation with polymorphic Project reference, Core Site/warehouse, Item, and one Reservation.
- [x] **P1** Implement replenishment as a new allocation/reservation, never reservation mutation.
- [x] **P1** Implement reallocation as atomic source release plus destination allocation.
- [x] **P1** Implement partial material draw via existing Goods Issue/Transfer and exact reservation-consumption linkage.
- [x] **P1** Implement reporting from stored reservation quantities/consumption links rather than approximate unrelated ledger inference.
- [x] **P1** Publish no sector preset and add no new movement/costing/document contract.

#### Tests and Acceptance Criteria

- [x] **AC11-01** Allocation creates one matching reservation.
- [x] **AC11-02** Site uses Core hierarchy without new organization level.
- [x] **AC11-03** Replenishment creates a separate allocation.
- [x] **AC11-04** Reallocation is explicit, atomic, and balance-safe.
- [x] **AC11-05** Partial draw consumes exact remaining reservation.
- [x] **AC11-06** Reporting totals allocated/consumed/remaining exactly.
- [x] **AC11-07** No new stock movement/costing behavior is introduced.
- [x] **AC11-08** No sector preset is published.
- [x] **AC11-09** Project has no sibling dependency and works with bridges disabled.

#### Exit Gate

- [x] **P1 GATE-11** AC11-01–AC11-09 and allocation concurrency tests pass.

### Phase 12 — Automotive Vertical

**References:** PRD-12 FR12-01–FR12-10, AC12-01–AC12-07; TSD-12.  
**Depends on:** GATE-1.

#### Design, Schema, and Implementation

- [x] **P1** Publish Automotive preset for serial and Compliance certificate.
- [x] **P1** Register `work_order_parts_issue` as a naming-only specialization of ordinary Goods Issue.
- [x] **P1** Store Work Order/vehicle references polymorphically; do not own their schemas.
- [x] **P1** Implement part usage reporting by Work Order/vehicle/item/serial.
- [x] **P1** Add indexes only after validating report query plans.
- [x] **P0 BLOCKER** Verify Automotive service-code coverage before enabling Accounting Bridge; otherwise fail closed.

#### Tests and Acceptance Criteria

- [x] **AC12-01** Automotive preset merges correctly.
- [x] **AC12-02** Work-order issue reuses ordinary Goods Issue behavior.
- [x] **AC12-03** No duplicate movement/costing implementation exists.
- [x] **AC12-04** Work Order/vehicle references remain external and polymorphic.
- [x] **AC12-05** Part usage reports trace item/serial to source work.
- [x] **AC12-06** Accounting enablement is blocked without verified mapping.
- [x] **AC12-07** Automotive has no sibling dependency and works with bridges disabled.

#### Exit Gate

- [x] **P1 GATE-12** AC12-01–AC12-07 pass; accounting decision is verified or explicitly fail-closed.

### Phase 13 — Library Vertical

**References:** PRD-13 FR13-01–FR13-12, AC13-01–AC13-10; TSD-13.  
**Depends on:** GATE-1, GATE-4; reuse the active-serial allocation invariant, not Asset code.

#### Design, Schema, and Implementation

- [x] **P1** Publish Library preset with per-copy serial tracking.
- [x] **P1** Implement Circulation records wrapping one Core Reservation per copy/patron loan.
- [x] **P0 PATCH-CHECKOUT** Lock Serial and enforce one active allocation per copy at database level during checkout.
- [x] **P1** Implement check-in/release, renewals, derived overdue status, and fines as non-ledger domain records where specified.
- [x] **P1** Implement Hold queue without reserving stock while waiting.
- [x] **P0** Implement atomic `fulfillNextHold` with queue-row locks, deterministic ordering, expiry handling, and duplicate-fulfillment protection.
- [x] **P1** Share no runtime code/dependency with Asset; duplicate only the independently specified composition pattern.

#### Tests and Acceptance Criteria

- [x] **AC13-01** Library preset enables per-copy tracking.
- [x] **AC13-02** Checkout creates circulation and reservation for one copy.
- [x] **AC13-03** Check-in releases availability without ledger effects.
- [x] **AC13-04** Concurrent checkout cannot loan one copy twice.
- [x] **AC13-05** Waiting Holds do not reduce Core availability.
- [x] **AC13-06** Hold queue ordering and ready transition are deterministic.
- [x] **AC13-07** Expired ready Hold advances the queue exactly once.
- [x] **AC13-08** Concurrent check-in/expiry cannot double-fulfill a Hold.
- [x] **AC13-09** Overdue/fine behavior remains outside stock ledger.
- [x] **AC13-10** Library has no Asset/sibling dependency and works with bridges disabled.

#### Exit Gate

- [x] **P0 GATE-13** AC13-01–AC13-10 and circulation/hold concurrency tests pass.

Validation: 9 Library tests / 127 assertions, including independent PHP workers sharing SQLite.
Production MySQL/PostgreSQL row-lock behavior still requires deployment-environment verification.

---

## Deferred / Explicitly Out of Scope for Baseline v1

- [ ] **P2** Legacy production-data migration utility; baseline v1 supports fresh installation only.
- [ ] **P2** Full General Ledger engine; Accounting Bridge remains a trigger into the external package.
- [ ] **P2** Built-in UI/admin/dashboard.
- [ ] **P2** Advanced analytics/BI package.
- [ ] **P2** Dedicated Sales/Purchasing domain package.
- [ ] **P2** Generic outbound webhook delivery system; consumers may listen to domain events.
- [ ] **P2** Food-owned FEFO implementation; use project-provided driver until promoted to Core by governance.
- [ ] **P2** Core serial status extension for temporary loan state unless separately approved.

## Blocker Register

- [x] **BLOCK-01 / P0** Approve per-Document-Type rejection target before Approval Bridge GA. *(Draft for all types by default; per-type override via `approval.rejection_status_map`; decision approved by product owner 2026-12-25. evidence: tests/Feature/Phase3ApprovalBridgeTest::"AC3-06 rejected callback applies default and configured Core targets" (Draft default, Cancelled override), ::"AC3-06 an invalid rejection target is rejected by config validation and at runtime", tests/Feature/RealOptionalPackagesTest::"real approval rejection applies the configured Core rejection target")*
- [x] **BLOCK-05 / P1** Decide whether destination polymorphic reference is required beyond destination warehouse. *(Warehouse only, no polymorphic destination reference; callers link via `source_type`/`source_id`; decision approved by product owner 2026-12-25. evidence: README.md "Transfers and destination references", src/DTO/TransferData.php)*
- [x] **BLOCK-06 / P1** Finalize runtime/database validation for polymorphic costing `scope_type`/`scope_id`. *(evidence: same as the Open Decision on `scope_type`/`scope_id`: database/migrations/2026_12_25_000011… CHECK constraints; tests/Feature/Phase1ConstraintTest::"database restricts polymorphic costing and lock scopes to warehouse or rack")*
- [x] **BLOCK-07 / P2** Approve Bundle/Kit derivation model before FR-07 implementation. *(Built in 3.1.0; decision approved by product owner 2026-12-25. evidence: FR-07 items under "Costing and Stock Control", tests/Feature/BundleKitTest)*
