<?php

return [
    'organization' => ['levels' => ['holding' => false, 'company' => false, 'business_unit' => false, 'branch' => true, 'outlet' => false, 'department' => false, 'warehouse' => true]],
    'storage' => ['levels' => ['warehouse' => true, 'zone' => false, 'aisle' => false, 'rack' => true, 'shelf' => false, 'bin' => false, 'pallet' => false]],
    // Per item/location overrides: inv_policy_overrides rows with policy_type "costing" and value {"method": ...}.
    // weighted_average.basis: "period" (inventory calendar period, else calendar month) or "batch" (open layers).
    'costing' => ['default_method' => 'fifo', 'scope' => 'warehouse', 'negative_stock_cost' => 'last_known', 'weighted_average' => ['basis' => 'period']],
    'inventory_model' => ['default' => 'standard'],
    // Bundle/Kit (item_type "kit"): receiving a kit explodes it into component receipts only when enabled.
    'kits' => ['explode_on_receipt' => false],
    'idempotency' => ['mode' => 'return_existing'],
    'policies' => [
        'posting' => ['enabled' => true],
        // Add "reservation" to applies_to when backorders must be rejected at reservation time.
        'negative_stock' => ['mode' => 'block', 'applies_to' => ['goods_issue']],
        'certificate' => ['enabled' => false, 'categories' => []],
        // Outbound document types that may not consume stock reserved for another source.
        'reservation' => ['enabled' => true, 'protect_on' => ['goods_issue', 'sales_delivery', 'sale', 'work_order_parts_issue']],
    ],
    'accounting' => [
        'enabled' => false,
        'connection' => null,
        'tenant_payload_key' => null,
        // Verified host mapping keys for adjustment/count/return journal roles.
        'document_mapping_keys' => [],
        'service_code_map' => [
            'purchase_receipt' => 'PURCHASE_CREDIT',
            'goods_issue' => ['SALES_CASH', 'SALES_CASH_VAT', 'SALES_CREDIT', 'SALES_CREDIT_VAT'],
            'sales_delivery' => ['SALES_CASH', 'SALES_CASH_VAT', 'SALES_CREDIT', 'SALES_CREDIT_VAT'],
            'customer_return' => 'SALES_RETURN',
            'supplier_return' => 'PURCHASE_RETURN',
            'positive_adjustment' => 'STOCK_ADJUSTMENT_PLUS',
            'negative_adjustment' => 'STOCK_ADJUSTMENT_MINUS',
            'warehouse_transfer.intra_company' => null,
            'warehouse_transfer.cross_company' => 'STOCK_TRANSFER',
            // Inter-account warehouse transfers (TransferReversalService) post with this service.
            'warehouse_transfer' => 'STOCK_TRANSFER',
        ],
        // Warehouse id => inventory account id ('default' for the rest). A transfer journals only when the
        // source and destination resolve to different accounts; mapping keys: document_mapping_keys.warehouse_transfer.
        'warehouse_inventory_accounts' => [],
        // laravel-accounting 5.x only: send branch_id (the document's organization or nearest `branch` ancestor) /
        // product_id (single-item documents) for branch / product scoped account-role overrides. These are inventory
        // ids: enable only when your accounting branch / product ids are the same ids. A caller's own value wins.
        'role_context' => [
            'branch' => env('INVENTORY_ACCOUNTING_SEND_BRANCH', false),
            'product' => env('INVENTORY_ACCOUNTING_SEND_PRODUCT', false),
        ],
    ],
    'approval' => [
        // Add inventory documents to approval-flow.approvable_types when approval-flow is installed.
        'register_approvable_types' => true,
        'rejection_status_map' => [],
    ],
    'events' => ['after_commit' => true],
    // Document numbers (inv_documents.document_no) from laravel-support's Sequence, gapless per organization: drawn
    // inside the posting transaction, so a rollback releases the number. Only for documents posted without
    // DocumentData::$documentNo (a caller's number is stored as given). Off by default: enabling it makes postings of
    // one type and organization wait for each other's commit on the counter row. Formats per document type
    // (`<type> => format`), else `default`; tokens {YEAR} {YY} {MONTH} {DAY} (trx_date), {SEQ}/{SEQ:n}, {TYPE}
    // (upper-case type code, max 32 chars). Needs the elgibor_sequences table (php artisan migrate).
    'numbering' => [
        'enabled' => false,
        'default' => '{TYPE}/{YEAR}/{MONTH}/{SEQ:4}',
        'purchase_receipt' => 'GR/{YEAR}/{MONTH}/{SEQ:4}',
        'goods_issue' => 'GI/{YEAR}/{MONTH}/{SEQ:4}',
        'sales_delivery' => 'DO/{YEAR}/{MONTH}/{SEQ:4}',
        'positive_adjustment' => 'ADJ-IN/{YEAR}/{MONTH}/{SEQ:4}',
        'negative_adjustment' => 'ADJ-OUT/{YEAR}/{MONTH}/{SEQ:4}',
        'stock_count' => 'SC/{YEAR}/{MONTH}/{SEQ:4}',
        'stock_opname' => 'SO/{YEAR}/{MONTH}/{SEQ:4}',
        'warehouse_transfer' => 'TRF/{YEAR}/{MONTH}/{SEQ:4}',
        'reversal' => 'REV/{YEAR}/{MONTH}/{SEQ:4}',
    ],
];
