<?php

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ReferenceUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Stats4sd\OdkLink\Core\Models\Project;
use Tests\Central\Support\CentralExchanges;
use Tests\Central\Support\CentralSandbox;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/**
 * Opt-in suite against a real ODK Central (`vendor/bin/pest --testsuite=Central`), on the MySQL test database.
 * Each test gets an authenticated sandbox as `$this->central`, the package pointed at the same server with the
 * sandbox's project prefix, and `$this->exchanges`, the requests it sent. Every project the test or the
 * package created is deleted afterwards, including after a failed test.
 */
pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->group('central')
    ->beforeEach(function () {
        if (! CentralSandbox::isConfigured()) {
            $this->markTestSkipped('Set ODK_E2E_URL, ODK_E2E_USERNAME and ODK_E2E_PASSWORD to run the Central scenario suite.');
        }

        $this->central = CentralSandbox::fromEnvironment();
        $this->central->configurePackage();
        $this->exchanges = CentralExchanges::listen($this->central, env('ODK_E2E_RECORD_DIR'));
        $this->central->authenticate();
    })
    ->afterEach(function () {
        if (! isset($this->central) || ! $this->central->isAuthenticated()) {
            return;
        }

        foreach (Project::query()->whereNotNull('central_project_id')->pluck('central_project_id') as $projectId) {
            $this->central->track((int) $projectId);
        }

        $this->central->deleteCreatedProjects();
        $this->central->endSession();
    })
    ->in('Central');

/**
 * The seeded platform admin: `Super Admin` and the `roles.xlsform-admin` role, a member of the
 * Reference Team.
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

/**
 * The one skip message for an expectation whose subject is not there yet. It names the finding or
 * ledger ids and the Part C milestone (or C2a stage) that restores the test, so the restore list of a
 * milestone is `grep -rn "restoreIn('7a'" tests`.
 */
function restoreIn(string $milestone, string $ids, string $what): string
{
    return "{$ids} – restore in {$milestone}: {$what}";
}
