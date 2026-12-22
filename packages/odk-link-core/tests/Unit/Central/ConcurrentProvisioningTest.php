<?php

/*
 * C5 design, sections 5.1, 5.3 and 7 (L87, P22), across two database connections. The rest of the suite proves
 * provisioning with sequential calls. This file proves what only two connections can: that a second caller
 * waits for the first and is refused when the wait is too long, and that the unique key and the guarded update
 * still leave one project per owner when the lock is lost.
 *
 * It runs outside the suite's wrapping transaction and deletes every row it commits. No threads, no child
 * processes and no sleeps: the second connection acts from inside a request of the first, and the only wait is
 * a one-second wait for the named lock. The second half of the file is the same for the shared app user.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stats4sd\OdkLink\Core\Central\AppUserProvisioner;
use Stats4sd\OdkLink\Core\Central\ProjectProvisioner;
use Stats4sd\OdkLink\Core\Enums\AppUserScope;
use Stats4sd\OdkLink\Core\Exceptions\ProvisioningRefused;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Support\ProvisioningLock;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;
use Stats4sd\OdkLink\Core\Tests\Support\WithoutWrappingTransaction;

uses(WithoutWrappingTransaction::class);

/** Runs the closure as a second request would: every query on the other connection. */
function asSecondRequest(Closure $work): mixed
{
    DB::setDefaultConnection(IMPORT_SECOND_CONNECTION);

    try {
        return $work();
    } finally {
        DB::setDefaultConnection(test()->firstConnection);
    }
}

/** The shipped lock, giving up after one second instead of after a request's timeout. */
function waitOneSecondForProvisioning(): void
{
    app()->bind(ProvisioningLock::class, fn () => new class extends ProvisioningLock
    {
        protected function waitSeconds(): int
        {
            return 1;
        }
    });
}

/** What is left when the lock is lost: a connection that dropped, or a database that has no named locks. */
function loseTheProvisioningLock(): void
{
    app()->bind(ProvisioningLock::class, fn () => new class extends ProvisioningLock
    {
        public function hold(int $ownerKey, Closure $work): mixed
        {
            return $work();
        }
    });
}

beforeEach(function () {
    openSecondConnection();
    config()->set('odk-link.odk.platform_project_id', null);
    $this->central = (new FakeOdkCentral)->fake();
    $this->team = Team::factory()->create(['name' => 'Synthetic Team']);
});

afterEach(function () {
    deleteCommittedRows();
});

it('refuses with provisioning_busy while another request holds the owner\'s lock, and sends nothing', function () {
    waitOneSecondForProvisioning();
    $lock = app(ProvisioningLock::class);
    $name = $lock->name(DB::connection(), $this->team->id);
    $held = DB::connection(IMPORT_SECOND_CONNECTION)->selectOne('select GET_LOCK(?, 0) as held', [$name]);

    try {
        expect((int) $held->held)->toBe(1)
            ->and(fn () => app(ProjectProvisioner::class)->ensure($this->team))
            ->toThrow(fn (ProvisioningRefused $refused) => expect($refused->reason())->toBe('provisioning_busy'))
            ->and($this->central->requests())->toBe([])
            ->and(Project::query()->count())->toBe(0);
    } finally {
        DB::connection(IMPORT_SECOND_CONNECTION)->selectOne('select RELEASE_LOCK(?) as released', [$name]);
    }

    expect(app(ProjectProvisioner::class)->ensure($this->team)->central_project_id)->toBeInt();
});

it('holds the lock of one owner only, and frees it when the work ends or throws', function () {
    waitOneSecondForProvisioning();
    $lock = app(ProvisioningLock::class);
    $other = Team::factory()->create();
    $isFree = fn (int $ownerKey): bool => (int) DB::connection(IMPORT_SECOND_CONNECTION)
        ->selectOne('select IS_FREE_LOCK(?) as free', [$lock->name(DB::connection(), $ownerKey)])->free === 1;

    $during = $lock->hold($this->team->id, fn () => [$isFree($this->team->id), $isFree($other->id), $isFree(0)]);

    expect($during)->toBe([false, true, true])
        ->and($isFree($this->team->id))->toBeTrue()
        ->and(fn () => $lock->hold($this->team->id, fn () => throw new RuntimeException('The work failed.')))->toThrow(RuntimeException::class)
        ->and($isFree($this->team->id))->toBeTrue();
});

it('can be taken again by the request that holds it', function () {
    waitOneSecondForProvisioning();
    $lock = app(ProvisioningLock::class);

    $inner = $lock->hold($this->team->id, fn () => $lock->hold($this->team->id, fn () => 'the inner work ran'));

    expect($inner)->toBe('the inner work ran');
});

