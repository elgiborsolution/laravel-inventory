<?php

use ESolution\Inventory\InventoryServiceProvider;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Support\ApprovalPackageInspector;

test('inventory documents are registered as approvable types when approval-flow is installed', function (): void {
    app()->instance(ApprovalPackageInspector::class, new ApprovalPackageInspector(true));
    config(['approval-flow.approvable_types' => ['purchase-order' => 'App\\Models\\PurchaseOrder']]);

    (new InventoryServiceProvider(app()))->registerApprovableTypes();

    // Keyed by the type the approval bridge submits; host entries are kept.
    expect(config('approval-flow.approvable_types'))->toBe([
        'purchase-order' => 'App\\Models\\PurchaseOrder',
        (new Document())->getMorphClass() => ['model' => Document::class, 'tenant_column' => 'organization_id'],
    ]);
});

test('approvable types are not registered without approval-flow or when disabled', function (bool $installed, bool $enabled): void {
    app()->instance(ApprovalPackageInspector::class, new ApprovalPackageInspector($installed));
    config(['approval-flow.approvable_types' => [], 'inventory.approval.register_approvable_types' => $enabled]);

    (new InventoryServiceProvider(app()))->registerApprovableTypes();

    expect(config('approval-flow.approvable_types'))->toBe([]);
})->with([[false, true], [true, false]]);
