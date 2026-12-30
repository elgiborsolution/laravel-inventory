# Accounting Bridge

Inventory Core does not own journals, accounts, fiscal periods, or any `acc_*`
table. Accounting is an optional synchronous bridge to
`elgibor-solution/laravel-accounting` and is disabled by default.

## Activation

Install the external package in the host application, publish the latest
Inventory configuration, set `inventory.accounting.enabled` to `true`, and run:

```bash
php artisan inventory:accounting:validate
```

When accounting is disabled, or the external package is absent, Core binds
`NullAccountingBridge`. Enabling accounting without installing its dependency
is reported as a deployment error by the validation command.

## Mapping rules

`inventory.accounting.service_code_map` is project-owned. A missing key fails
closed. An explicit `null` skips accounting for that Document Type. An array of
codes requires the caller to select one allowed code through
`DocumentData::$accountingServiceCode`.

Caller-owned revenue, VAT, cash, AR, and AP lines are supplied through
`DocumentData::$additionalJournalLines`. Core forwards them unchanged and only
adds inventory-derived cost lines. Every caller mapping key must begin with the
lowercase service-code prefix followed by `_`; Core never calculates tax.

## Transaction and reversal

Mappings (service code, role keys, caller key prefixes, and the credit side of
inbound journals) are validated inside the inventory transaction, so a mapping
error still rolls back the complete posting. The journal itself is posted only
**after the inventory transaction commits** (`afterCommit`), because the journal
may live on another connection and the inventory transaction may be retried on
deadlock. If the external call fails after commit, the document stays posted
without a journal: the failure is logged, stored in `inv_documents.accounting_error`
and `Events\AccountingSyncFailed` is dispatched (nothing is thrown, so other
after-commit callbacks still run). On success `accounting_journal_id` and
`accounting_synced_at` are stored. Retry with `php artisan inventory:accounting:sync`
or `Inventory::syncAccounting($documentId)` (outside a DB transaction). Posting is idempotent per
`(source_type, source_id)`: the bridge looks up an existing journal first and
returns it instead of posting a second one. Concurrent posters (the after-commit
post and `syncAccounting`) are serialized by a row lock on the inventory
document and re-check for an existing journal under that lock. `source_id` is sent as a string;
on PostgreSQL this requires a laravel-accounting release whose
`journal_entries.source_id` column is a string (not uuid). The journal lookup
uses `config('accounting.table_prefix')` (default `acc_`).

Inbound journals (`purchase_receipt`, `customer_return`, …) carry only the
inventory debit; the caller must supply the credit side (e.g. payable) in
`additionalJournalLines`, otherwise posting is rejected before any stock moves.

