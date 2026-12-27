<?php

namespace ESolution\Inventory\Tests;

use ESolution\Inventory\InventoryServiceProvider;
use ESolution\InventoryProject\ProjectServiceProvider;

abstract class ProjectTestCase extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [\ElgiborSolution\Support\SupportServiceProvider::class, InventoryServiceProvider::class, ProjectServiceProvider::class];
    }
}
