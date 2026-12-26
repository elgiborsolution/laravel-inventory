# Release notes

Releases from 3.1.0 on are listed in [CHANGELOG](../CHANGELOG.md). The sections below
are kept as history; where they conflict with the CHANGELOG (for example 4.2.0/4.3.0 added
bridge-enabled, tracked and non-FIFO transfers and reversals), the CHANGELOG wins.

## 3.1.0 — Core release gate

Scope decision: the Core release covers Phases 0–4 of the former `IMPLEMENTATION_TODO.md` (removed in 4.4.0) and
the Core-side halves of cross-package rules. Vertical phases (5–13) and
cross-vertical items (e.g. ACG-08) are deferred to the separately distributed
`laravel-inventory-*` packages, which do not exist as repositories yet; they are
marked `- [~]` with a reason. The bundled modules under `packages/` keep their
tests here. Bundle/Kit (FR-07) is included. See CHANGELOG 3.1.0 for changes and
the product decisions of 2026-12-25.

# Earlier baseline notes

## Tenda integration prerequisites

- Added standard untracked FIFO warehouse transfer and linked exact-cost reversal.
- Added item-level serialization with ordinary posting and a unique reversal index.
- Added rollback, retry, costing and opt-in real-database concurrency scenarios.
- See [supported scope and testing](TRANSFER_REVERSAL.md); this does not close the
  general release gate or implement tracked/bridge-enabled transfer and reversal.

## Phase 14 additions

- SQLite installation/coexistence matrix: Core, nine verticals, six representative
  pairs and the full catalog; repeat migrations, Core posting retry and teardown/reinstall.
- Complete-catalog dependency and duplicate migration/table checks.
- Generated service/contract and migration reference with a freshness check.
- Conservative read-only release preflight (removed in 4.4.0 with the checklist).
- Installation, ownership, operational and security-review guidance.

## Purchase, sale, and stock-count calculations

- Moving Average now values actual posting from scoped ledger quantity/value;
  FIFO remains the default and its existing behavior is retained.
- Optional LineData transaction pricing/discounts and `Inventory::stockCard()`
  expose per-line balances, COGS, profit, and running sales without new tables.
- Untracked base-UOM stock counts post only their variance, including zero physical
  counts, retry, and approval resume. Tracked counts and count-session freeze remain
  outside this implementation.
- Adjustment and supplier-return journals require explicit verified host mapping
  roles. Supplier refunds use invoice price and recognize the book-value difference.
- Negative Moving Average stock and non-FIFO standard transfer/reversal remain
  unsupported. Historical FIFO postings are not recalculated.
- See [business calculations](SALES_PURCHASING_INTEGRATION.md#business-calculations)
  for setup, compatibility, host responsibilities, and reporting order.

## Known release blockers

Open work is tracked in GitHub issues and the [roadmap](ROADMAP.md) (the checklist was removed in 4.4.0).
For 3.1.0 the Core RELEASE-GATE is clear: BLOCK-01, BLOCK-05, BLOCK-07 and the
post-commit accounting amendment were decided on 2026-12-25 (CHANGELOG 3.1.0).

External Accounting service coverage for Manufacturing, Food and Automotive,
Real bridge combinations, database/version matrices,
performance evidence and full security review remain prerequisites where enabled.
Fail-closed domain modules must stay fail-closed until prerequisites are verified.
Fresh installs only; there is no legacy production migration tool or built-in UI.
Loan Serial lifecycle and cross-vertical allocation are host integration constraints.
