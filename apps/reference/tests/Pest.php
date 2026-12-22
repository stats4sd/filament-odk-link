<?php

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ReferenceUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Central\Support\CentralSandbox;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/**
 * Opt-in suite against a real ODK Central (`vendor/bin/pest --testsuite=Central`). No database.
 * Each test gets an authenticated sandbox and every project it created is deleted afterwards.
 */
pest()->extend(TestCase::class)
    ->group('central')
    ->beforeEach(function () {
        if (! CentralSandbox::isConfigured()) {
            $this->markTestSkipped('Set ODK_E2E_URL, ODK_E2E_USERNAME and ODK_E2E_PASSWORD to run the Central scenario suite.');
        }

        $this->central = CentralSandbox::fromEnvironment();
        $this->central->authenticate();
    })
    ->afterEach(function () {
        if (! isset($this->central) || ! $this->central->isAuthenticated()) {
            return;
        }

        $this->central->deleteCreatedProjects();
        $this->central->endSession();
    })
    ->in('Central');

/**
 * The seeded platform admin: both roles the package relies on, a member of the
 * Reference Team, with the Platform row the admin resources expect.
 */
function seededAdmin(): User
{
    return seededUser(ReferenceUsersSeeder::PlatformAdminEmail);
}

/**
 * One of the four seeded permission profiles, by the email constants on ReferenceUsersSeeder.
 */
function seededUser(string $email): User
{
    test()->seed(DatabaseSeeder::class);

    return User::query()->where('email', $email)->sole();
}
