<?php

namespace Stats4sd\OdkLink\Core\Commands;

use Illuminate\Console\Command;
use Stats4sd\OdkLink\Core\Host\HostConfiguration;
use Stats4sd\OdkLink\Core\Host\HostEnvironment;
use Stats4sd\OdkLink\Core\Host\Precondition;

class CheckCommand extends Command
{
    protected $signature = 'odk-link:check';

    protected $description = 'Check that the host is set up for ODK Link: configuration, tables, languages, ODK Central, queue and storage.';

    public function handle(): int
    {
        $problems = [...HostConfiguration::problems(), ...HostEnvironment::problems()];

        foreach ($problems as $problem) {
            $this->line(($problem->isError() ? '<error>ERROR</error>' : '<comment>WARNING</comment>') . " [{$problem->code}] {$problem->message}");
        }

        $errors = count(array_filter($problems, fn (Precondition $problem) => $problem->isError()));
        $warnings = count($problems) - $errors;

        if ($errors > 0) {
            $this->components->error("ODK Link is not ready: {$errors} errors, {$warnings} warnings.");

            return self::FAILURE;
        }

        $this->components->info("ODK Link is ready ({$warnings} warnings).");

        return self::SUCCESS;
    }
}
