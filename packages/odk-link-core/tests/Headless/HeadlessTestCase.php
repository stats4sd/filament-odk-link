<?php

namespace Stats4sd\OdkLink\Core\Tests\Headless;

use Maatwebsite\Excel\ExcelServiceProvider;
use Orchestra\Testbench\TestCase;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;
use Stats4sd\OdkLink\Core\OdkLinkCoreServiceProvider;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\RegistersTestMigrationPaths;

class HeadlessTestCase extends TestCase
{
    use RegistersTestMigrationPaths;

    public function ignorePackageDiscoveriesFrom(): array
    {
        return ['*'];
    }

    protected function getPackageProviders($app): array
    {
        return [ExcelServiceProvider::class, MediaLibraryServiceProvider::class, OdkLinkCoreServiceProvider::class];
    }

    public function getEnvironmentSetUp($app): void
    {
        $this->registerTestMigrationPaths($app);
        config()->set('odk-link.models.form_owner', Team::class);
        config()->set('odk-link.models.user_model', User::class);
        config()->set('odk-link.odk.url', '');
    }
}
