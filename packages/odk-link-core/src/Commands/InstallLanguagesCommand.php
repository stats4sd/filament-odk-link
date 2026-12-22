<?php

namespace Stats4sd\OdkLink\Core\Commands;

use Illuminate\Console\Command;
use Stats4sd\OdkLink\Core\Actions\InstallLanguages;
use Stats4sd\OdkLink\Core\Host\HostConfiguration;

class InstallLanguagesCommand extends Command
{
    protected $signature = 'odk-link:install-languages {--refresh-names : Also reset the name of every installed language to the name in the source list}';

    protected $description = 'Install the reference languages (ISO 639-1 plus odk-link.languages.additional). Safe to run again.';

    public function handle(InstallLanguages $installLanguages): int
    {
        HostConfiguration::assertValid();

        $result = $installLanguages->handle((bool) $this->option('refresh-names'));

        $this->components->info("Installed {$result['installed']} languages" . ($this->option('refresh-names') ? " and renamed {$result['renamed']}." : '.'));

        return self::SUCCESS;
    }
}
