<?php

namespace Stats4sd\OdkLink\Core\Commands;

use Illuminate\Console\Command;
use Stats4sd\OdkLink\Core\Host\HostConfiguration;
use Stats4sd\OdkLink\Core\Operations\Operations;

class CloseExpiredOperationsCommand extends Command
{
    protected $signature = 'odk-link:close-expired-operations';

    protected $description = 'Close operations whose worker or dispatch was lost, so they end as failed and release their lock.';

    public function handle(Operations $operations): int
    {
        HostConfiguration::assertValid();

        $closed = $operations->closeExpired();

        $this->components->info("Closed {$closed} expired " . ($closed === 1 ? 'operation' : 'operations') . '.');

        return self::SUCCESS;
    }
}
