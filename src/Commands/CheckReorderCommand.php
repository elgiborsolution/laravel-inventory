<?php

namespace ESolution\Inventory\Commands;

use ESolution\Inventory\Services\ReorderService;
use Illuminate\Console\Command;

final class CheckReorderCommand extends Command
{
    protected $signature = 'inventory:reorder:check';

    protected $description = 'Open (deduplicated) reorder notifications for items at or below their reorder point';

    public function handle(ReorderService $reorder): int
    {
        $this->info(count($reorder->check()) . ' reorder notification(s) opened.');

        return self::SUCCESS;
    }
}