Reversal delegates to the external `JournalService::reverse()` after a read-only
lookup by the original Inventory Document's morph type and ID. Core stores no
external journal foreign key and owns no external schema. Since 4.2.0 a stock
reversal (`Inventory::reverse()`) does this after commit for its own reversal
document, and a gateway implementing `Contracts\FindsReversalJournal` makes the
retry idempotent. The original journal must be settled first (see
[Transfer and reversal](TRANSFER_REVERSAL.md#accounting)). Warehouse transfers
journal only between different inventory accounts
(`warehouse_inventory_accounts`, roles under `document_mapping_keys.warehouse_transfer`).

## Tenant context

Ambient tenancy remains owned by the host/external package. For integrations
that require an explicit payload field, configure
`inventory.accounting.tenant_payload_key` and pass the value through
`DocumentData::$tenantIdentity`.

With laravel-accounting 5.x in column tenancy mode (`ACCOUNTING_TENANCY_MODE=column`), the bridge's read-only
lookups (journal by source, reversal journal, service and mapping-key checks) are scoped to the current tenant from
laravel-support's `TenantResolver`, like the accounting package's own queries. Without a current tenant they fail
closed (`TenantRequiredException`).

Inventory tables are shared by all tenants in that mode, so each document records the accounting tenant it was created
under (`meta._accounting_context.accounting_tenant`). `inventory:accounting:sync` posts every pending document as its
recorded tenant (it can run with no tenant set), and the gateway refuses to post a document as any other tenant.
Reversals fail closed the same way: reversing a document recorded under another tenant throws before any stock change,
and a reversal whose original has a journal the current tenant cannot see records an error instead of being marked
synced without reversing that journal.
Documents created before this release have no recorded tenant: sync skips them, stores an `accounting_error` and exits
with failure; post them yourself under the right tenant (`TenantResolver::runAs($tenant, fn () =>
app(PostingEngine::class)->syncAccounting($id))`). With database-per-tenant (connection tenancy) each tenant has its own
inventory and accounting tables, so none of this applies and sync is unchanged.

## Compatibility audit

Re-audit the adapter whenever `elgibor-solution/laravel-accounting` changes its
major version. Verify `JournalService::journalByMapping()`, `reverse()`, returned
journal IDs, service catalog columns, and the read-only
`acc_journal_entries.source_type/source_id/is_reversal` lookup.

Audited against 4.x and 5.0 (CI runs the real-package tests against both). Under 5.0:

- Every service code and mapping key the bridge uses (`PURCHASE_CREDIT`, `SALES_*`, `SALES_RETURN`,
  `PURCHASE_RETURN`, `STOCK_ADJUSTMENT_*`, `STOCK_TRANSFER`, `<service>_inventory_d` /
  `_cogs_d` / `_inventory_k`) is still seeded under the same key. 5.0 seeds `STOCK_TRANSFER` with the dynamic
  lines `stock_transfer_inventory_d` / `stock_transfer_inventory_k`, which is what
  `document_mapping_keys.warehouse_transfer` needs.
- A mapping line without its own `account_id` posts to its account role's default account (`persediaan`,
  `beban_pokok_penjualan`, ...). The bridge resolves the role the same way, and `inventory:accounting:validate`
  warns about lines of the configured services that resolve to no account (map the role with
  `PUT account-roles/{role}` or `accounting:install`).
- Opt-in (`inventory.accounting.role_context.branch` / `.product`, env `INVENTORY_ACCOUNTING_SEND_BRANCH` /
  `INVENTORY_ACCOUNTING_SEND_PRODUCT`, both off by default; enable only when accounting branch / product ids are the
  inventory ids): `LaravelAccountingJournalGateway` adds the 5.x role-override context: `branch_id` = inventory organization id of the
  document's organization or its nearest `branch` ancestor (also stored on the journal), and `product_id` = item id on
  every line when the document has a single item (lines are aggregated per document, so mixed-item documents send no
  product). Map overrides with `PUT account-roles/{role}` + `scope_type=branch|product`, `scope_id` = that id. Keys a
  caller already set win; 4.x and custom gateways get the unchanged payload.
- A reversed journal gets status `reversed`; the bridge finds originals and reversals by `is_reversal` /
  `reversal_of_id`, so this does not change its behaviour. `reverse($id, $reason)` keeps the reversal date default.
- Inventory journals use the document's morph class as `source_type`, never one of 5.0's reserved values
  (`YEAR_END_CLOSING`, `MANUAL_JOURNAL`, `OPENING_BALANCE`), and send no `idempotency_key` (idempotency stays the
  bridge's source lookup under the document row lock).
- `accounting.journal.auto_post = false` makes 5.0 create drafts; keep it `true` for inventory journals, a draft
  cannot be reversed by an inventory reversal.


## Adjustment, count, and supplier return mappings

The aliases `purchase`, `sale`, `purchase_return`, and `sales_return` fall back to
Core's corresponding receipt/delivery/return service-code mappings when the alias
has no explicit mapping. Host-provided overrides still take precedence.

Adjustments/counts and supplier returns no longer use the generic outgoing COGS
pair. Configure **verified external mapping keys** under
`inventory.accounting.document_mapping_keys.<document_type>`. No external keys or
stock-count service codes are guessed by Core. For `stock_count`/`stock_opname`,
also configure `service_code_map` explicitly when accounting is enabled.

| Operation | Required roles when amount is positive |
|---|---|
| Positive adjustment / count gain | `inventory_debit`, `gain_credit` |
| Negative adjustment / count loss | `loss_debit`, `inventory_credit` |
| Supplier return | `payable_debit`, `inventory_credit`; `gain_credit` if refund exceeds book cost, otherwise `loss_debit` for the shortfall |

Each role maps to a complete external `mapping_key` string, prefixed by the
selected service code in lowercase. Configure the exact document type used,
including aliases. For example, for a host-verified `PURCHASE_RETURN` service:

```php
'document_mapping_keys' => [
    'supplier_return' => [
        'payable_debit' => 'purchase_return_ap_d',
        'inventory_credit' => 'purchase_return_inventory_k',
        'gain_credit' => 'purchase_return_gain_k',
        'loss_debit' => 'purchase_return_loss_d',
    ],
],
```

These example keys must exist in the host accounting catalog before use. Core
calculates the role amounts but does not create mappings/accounts. Supplier return
requires `transactionPrice` on every line; refund is quantity times net invoice
price. For 5 units with book cost 45000 and invoice price 50000, the payload is
AP debit 250000, inventory credit 225000, gain credit 25000. Tax reversal remains a
caller-owned additional line with any related payable adjustment. Do not send the
same Core-owned AP/inventory/gain/loss amounts again in `additionalJournalLines`.

A count can contain gain and loss lines; both pairs go into one journal payload.
A zero-variance count skips accounting. Missing roles or invalid keys fail posting
and roll back inventory. During upgrade, add these mappings before enabling the
affected operations; existing generic COGS mappings alone are insufficient.
Integration tests use the fake gateway; real accounting catalog compatibility and
balanced tax-inclusive journals must still be verified in the host environment.


## Contoh payload dan hasil gateway

Bridge memvalidasi mapping di dalam transaksi dan memposting jurnal setelah commit; controller memanggil
`Inventory::post()` dan tidak perlu membuat jurnal kedua. AccountingPostingData
membawa totalCost:string (desimal 6 digit sejak 4.0; sebelumnya float), direction:string, additionalJournalLines:array=[],
serviceCode:?string=null, tenantIdentity:mixed=null. Nilai biaya dihitung Core,
bukan dipercaya dari request pengguna.

Contoh input host untuk pembelian 10 @40000 tanpa pajak:

```php
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\Facades\Inventory;

$document = Inventory::post(new DocumentData(
    type: 'purchase_receipt', organizationId: 1, trxDate: '2026-10-08',
    externalId: 'PI-001', lines: [new LineData(1, 1, 1, 10, unitCost: 40000)],
    additionalJournalLines: [['mapping_key' => 'purchase_credit_ap_k', 'amount' => 400000]],
    tenantIdentity: 'tenant-1',
));
```

Dengan mapping PURCHASE_CREDIT, payload yang masuk ke `AccountingJournalGateway::post`
(kode mapping harus benar-benar tersedia pada sistem accounting host):

```json
{
  "service_code":"PURCHASE_CREDIT","trx_date":"2026-10-08",
  "source_type":"ESolution\\Inventory\\Models\\Document","source_id":1,
  "items":[
    {"mapping_key":"purchase_credit_ap_k","amount":400000},
    {"mapping_key":"purchase_credit_inventory_d","amount":400000}
  ]
}
```

Tenant dikirim sebagai argumen kedua; LaravelAccountingJournalGateway dapat
menambahkannya ke payload pada tenant_payload_key yang dikonfigurasi. Morph map
host dapat mengubah source_type. Gateway memanggil JournalService eksternal dan
mengembalikan ID jurnal berupa **string**, misalnya `"123"`, bukan model Document.
`Inventory::post()` tetap mengembalikan Document Core; ID jurnal tidak otomatis
menjadi atribut response Document.

| Kontrak / method | Input contoh | Hasil / efek |
|---|---|---|
| `AccountingBridge::post` | Document + AccountingPostingData | ?string ID jurnal; null pada Null bridge, mapping explicit null, atau count tanpa mutasi. |
| `AccountingBridge::reverse` | Document asal + reason:string | void; mencari jurnal asli lalu memanggil gateway reverse, tanpa efek jika tidak ditemukan. Reversal stok memakai jalur post setelah commit (sejak 4.2.0). |
| `AccountingJournalGateway::post` | array payload di atas, tenantIdentity=null | string ID, misalnya "123"; adaptor default mengharapkan journalByMapping mengembalikan objek ber-ID. |
| `findOriginalJournalId` | sourceType:string, sourceId:int/string | ?string, null jika belum ada jurnal non-reversal. |
| `reverse` | journalId:string, reason:string, tenantIdentity=null | void; hasil/retry ditentukan sistem accounting eksternal. |
| `FindsReversalJournal::findReversalJournalId` (opsional) | journalId:string | ?string ID jurnal reversal; dipakai agar retry reversal stok tidak membalik dua kali. |

Support service internal: `ServiceCodeResolver::resolve('purchase_receipt')`
menghasilkan `PURCHASE_CREDIT` pada config default; callerSelection opsional harus
diizinkan. `MappingKeyGuard::assertSafe($lines, 'PURCHASE_CREDIT')` -> void atau
AccountingMappingIncompleteException bila prefix/nilai tidak valid. Jangan memakai
mapping contoh sebagai jaminan keberadaan akun eksternal.

Contoh kegagalan: kode service hilang, mapping role return/gain/loss hilang, atau
`Accounting JournalService did not return a journal id.` Kesalahan mapping
membatalkan transaksi lokal; kegagalan panggilan eksternal setelah commit
dicatat di `accounting_error` dan dapat diulang dengan `php artisan inventory:accounting:sync`. Efek di sistem eksternal tetap memerlukan
jaminan transaksi/idempotency adaptor; retry aplikasi memakai externalId Core yang
sama. Paket ini tidak menjanjikan distributed rollback untuk layanan remote.
