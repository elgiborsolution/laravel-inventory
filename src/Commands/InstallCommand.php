<?php

namespace ESolution\Inventory\Commands;

use ElgiborSolution\Support\Console\InstallsPackage;
use Illuminate\Console\Command;

final class InstallCommand extends Command
{
    use InstallsPackage;

    protected $signature = 'inventory:install {--force : Overwrite already published files}';

    protected $description = 'Publish the Inventory config and print the next setup steps';

    public function handle(): int
    {
        $this->publishTags(['inventory-config']);
        $this->nextSteps([
            'php artisan migrate (migrations are loaded from the package)',
            'php artisan inventory:validate-config',
            'Activate modules as needed: php artisan vendor:publish --tag=inventory-<module>-config, then migrate (see php artisan inventory:modules)',
        ]);

        return self::SUCCESS;
    }
}
