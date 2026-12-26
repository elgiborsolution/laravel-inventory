# Roadmap

Open follow-up work for `elgibor-solution/laravel-inventory`. It replaces `IMPLEMENTATION_TODO.md` (removed in
4.4.0): every P0, acceptance-criterion, gate and blocker entry of the released Core was checked; the remaining
items are below. Released behaviour is documented in [README.md](../README.md) and [CHANGELOG.md](../CHANGELOG.md).

## P1 (GitHub issues)

Required before GA of the affected capability; tracked as issues:

- [#30](https://github.com/elgiborsolution/laravel-inventory/issues/30) Define public facade methods and extension registration for Document Types, costing drivers, movement policies, events, and hooks
- [#31](https://github.com/elgiborsolution/laravel-inventory/issues/31) Add explicit named foreign keys, indexes for posting/costing/reporting queries, and database portability tests
- [#32](https://github.com/elgiborsolution/laravel-inventory/issues/32) Implement sector preset merge order with explicit project overrides winning
- [#33](https://github.com/elgiborsolution/laravel-inventory/issues/33) Implement Standard Cost, Specific Identification, and Actual Cost after the three MVP drivers are stable
- [#34](https://github.com/elgiborsolution/laravel-inventory/issues/34) Implement deterministic tracking validation errors suitable for API consumers
- [#35](https://github.com/elgiborsolution/laravel-inventory/issues/35) Implement reorder notification deduplication, scheduled checks, and reconciliation commands
- [#36](https://github.com/elgiborsolution/laravel-inventory/issues/36) Benchmark hot ledger, cost-layer, Stock Card, reservation, FEFO, and reporting queries against target data volumes
- [#37](https://github.com/elgiborsolution/laravel-inventory/issues/37) Verify queue retries, after-commit events, scheduler overlap locks, and command idempotency
- [#38](https://github.com/elgiborsolution/laravel-inventory/issues/38) Run security review for multi-organization scoping, polymorphic references, mass assignment, authorization extension points, and file attachments
- [#39](https://github.com/elgiborsolution/laravel-inventory/issues/39) Document installation, package combinations, public API, config, commands, events, contracts, database ownership, and troubleshooting
- [#40](https://github.com/elgiborsolution/laravel-inventory/issues/40) Tag release only after clean install from an empty database and the complete release matrix succeeds

## P2 (deferred, out of scope for baseline v1)

- Legacy production-data migration utility; baseline v1 supports fresh installation only.
- Full General Ledger engine; Accounting Bridge remains a trigger into the external package.
- Built-in UI/admin/dashboard.
- Advanced analytics/BI package.
- Dedicated Sales/Purchasing domain package.
- Generic outbound webhook delivery system; consumers may listen to domain events.
- Food-owned FEFO implementation; use project-provided driver until promoted to Core by governance.
- Core serial status extension for temporary loan state unless separately approved.

## Deferred to the vertical packages

Vertical phases 5–13 are implemented as the bundled modules under `packages/` (tested in this repository). These
items belong to the separately distributed `laravel-inventory-*` packages, which do not exist as repositories yet:

- **ACG-08** All nine verticals can be installed independently and in supported combinations. Deferred: independent installability is a property of the separately distributed `laravel-inventory-*` packages; the bundled modules are smoke-tested together by tests/Feature/Phase14EcosystemTest.
- **P1** Test each vertical independently against Core. Deferred: per-vertical release testing; bundled modules are covered by tests/Feature/Phase14EcosystemTest.
- **P1** Test representative combinations: Retail+Manufacturing, Healthcare+Retail/Consignment, WMS+Healthcare, Food+WMS, Asset+Project, Library+Retail. Deferred: per-vertical release testing; these pairs run in tests/Feature/Phase14EcosystemTest.
- **ACG-08** Every vertical is independently installable and combinable. Deferred: independent installability is a property of the separately distributed `laravel-inventory-*` packages; the bundled modules are smoke-tested together by tests/Feature/Phase14EcosystemTest.
- **BLOCK-02 / P0** Verify/add external accounting service codes before enabling Manufacturing. Deferred: gates enabling the Manufacturing accounting path (fail-closed until then), not Core.
- **BLOCK-03 / P0** Verify/add external accounting service codes before enabling Food. Deferred: gates enabling the Food accounting path (fail-closed until then), not Core.
- **BLOCK-04 / P0** Verify Automotive accounting service-code coverage before enabling its bridge path. Deferred: gates the Automotive accounting path (fail-closed until then), not Core.
- **P0** Verify no vertical package writes tables owned by another package. Deferred: vertical-side half; bundled modules currently write Core tables only through Core models (e.g. item presets, `PolicyOverride`) — to be ruled on per vertical release.
- **P1 GATE-5** AC5-01–AC5-08 pass with both bridges disabled. Deferred: owned by the Retail vertical release; the bundled Retail AC suite passes with Null bridges and GATE-4 is now closed.
