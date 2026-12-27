<?php

namespace ESolution\Inventory;

use ESolution\Inventory\Bridges\ExternalAccountingBridge;
use ESolution\Inventory\Bridges\ExternalApprovalBridge;
use ESolution\Inventory\Bridges\LaravelAccountingJournalGateway;
use ESolution\Inventory\Bridges\LaravelApprovalWorkflowGateway;
use ESolution\Inventory\Bridges\NullAccountingBridge;
use ESolution\Inventory\Bridges\NullApprovalBridge;
use ESolution\Inventory\Commands\ListModulesCommand;
use ESolution\Inventory\Commands\ValidateAccountingCommand;
use ESolution\Inventory\Commands\ValidateApprovalCommand;
use ESolution\Inventory\Commands\ValidateConfigurationCommand;
use ESolution\Inventory\Contracts\AccountingBridge;
use ESolution\Inventory\Contracts\AccountingJournalGateway;
use ESolution\Inventory\Contracts\ApprovalBridge;
use ESolution\Inventory\Contracts\ApprovalWorkflowGateway;
use ESolution\Inventory\Contracts\DocumentTypeRegistry;
use ESolution\Inventory\Contracts\MovementPolicyRegistry;
use ESolution\Inventory\Enums\DocumentStatus;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Observers\DocumentApprovalObserver;
use ESolution\Inventory\Services\ConfigurationDepthResolver;
use ESolution\Inventory\Services\InMemoryDocumentTypeRegistry;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Services\MovementPolicyManager;
use ESolution\Inventory\Services\PolicyEngine;
use ESolution\Inventory\Services\PostingEngine;
use ESolution\Inventory\Services\ReservationService;
use ESolution\Inventory\Services\ResumeApprovedDocument;
use ESolution\Inventory\Services\StockAvailabilityService;
use ESolution\Inventory\Services\StockCardManager;
use ESolution\Inventory\Services\TrackingPolicy;
use ESolution\Inventory\Services\TransferReversalService;
use ESolution\Inventory\Services\WorkflowEngine;
use ESolution\Inventory\Support\ApprovalPackageInspector;
use ESolution\Inventory\Support\DocumentTypeDefinition;
use ESolution\Inventory\Support\ModuleCatalog;
use Illuminate\Support\Arr;
use Illuminate\Support\ServiceProvider;

