<?php

namespace ESolution\Inventory\Tests\Support;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Wires the REAL optional packages (CI "Optional packages" job) into a Testbench app. */
// Also the approver resolver for the fixture step (duck-typed: the interface is absent when the package is not installed).
final class RealApprovalFixture
{
    public static function packagesInstalled(): bool
    {
        return class_exists('ESolution\\LaravelAccounting\\AccountingServiceProvider')
            && class_exists('ESolution\\ApprovalFlow\\ApprovalFlowServiceProvider');
    }

    public static function boot(Application $app): void
    {
        config([
            'approval-flow.default_status_field' => 'approval_status',
            'approval-flow.enforce_service_auth' => false,
            'approval-flow.default_mode' => 'regular',
            'approval-flow.approver_resolvers' => ['fixture' => self::class],
        ]);
        $app->register('ESolution\\LaravelAccounting\\AccountingServiceProvider');
        $app->register('ESolution\\ApprovalFlow\\ApprovalFlowServiceProvider');
        // approval-flow publishes its migrations instead of loading them.
        $app['migrator']->path(dirname((string) (new \ReflectionClass('ESolution\\ApprovalFlow\\ApprovalFlowServiceProvider'))->getFileName(), 2) . '/database/migrations');
    }

    public static function seedAccounting(): void
    {
        $now = now();
        $category = (string) Str::uuid();
        DB::table('acc_account_categories')->insert(['id' => $category, 'type' => 'asset', 'category_code' => 'FIX', 'category_name' => 'Fixture', 'report_type' => 'BS', 'created_at' => $now, 'updated_at' => $now]);
        $accounts = [];
        foreach (['inventory' => '1300', 'ap' => '2100'] as $name => $code) {
            $accounts[$name] = (string) Str::uuid();
            DB::table('acc_accounts')->insert(['id' => $accounts[$name], 'category_id' => $category, 'code' => $code, 'name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        }
        $service = (string) Str::uuid();
        DB::table('acc_services')->insert(['id' => $service, 'service_code' => 'PURCHASE_CREDIT', 'service_name' => 'Purchase credit', 'module_name' => 'inventory', 'created_at' => $now, 'updated_at' => $now]);
        foreach ([['purchase_credit_inventory_d', 'D', 'inventory'], ['purchase_credit_ap_k', 'K', 'ap']] as [$key, $position, $account]) {
            DB::table('acc_service_accounts')->insert(['id' => (string) Str::uuid(), 'service_id' => $service, 'mapping_key' => $key, 'mapping_name' => $key, 'position' => $position, 'account_id' => $accounts[$account], 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public static function requireApprovalFor(string $module): void
    {
        $now = now();
        $workflow = (string) Str::uuid();
        DB::table('approval_workflows')->insert(['id' => $workflow, 'slug' => 'inv-' . $module, 'name' => 'Inventory', 'status' => 'active', 'rejection_target' => 'draft', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('approval_workflow_steps')->insert(['id' => (string) Str::uuid(), 'workflow_id' => $workflow, 'order' => 1, 'name' => 'Manager', 'resolver_key' => 'fixture', 'approval_type' => 'any', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('approval_rules')->insert(['id' => (string) Str::uuid(), 'module' => $module, 'slug' => 'inv-' . $module, 'name' => 'Inventory', 'condition_type' => 'action', 'conditions' => json_encode(['action' => 'create']), 'workflow_id' => $workflow, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    }

    /** Approve or reject the single pending task through the real WorkflowEngine. */
    public static function actOnPendingTask(string $action): void
    {
        $task = (string) DB::table('approval_tasks')->where('state', 'pending')->value('id');
        app('ESolution\\ApprovalFlow\\Services\\WorkflowEngine')->{$action}($task, 'fixture');
    }

    public function resolve(array $params, ?string $tenantId = null): array
    {
        return [['type' => 'user', 'id' => 'fixture-approver']];
    }
}
