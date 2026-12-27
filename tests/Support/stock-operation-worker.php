<?php

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\ReversalRequest;
use ESolution\Inventory\DTO\TransferData;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Tests\TestCase;

if (! getenv('INVENTORY_TEST_DATABASE')) {
    throw new RuntimeException('Worker requires an isolated real test database.');
}

final class StockOperationWorker extends TestCase
{
    public function bootWorker(): void
    {
        parent::setUp();
    }

    public function placeholder(): void {}
}

$worker = new StockOperationWorker('placeholder');
$cacheFiles = [];
foreach (['APP_SERVICES_CACHE', 'APP_PACKAGES_CACHE'] as $cacheVariable) {
    $path = 'bootstrap/cache/inventory-worker-' . getmypid() . '-' . $cacheVariable . '.php';
    putenv($cacheVariable . '=' . $path);
    $_ENV[$cacheVariable] = $path;
    $cacheFiles[] = dirname(__DIR__, 2) . '/vendor/orchestra/testbench-core/laravel/' . $path;
}
register_shutdown_function(function () use ($cacheFiles): void {
    foreach ($cacheFiles as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
});
$worker->bootWorker();
if (getenv('INVENTORY_WORKER_REAL_PACKAGES')) {
    ESolution\Inventory\Tests\Support\RealApprovalFixture::boot(app());
}
$manager = app(InventoryManager::class);
if ($readyFile = getenv('INVENTORY_WORKER_READY')) {
    touch($readyFile);
}
if (getenv('INVENTORY_WORKER_DB_JOURNALS')) {
    $gateway = new ESolution\Inventory\Tests\Fakes\DatabaseAccountingJournalGateway();
    app()->instance(ESolution\Inventory\Contracts\AccountingJournalGateway::class, $gateway);
    app()->instance(ESolution\Inventory\Contracts\AccountingBridge::class, new ESolution\Inventory\Bridges\ExternalAccountingBridge(
        $gateway,
        app(ESolution\Inventory\Bridges\Support\ServiceCodeResolver::class),
        app(ESolution\Inventory\Bridges\Support\MappingKeyGuard::class),
    ));
    app()->forgetInstance(ESolution\Inventory\Services\PostingEngine::class);
    app()->forgetInstance(InventoryManager::class);
    $manager = app(InventoryManager::class);
}
if (getenv('INVENTORY_WORKER_RESERVATION_POLICY')) {
    config(['inventory.policies.negative_stock.applies_to' => ['goods_issue', 'reservation']]);
}
if (getenv('INVENTORY_WORKER_NUMBERING')) {
    config(['inventory.numbering.enabled' => true]);
}
if ($mode = getenv('INVENTORY_WORKER_NEGATIVE_STOCK')) {
    config(['inventory.policies.negative_stock.mode' => $mode]);
}
try {
    // Arguments use "a:b" pairs where an operation needs two values.
    [$first, $second] = array_pad(explode(':', (string) $argv[2], 2), 2, null);
    $document = match ($argv[1]) {
        'reverse' => $manager->reverse(new ReversalRequest((int) $first, 'Concurrent cancellation')),
        'serial-transfer' => $manager->transfer(new TransferData(1, 2, '2026-09-30', 'SN-TR-' . $first, [new LineData(1, 1, 1, 1, serialId: (int) $first)])),
        'serial-issue' => $manager->post(new DocumentData('goods_issue', 1, '2026-09-30', [new LineData(1, 1, 1, 1, serialId: (int) $first)], externalId: 'SN-GI-' . $first)),
        'reverse-key' => $manager->reverse(new ReversalRequest((int) $first, 'Concurrent cancellation ' . $second, (string) $second)),
        'kit-transfer' => $manager->transfer(new TransferData(1, 2, '2026-09-30', (string) $first, [new LineData(10, 1, 1, (float) $second)])),
        'kit' => $manager->post(new DocumentData('goods_issue', 1, '2026-09-30', [new LineData(10, 1, 1, (float) $second)], externalId: $first)),
        'issue' => $manager->post(new DocumentData('goods_issue', 1, '2026-09-30', [new LineData(1, 1, 1, (float) $second)], externalId: $first)),
        'consume' => $manager->consume((int) $first, 3, (string) $second),
        'resume' => $manager->resumeApproved((int) $first),
        // "item:ok" posts an unnumbered receipt of that item; "item:bad" fails after drawing its number (unknown UOM).
        'numbered' => $manager->post(new DocumentData('purchase_receipt', 1, '2026-09-30', [new LineData((int) $first, $second === 'bad' ? 99 : 1, 1, 1, unitCost: 10)])),
        'submit' => $manager->post(new DocumentData('purchase_receipt', 1, '2026-09-30', [new LineData(1, 1, 1, 2, unitCost: 10)], externalId: $first)),
        'approved-callback' => (function () use ($first): object {
            // The real approval package's status callback (EloquentStateDriver) as delivered by its WorkflowEngine.
            app('ESolution\\ApprovalFlow\\Contracts\\ApprovableStateDriver')
                ->setStatus((new ESolution\Inventory\Models\Document())->getMorphClass(), (string) $first, 'approved');

            return (object) ['id' => (int) $first];
        })(),
        'reserve' => $manager->reserve(1, (float) $second, 1, 'App\\Models\\SalesOrder', (string) $first),
        'lock' => $manager->lock(1, 'warehouse', 1, (float) $second, $first),
        'sync' => (object) ['id' => $manager->syncAccounting((int) $first)],
        default => $manager->transfer(new TransferData(1, 2, '2026-09-30', $argv[2], [new LineData(1, 1, 1, 3)])),
    };
    echo json_encode(['id' => $document->id], JSON_THROW_ON_ERROR);
} catch (DomainException $exception) {
    echo json_encode(['rejected' => $exception->getMessage()], JSON_THROW_ON_ERROR);
}
