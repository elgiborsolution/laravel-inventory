<?php

use ESolution\Inventory\Enums\DocumentStatus;
use ESolution\Inventory\Models\AuditTrail;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\Item;
use ESolution\Inventory\Models\PolicyOverride;
use ESolution\Inventory\Services\ConfigurationDepthResolver;
use ESolution\Inventory\Services\CostingMethodResolver;
use Illuminate\Support\Facades\DB;
use ESolution\Inventory\Services\PolicyEngine;
use ESolution\Inventory\Services\WorkflowEngine;

beforeEach(function (): void {
    $this->installInventorySchema();
});

it('resolves registered policy before configuration fallback', function (): void {
    config()->set('inventory.policies.posting.enabled', false);
    $policies = app(PolicyEngine::class);

    expect($policies->evaluate('posting'))->toBeFalse();

    $policies->register('posting', fn(): bool => true);

    expect($policies->evaluate('posting'))->toBeTrue();
});

it('persists valid workflow transitions and rejects invalid transitions', function (): void {
    $document = Document::create([
        'document_type' => 'purchase_receipt',
        'organization_id' => 1,
        'source_type' => 'test',
        'trx_date' => '2026-08-31',
        'status' => DocumentStatus::DRAFT,
    ]);
    $workflow = app(WorkflowEngine::class);
    $workflow->transition($document, DocumentStatus::SUBMITTED, ['type' => 'user', 'id' => '10']);

    expect($document->refresh()->status)->toBe(DocumentStatus::SUBMITTED)
        ->and(AuditTrail::query()->where('document_id', $document->getKey())->count())->toBe(1);

    expect(fn() => $workflow->transition($document, DocumentStatus::REVERSED))
        ->toThrow(DomainException::class, 'Invalid document transition');
});

it('resolves warehouse and rack costing scopes deterministically', function (): void {
    $resolver = app(ConfigurationDepthResolver::class);

    config()->set('inventory.costing.scope', 'warehouse');
    expect($resolver->costingScope(1, 10))->toBe(['warehouse', 1]);

    config()->set('inventory.costing.scope', 'rack');
    expect($resolver->costingScope(1, 10))->toBe(['rack', 10])
        ->and(fn() => $resolver->costingScope(1))->toThrow(DomainException::class);
});

it('runs transition hooks only for their registered document type', function (): void {
    $calls = 0;
    $workflow = app(WorkflowEngine::class);
    $workflow->onTransition('purchase_receipt', function () use (&$calls): void {
        ++$calls;
    });
    $document = Document::create([
        'document_type' => 'purchase_receipt',
        'organization_id' => 1,
        'source_type' => 'test',
        'trx_date' => '2026-08-31',
        'status' => DocumentStatus::DRAFT,
    ]);

    $workflow->transition($document, DocumentStatus::SUBMITTED);

    expect($calls)->toBe(1);
});

it('resolves costing by item and location with item+location, item, location, item column, config precedence', function (): void {
    DB::table('inv_storage_locations')->insert([
        ['id' => 10, 'organization_id' => 1, 'type' => 'rack', 'code' => 'R-10', 'name' => 'R10', 'created_at' => now(), 'updated_at' => now()],
        ['id' => 11, 'organization_id' => 1, 'type' => 'rack', 'code' => 'R-11', 'name' => 'R11', 'created_at' => now(), 'updated_at' => now()],
    ]);
    $resolver = app(CostingMethodResolver::class);
    $item = Item::query()->findOrFail(1);
    $override = fn(?int $itemId, ?int $locationId, string $method) => PolicyOverride::create([
        'policy_type' => 'costing', 'item_id' => $itemId, 'location_id' => $locationId, 'value' => ['method' => $method],
    ]);

    config(['inventory.costing.default_method' => 'fifo']);
    expect($resolver->resolve($item, 10))->toBe('fifo');
    $item->forceFill(['costing_method' => 'moving_average'])->save();
    expect($resolver->resolve($item, 10))->toBe('moving_average');
    $override(null, 10, 'weighted_average');
    expect($resolver->resolve($item, 10))->toBe('weighted_average')
        ->and($resolver->resolve($item, 11))->toBe('moving_average');
    $override(1, null, 'fifo');
    expect($resolver->resolve($item, 10))->toBe('fifo')
        ->and($resolver->resolve($item))->toBe('fifo');
    $override(1, 10, 'moving_average');
    expect($resolver->resolve($item, 10))->toBe('moving_average')
        ->and($resolver->resolve($item, 11))->toBe('fifo');

    $item->forceFill(['costing_method' => 'lifo'])->save();
    PolicyOverride::query()->delete();
    expect(fn() => $resolver->resolve($item))->toThrow(DomainException::class, 'Unsupported costing method');
});

it('posts with the costing method resolved for the line location', function (): void {
    DB::table('inv_storage_locations')->insert([
        'id' => 10, 'organization_id' => 1, 'type' => 'rack', 'code' => 'R-10', 'name' => 'R10', 'created_at' => now(), 'updated_at' => now(),
    ]);
    config(['inventory.costing.scope' => 'rack']);
    PolicyOverride::create(['policy_type' => 'costing', 'item_id' => 1, 'location_id' => 10, 'value' => ['method' => 'moving_average']]);
    $this->postReceipt(10, 40000, externalId: 'PREC-1', locationId: 10);
    $this->postReceipt(10, 50000, externalId: 'PREC-2', locationId: 10);
    $this->postIssue(5, externalId: 'PREC-GI', locationId: 10);

    // Moving average 45000; FIFO would have taken 5 @ 40000.
    expect((float) DB::table('inv_stock_ledgers')->where('direction', 'out')->sum('amount'))->toBe(225000.0);
});