it('makes a second first caller wait: it finds the first caller\'s project and creates none', function () {
    waitOneSecondForProvisioning();
    $secondCaller = null;
    $this->central->duringNext('POST', '/projects', function () use (&$secondCaller) {
        try {
            asSecondRequest(fn () => app(ProjectProvisioner::class)->ensure(Team::query()->findOrFail($this->team->id)));
        } catch (ProvisioningRefused $refused) {
            $secondCaller = $refused->reason();
        }
    });

    $project = app(ProjectProvisioner::class)->ensure($this->team);

    expect($secondCaller)->toBe('provisioning_busy')
        ->and($this->central->requests('POST', '/projects'))->toHaveCount(1)
        ->and(asSecondRequest(fn () => app(ProjectProvisioner::class)->ensure(Team::query()->findOrFail($this->team->id)))->only(['id', 'central_project_id']))
        ->toBe($project->only(['id', 'central_project_id']))
        ->and(Project::query()->count())->toBe(1);
});

it('lets two first callers converge on one project', function () {
    loseTheProvisioningLock();
    Log::spy();
    $other = null;
    $this->central->duringNext('POST', '/projects', function () use (&$other) {
        $other = asSecondRequest(fn () => app(ProjectProvisioner::class)->ensure(Team::query()->findOrFail($this->team->id)));
    });

    $project = app(ProjectProvisioner::class)->ensure($this->team);

    $onCentral = array_column(centralApi()->get('/projects')->json(), 'id');
    $unused = array_values(array_diff($onCentral, [$other->central_project_id]));

    expect($project->central_project_id)->toBe($other->central_project_id)
        ->and($project->getKey())->toBe($other->getKey())
        ->and(Project::query()->count())->toBe(1)
        // Both created one: the guarded update let one win, and nothing was deleted on ODK Central.
        ->and($onCentral)->toHaveCount(2)
        ->and($this->central->requests('DELETE'))->toBe([]);

    Log::shouldHaveReceived('warning')->once()->with(
        'An ODK Central project was created for an owner that already had one. It is left unused.',
        ['owner_key' => $this->team->id, 'used' => $other->central_project_id, 'unused' => $unused[0]],
    );
});

it('makes a second first caller for the shared app user wait: it finds the first caller\'s and creates none', function () {
    waitOneSecondForProvisioning();
    $project = app(ProjectProvisioner::class)->ensure($this->team);
    $secondCaller = null;
    $this->central->duringNext('POST', '/projects/*/app-users', function () use (&$secondCaller) {
        try {
            asSecondRequest(fn () => app(AppUserProvisioner::class)->shared(Team::query()->findOrFail($this->team->id)));
        } catch (ProvisioningRefused $refused) {
            $secondCaller = $refused->reason();
        }
    });

    $appUser = app(AppUserProvisioner::class)->shared($this->team);

    expect($secondCaller)->toBe('provisioning_busy')
        ->and($this->central->requests('POST', '/projects/*/app-users'))->toHaveCount(1)
        ->and(asSecondRequest(fn () => app(AppUserProvisioner::class)->shared(Team::query()->findOrFail($this->team->id)))->only(['id', 'central_id']))
        ->toBe($appUser->only(['id', 'central_id']))
        ->and(AppUser::query()->count())->toBe(1)
        ->and(centralApi()->get("/projects/{$project->central_project_id}/app-users")->json())->toHaveCount(1);
});

it('lets two first callers converge on one shared app user', function () {
    loseTheProvisioningLock();
    $project = app(ProjectProvisioner::class)->ensure($this->team);
    Log::spy();
    $other = null;
    $this->central->duringNext('POST', '/projects/*/app-users', function () use (&$other) {
        $other = asSecondRequest(fn () => app(AppUserProvisioner::class)->shared(Team::query()->findOrFail($this->team->id)));
    });

    $appUser = app(AppUserProvisioner::class)->shared($this->team);

    $onCentral = array_column(centralApi()->get("/projects/{$project->central_project_id}/app-users")->json(), 'id');
    $unused = array_values(array_diff($onCentral, [$other->central_id]));

    expect($appUser->getKey())->toBe($other->getKey())
        ->and($appUser->central_id)->toBe($other->central_id)
        ->and($appUser->token)->toBe($other->token)
        // One live shared row: the unique key let one insert win, and the guarded update one app user.
        ->and(AppUser::query()->where('scope', AppUserScope::Owner)->count())->toBe(1)
        // Both created one on ODK Central. Nothing was deleted there: the unused one reaches no form.
        ->and($onCentral)->toHaveCount(2)
        ->and($this->central->requests('DELETE'))->toBe([]);

    Log::shouldHaveReceived('warning')->once()->with(
        'An ODK Central app user was created for a row that already had one. It is left unused.',
        ['central_project_id' => $project->central_project_id, 'used' => $other->central_id, 'unused' => $unused[0]],
    );
});