final class InventoryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/inventory.php', 'inventory');
        $this->mergeNestedDefaults();

        $this->app->singleton(AccountingJournalGateway::class, LaravelAccountingJournalGateway::class);
        $this->app->singleton(AccountingBridge::class, function ($app): AccountingBridge {
            $enabled = (bool) config('inventory.accounting.enabled', false);
            $installed = class_exists('ESolution\\LaravelAccounting\\Services\\JournalService');

            return $enabled && $installed
                ? $app->make(ExternalAccountingBridge::class)
                : $app->make(NullAccountingBridge::class);
        });
        $this->app->singleton(ApprovalWorkflowGateway::class, LaravelApprovalWorkflowGateway::class);
        $this->app->singleton(ApprovalBridge::class, function ($app): ApprovalBridge {
            $installed = $app->make(ApprovalPackageInspector::class)->installed();

            return $installed
                ? $app->make(ExternalApprovalBridge::class)
                : $app->make(NullApprovalBridge::class);
        });

        $this->app->singleton(DocumentTypeRegistry::class, function (): DocumentTypeRegistry {
            $registry = new InMemoryDocumentTypeRegistry();

            foreach ([
                'purchase_receipt', 'customer_return', 'positive_adjustment', 'production_receipt',
                'recipe_receipt', 'purchase', 'sales_return',
            ] as $type) {
                $registry->register($type, new DocumentTypeDefinition('in'));
            }

            foreach ([
                'goods_issue', 'sales_delivery', 'supplier_return', 'negative_adjustment', 'scrap',
                'production_consumption', 'recipe_consumption', 'work_order_parts_issue', 'sale',
                'purchase_return',
            ] as $type) {
                $registry->register($type, new DocumentTypeDefinition('out'));
            }

            foreach (['stock_count', 'stock_opname'] as $type) {
                $registry->register($type, new DocumentTypeDefinition('none', costing: true));
            }

            return $registry;
        });
        $this->app->singleton(MovementPolicyRegistry::class, MovementPolicyManager::class);
        $this->app->singleton(\ESolution\Inventory\Contracts\ItemRepository::class, \ESolution\Inventory\Repositories\EloquentItemRepository::class);
        $this->app->singleton(\ESolution\Inventory\Contracts\LedgerRepository::class, \ESolution\Inventory\Repositories\EloquentLedgerRepository::class);
        $this->app->singleton(\ESolution\Inventory\Contracts\ReservationRepository::class, \ESolution\Inventory\Repositories\EloquentReservationRepository::class);

        $this->app->singleton(ConfigurationDepthResolver::class);
        $this->app->singleton(PolicyEngine::class);
        $this->app->singleton(WorkflowEngine::class, function (): WorkflowEngine {
            $workflow = new WorkflowEngine();
            // A rejected or cancelled reversal is terminal and frees its original for a new reversal request.
            $workflow->onTransition('reversal', function (Document $document, string $from, string $to): void {
                if ($to === DocumentStatus::CANCELLED->value) {
                    TransferReversalService::releaseCancelledReversal($document);
                }
            });

            return $workflow;
        });
        $this->app->singleton(StockCardManager::class);
        $this->app->singleton(TrackingPolicy::class);
        $this->app->singleton(StockAvailabilityService::class);
        $this->app->singleton(\ESolution\Inventory\Services\StockLockService::class);
        $this->app->singleton(\ESolution\Inventory\Services\CostingMethodResolver::class);
        $this->app->singleton(ReservationService::class);
        $this->app->singleton(PostingEngine::class);
        $this->app->singleton(ResumeApprovedDocument::class);
        $this->app->singleton(InventoryManager::class);
        $this->app->alias(InventoryManager::class, 'inventory.manager');

        foreach (ModuleCatalog::all() as $name => $module) {
            if (is_file($this->app->configPath('inventory-' . $name . '.php'))) {
                $this->app->register($module['provider']);
            }
        }
    }

    /**
     * laravel-approval-flow only writes status to allow-listed models: register inventory documents
     * under the type the approval bridge submits (Document::getMorphClass()).
     */
    public function registerApprovableTypes(): void
    {
        if (! (bool) config('inventory.approval.register_approvable_types', true)
            || ! $this->app->make(ApprovalPackageInspector::class)->installed()) {
            return;
        }
        config(['approval-flow.approvable_types' => (array) config('approval-flow.approvable_types', [])
            + [(new Document())->getMorphClass() => ['model' => Document::class, 'tenant_column' => 'organization_id']]]);
    }

    /**
     * mergeConfigFrom() merges top-level keys only, so a config published before a release lacks that
     * release's nested keys. Fill those from the package defaults; a key the host set (even to null) wins.
     */
    private function mergeNestedDefaults(): void
    {
        if ($this->app->configurationIsCached()) {
            return;
        }
        $defaults = require __DIR__ . '/../config/inventory.php';
        $config = (array) $this->app['config']->get('inventory', []);
        foreach (['accounting.service_code_map.warehouse_transfer', 'accounting.warehouse_inventory_accounts', 'numbering.default'] as $key) {
            if (! Arr::has($config, $key)) {
                $this->app['config']->set('inventory.' . $key, Arr::get($defaults, $key));
            }
        }
    }

    public function boot(): void
    {
        Document::observe(DocumentApprovalObserver::class);
        $this->registerApprovableTypes();

        $this->publishes([
            __DIR__ . '/../config/inventory.php' => config_path('inventory.php'),
        ], ['inventory-config', 'inventory-core-config']);

        $this->publishes([
            __DIR__ . '/../database/migrations' => database_path('migrations'),
        ], 'inventory-migrations');

        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        // Publishing must be available before the optional provider is activated.
        foreach (ModuleCatalog::all() as $name => $module) {
            $this->publishes([
                $module['config'] => config_path('inventory-' . $name . '.php'),
            ], 'inventory-' . $name . '-config');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                ValidateAccountingCommand::class,
                \ESolution\Inventory\Commands\SyncAccountingCommand::class,
                \ESolution\Inventory\Commands\CheckReorderCommand::class,
                ValidateApprovalCommand::class,
                ValidateConfigurationCommand::class,
                ListModulesCommand::class,
                \ESolution\Inventory\Commands\InstallCommand::class,
            ]);
        }
    }
}
