<?php

namespace ESolution\Inventory\Tests;

use ESolution\Inventory\InventoryServiceProvider;
use ESolution\Inventory\Tests\Concerns\BuildsInventoryScenario;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use BuildsInventoryScenario;

    // Pest 1 forwards unknown fluent calls to the test case. Newer Pest versions
    // implement todo() themselves; keep unfinished criteria incomplete on both.
    public function todo(string $reason = ''): void
    {
        $this->markTestIncomplete($reason);
    }

    protected function getPackageProviders($app): array
    {
        return [\ElgiborSolution\Support\SupportServiceProvider::class, InventoryServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $database = getenv('INVENTORY_TEST_DATABASE');
        if ($database !== false && $database !== '') {
            if (! preg_match('/^inventory_test_[a-z0-9_]+$/', $database)) {
                throw new \RuntimeException('Real-database tests require an isolated inventory_test_* database.');
            }
            $app['config']->set('database.default', 'testing');
            $pgsql = getenv('INVENTORY_TEST_DRIVER') === 'pgsql';
            $app['config']->set('database.connections.testing', [
                'driver' => $pgsql ? 'pgsql' : 'mysql', 'host' => getenv('INVENTORY_TEST_HOST') ?: '127.0.0.1',
                'port' => getenv('INVENTORY_TEST_PORT') ?: ($pgsql ? '5432' : '3306'), 'database' => $database,
                'username' => getenv('INVENTORY_TEST_USER') ?: 'root',
                'password' => getenv('INVENTORY_TEST_PASSWORD') ?: '',
                'prefix' => getenv('INVENTORY_TEST_PREFIX') ?: '',
            ] + ($pgsql
                ? ['charset' => 'utf8', 'search_path' => 'public', 'sslmode' => 'disable']
                : ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => true]));

            return;
        }
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }
}
