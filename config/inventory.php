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
    ],
    'approval' => [
        // Add inventory documents to approval-flow.approvable_types when approval-flow is installed.
        'register_approvable_types' => true,
        'rejection_status_map' => [],
    ],
    'events' => ['after_commit' => true],
];
