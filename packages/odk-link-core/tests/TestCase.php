<?php

namespace Stats4sd\OdkLink\Core\Tests;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Http;
use Maatwebsite\Excel\ExcelServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;
use Stats4sd\OdkLink\Core\OdkLinkCoreServiceProvider;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\RegistersTestMigrationPaths;

class TestCase extends Orchestra
{
    use RegistersTestMigrationPaths;

    protected function setUp(): void
    {
        parent::setUp();

        // No test reaches a server: a request nothing fakes fails the test.
        Http::preventStrayRequests();

        // Static state of the owner double: every test starts with teams that receive every template.
        Team::$receives = null;
        Team::$askedToReceive = [];

        Factory::guessFactoryNamesUsing(
            static fn (string $modelName) => 'Stats4sd\\OdkLink\\Core\\Database\\Factories\\' . class_basename($modelName) . 'Factory'
        );
    }

    protected function getPackageProviders($app): array
    {
        return [
            ExcelServiceProvider::class,
            MediaLibraryServiceProvider::class,
            OdkLinkCoreServiceProvider::class,
        ];
    }

    public function getEnvironmentSetUp($app): void
    {
        $this->registerTestMigrationPaths($app);

        // A fresh vendor/ has no testbench skeleton .env, so pin a key for the tests that encrypt (app user tokens).
        config()->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));

        // The package does not ship the form-owner / user models — point them
        // at the lightweight test doubles in tests/Models.
        config()->set('odk-link.models.form_owner', Team::class);
        config()->set('odk-link.models.user_model', User::class);

        // A configured ODK Central for the transport tests, which fake the HTTP layer (FakeOdkCentral).
        config()->set('odk-link.odk.url', 'https://odk.test');
        config()->set('odk-link.odk.username', 'platform@odk.test');
        config()->set('odk-link.odk.password', 'secret');
        config()->set('odk-link.odk.platform_project_id', 1);
    }
}
