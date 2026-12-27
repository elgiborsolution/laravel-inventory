<?php

namespace ESolution\Inventory\Tests;

use ESolution\Inventory\InventoryServiceProvider;
use ESolution\InventoryManufacturing\ManufacturingServiceProvider;

abstract class ManufacturingTestCase extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [\ElgiborSolution\Support\SupportServiceProvider::class, InventoryServiceProvider::class, ManufacturingServiceProvider::class];
    }
}
