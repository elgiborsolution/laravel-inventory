# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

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
