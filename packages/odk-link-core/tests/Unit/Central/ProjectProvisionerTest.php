<?php

/*
 * C5 design, section 5 (L87, P22): an owner's project on ODK Central is made the first time it is asked for
 * and found again every time after, whatever went wrong in between. Nothing is deleted or recreated on ODK
 * Central, and no database transaction is held across a request. The name rules of `ProjectIdentity` replace
 * the four name cases of the old OdkProjectServiceTest: the 57-character rule is gone.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stats4sd\OdkLink\Core\Central\CentralFailure;
use Stats4sd\OdkLink\Core\Central\ProjectIdentity;
use Stats4sd\OdkLink\Core\Central\ProjectProvisioner;
use Stats4sd\OdkLink\Core\Central\RemoteProject;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\ProvisioningRefused;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

function ensureProject(?Team $owner): Project
{
    return app(ProjectProvisioner::class)->ensure($owner);
}

/** A project ODK Central holds for the owner, as a call that never recorded it would have left it. */
function projectLeftOnCentral(int $ownerKey, string $name = 'Synthetic Platform - Left Behind'): int
{
    return centralApi()->post('/projects', ['name' => $name, 'description' => app(ProjectIdentity::class)->description($ownerKey)])->json('id');
}

function expectRefused(Closure $call, string $reason): void
{
    expect($call)->toThrow(fn (ProvisioningRefused $refused) => expect($refused->reason())->toBe($reason));
}

beforeEach(function () {
    config()->set('app.name', 'Synthetic Platform');
    config()->set('odk-link.odk.platform_project_id', null);
    $this->central = (new FakeOdkCentral)->fake();
    $this->team = Team::factory()->create(['name' => 'Synthetic Team']);
});

describe('an owner\'s project', function () {
    it('creates the project on the first request and nothing on the second', function () {
        $first = ensureProject($this->team);
        $second = ensureProject($this->team);
        $sent = $this->central->requests();

        $onCentral = centralApi()->get("/projects/{$first->central_project_id}")->json();

        expect($first->central_project_id)->toBeInt()
            ->and($first->owner_id)->toBe($this->team->id)
            ->and($first->name)->toBe('Synthetic Platform - Synthetic Team')
            ->and($second->is($first))->toBeTrue()
            ->and($onCentral['name'])->toBe('Synthetic Platform - Synthetic Team')
            ->and($onCentral['description'])->toEndWith("\n" . app(ProjectIdentity::class)->marker($this->team->id))
            ->and($this->central->requests('POST', '/projects'))->toHaveCount(1)
            ->and($sent)->toBe([
                'POST /sessions',
                'GET /projects',
                'POST /projects',
                "GET /projects/{$first->central_project_id}",
            ])
            ->and(Project::query()->count())->toBe(1);
    });

    it('gives each owner its own project', function () {
        $other = Team::factory()->create(['name' => 'Another Synthetic Team']);

        $first = ensureProject($this->team);
        $second = ensureProject($other);

        expect($second->central_project_id)->not->toBe($first->central_project_id)
            ->and($second->name)->toBe('Synthetic Platform - Another Synthetic Team')
            ->and(centralApi()->get('/projects')->json())->toHaveCount(2);
    });

    it('adopts the project Central already has when the local write was lost', function (Closure $localRow) {
        $left = projectLeftOnCentral($this->team->id);
        $localRow($this->team);

        $project = ensureProject($this->team);

        expect($project->central_project_id)->toBe($left)
            ->and($project->name)->toBe('Synthetic Platform - Left Behind')
            ->and($this->central->requests('POST', '/projects'))->toHaveCount(1)
            ->and(Project::query()->count())->toBe(1);
    })->with([
        'the row was written before the crash' => [fn (Team $team) => Project::factory()->create(['owner_id' => $team->id])],
        'no row was written' => [fn () => null],
    ]);

    it('adopts the project Central made when the answer was lost, without a second POST', function () {
        $this->central->loseAnswerOf('POST', '/projects');

        $project = ensureProject($this->team);

        expect($project->central_project_id)->toBeInt()
            ->and($this->central->requests('POST', '/projects'))->toHaveCount(1)
            ->and($this->central->requests('GET', '/projects'))->toHaveCount(2)
            ->and(centralApi()->get('/projects')->json())->toHaveCount(1);
    });

    it('fails with the outcome unknown when a create was not answered and the project is not there, and the next call makes it', function (Closure $arrange) {
        $arrange($this->central);

        expect(fn () => ensureProject($this->team))
            ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->outcomeUnknown)->toBeTrue()
                ->and($failed->method)->toBe('POST')
                ->and($failed->path)->toBe('/projects'))
            ->and($this->central->requests('POST', '/projects'))->toHaveCount(1)
            ->and(Project::query()->sole()->central_project_id)->toBeNull();

        $project = ensureProject($this->team);

        expect($project->central_project_id)->toBeInt()
            ->and(centralApi()->get('/projects')->json())->toHaveCount(1)
            ->and(Project::query()->count())->toBe(1);
    })->with([
        'the create never arrived' => [fn (FakeOdkCentral $central) => $central->timeOutNext('POST', '/projects')],
        'the create was answered 503' => [fn (FakeOdkCentral $central) => $central->failNext('POST', '/projects', 503)],
        'the create arrived, and the read after it failed too' => [function (FakeOdkCentral $central) {
            $central->loseAnswerOf('POST', '/projects');
            $central->duringNext('POST', '/projects', fn () => $central->failNext('GET', '/projects', 500));
        }],
    ]);

    it('does not look for the project again after a create ODK Central refused', function () {
        $this->central->failNext('POST', '/projects', 403, 403.1, 'The authentication you provided does not have rights to perform that action.');

        expect(fn () => ensureProject($this->team))
            ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->failure)->toBe(CentralFailure::Forbidden))
            ->and($this->central->requests('GET', '/projects'))->toHaveCount(1);
    });

    it('uses the lowest id when ODK Central has more than one project for the owner, and deletes none', function () {
        $lowest = projectLeftOnCentral($this->team->id);
        $other = projectLeftOnCentral($this->team->id);
        Log::spy();

        $project = ensureProject($this->team);

        expect($project->central_project_id)->toBe($lowest)
            ->and(centralApi()->get('/projects')->json())->toHaveCount(2)
            ->and($this->central->requests('DELETE'))->toBe([]);

        Log::shouldHaveReceived('warning')->once()->with(
            'ODK Central has more than one project for an owner. The lowest id is used.',
            ['owner_key' => $this->team->id, 'used' => $lowest, 'unused' => [$other]],
        );
    });

    it('does not adopt the project of another owner or of another installation', function () {
        $otherOwners = projectLeftOnCentral($this->team->id + 1);
        $ownMarker = app(ProjectIdentity::class)->marker($this->team->id);
        config()->set('app.key', 'base64:' . base64_encode(str_repeat('b', 32)));

        $project = ensureProject($this->team);

        expect($project->central_project_id)->not->toBe($otherOwners)
            ->and(app(ProjectIdentity::class)->marker($this->team->id))->not->toBe($ownMarker)
            ->and($this->central->requests('POST', '/projects'))->toHaveCount(2);
    });

    it('refuses with project_missing_on_central, and makes no new project, when a recorded project is gone', function () {
        $project = ensureProject($this->team);
        centralApi()->delete("/projects/{$project->central_project_id}");

        expectRefused(fn () => ensureProject($this->team), 'project_missing_on_central');

        expect($this->central->requests('POST', '/projects'))->toHaveCount(1)
            ->and($project->refresh()->central_project_id)->not->toBeNull();
    });

    it('refuses with project_archived when the project is archived here, without asking ODK Central', function () {
        Project::factory()->provisioned()->archived()->create(['owner_id' => $this->team->id]);

        expectRefused(fn () => ensureProject($this->team), 'project_archived');

        expect($this->central->requests())->toBe([]);
    });

    it('refuses with project_archived when the project is archived on ODK Central', function (Closure $arrange) {
        $arrange($this->team);

        expectRefused(fn () => ensureProject($this->team), 'project_archived');

        expect($this->central->requests('POST', '/projects'))->toHaveCount(1);
    })->with([
        'a recorded project' => [function (Team $team) {
            $project = ensureProject($team);
            centralApi()->patch("/projects/{$project->central_project_id}", ['archived' => true]);
        }],
        'a project found by its marker' => [fn (Team $team) => centralApi()->patch('/projects/' . projectLeftOnCentral($team->id), ['archived' => true])],
    ]);

    it('refuses an inactive owner before anything is sent or written', function () {
        $this->team->update(['archived_at' => now()]);

        expect(fn () => ensureProject($this->team))->toThrow(OwnerInactive::class)
            ->and($this->central->requests())->toBe([])
            ->and(Project::query()->count())->toBe(0);
    });

    it('refuses with the precondition of the check, and writes nothing, when ODK Central is not configured', function () {
        config()->set('odk-link.odk.url', null);

        expect(fn () => ensureProject($this->team))
            ->toThrow(fn (MissingPrecondition $missing) => expect($missing->preconditionCode())->toBe('central.url'))
            ->and($this->central->requests())->toBe([])
            ->and(Project::query()->count())->toBe(0);
    });

    it('keeps the project\'s name when the owner is renamed', function () {
        $project = ensureProject($this->team);
        $this->team->update(['name' => 'Renamed Team']);

        ensureProject($this->team);

        expect($project->refresh()->name)->toBe('Synthetic Platform - Synthetic Team')
            ->and($this->central->requests('PATCH'))->toBe([]);
    });

    it('has no transaction open during any request', function () {
        $suiteLevel = DB::transactionLevel();
        $levels = [];
        $watch = function () use (&$levels) {
            $levels[] = DB::transactionLevel();
        };
        $this->central
            ->duringNext('POST', '/sessions', $watch)
            ->duringNext('GET', '/projects', $watch)
            ->duringNext('POST', '/projects', $watch)
            ->duringNext('GET', '/projects/*', $watch);

        ensureProject($this->team);
        ensureProject($this->team);

        expect($levels)->toBe(array_fill(0, 4, $suiteLevel));
    });
});

describe('the platform\'s project', function () {
    it('creates a project for template checks when none is configured', function () {
        $project = ensureProject(null);

        expect($project->owner_id)->toBeNull()
            ->and($project->owner_key)->toBe(0)
            ->and($project->name)->toBe('Synthetic Platform - template checks')
            ->and(centralApi()->get("/projects/{$project->central_project_id}")->json('description'))
            ->toEndWith("\n" . app(ProjectIdentity::class)->marker(0))
            ->and(ensureProject(null)->is($project))->toBeTrue()
            ->and($this->central->requests('POST', '/projects'))->toHaveCount(1);
    });

    it('adopts the configured platform project, with the name ODK Central has for it', function () {
        $this->central->hasProject(44, 'A Project Made By Hand');
        config()->set('odk-link.odk.platform_project_id', 44);

        $project = ensureProject(null);

        expect($project->central_project_id)->toBe(44)
            ->and($project->name)->toBe('A Project Made By Hand')
            ->and($this->central->requests('POST', '/projects'))->toBe([])
            ->and($this->central->requests('GET', '/projects'))->toBe([]);
    });

    it('refuses with the central.platform_project precondition when the configured project cannot be used', function (Closure $arrange, string $message) {
        config()->set('odk-link.odk.platform_project_id', 44);
        $arrange($this->central, $this->team);

        expect(fn () => ensureProject(null))
            ->toThrow(function (MissingPrecondition $missing) use ($message) {
                expect($missing->preconditionCode())->toBe('central.platform_project')
                    ->and($missing->getMessage())->toStartWith($message);
            })
            ->and($this->central->requests('POST', '/projects'))->toBe([])
            ->and(Project::query()->where('owner_key', 0)->value('central_project_id'))->toBeNull();
    })->with([
        'ODK Central has no such project' => [fn () => null, 'ODK_PLATFORM_PROJECT_ID is 44, and the platform\'s account finds no such project on ODK Central.'],
        'it is already an owner\'s project' => [
            function (FakeOdkCentral $central, Team $team) {
                $central->hasProject(44);
                Project::factory()->create(['owner_id' => $team->id, 'central_project_id' => 44]);
            },
            'ODK_PLATFORM_PROJECT_ID is 44, which is already the project of an owner.',
        ],
    ]);

    it('does not use the configured platform project for an owner', function () {
        $this->central->hasProject(44);
        config()->set('odk-link.odk.platform_project_id', 44);

        expect(ensureProject($this->team)->central_project_id)->not->toBe(44);
    });
});

// Replaces OdkProjectServiceTest's four "createProject …" name cases.
describe('the name and the marker of a project', function () {
    it('names a project after the platform and the owner', function () {
        expect(app(ProjectIdentity::class)->name($this->team))->toBe('Synthetic Platform - Synthetic Team')
            ->and(app(ProjectIdentity::class)->name(null))->toBe('Synthetic Platform - template checks');
    });

    it('uses odk.project_prefix in place of the application name when it is set', function (mixed $prefix, string $expected) {
        config()->set('odk-link.odk.project_prefix', $prefix);

        expect(app(ProjectIdentity::class)->name($this->team))->toBe($expected);
    })->with([
        'set' => ['SP', 'SP - Synthetic Team'],
        'set with spaces around it' => ['  SP ', 'SP - Synthetic Team'],
        'blank' => ['  ', 'Synthetic Platform - Synthetic Team'],
        'not set' => [null, 'Synthetic Platform - Synthetic Team'],
    ]);

    it('keeps a name longer than the old 57 characters whole, and cuts one at 255', function () {
        $sixty = str_repeat('a', 60);
        $long = str_repeat('é', 300);

        expect(app(ProjectIdentity::class)->name(new Team(['name' => $sixty])))->toBe("Synthetic Platform - {$sixty}")
            ->and(mb_strlen(app(ProjectIdentity::class)->name(new Team(['name' => $long]))))->toBe(255);
    });

    it('marks a project with a value only this installation can compute for that owner', function () {
        $identity = app(ProjectIdentity::class);
        $marker = $identity->marker(12);

        expect($marker)->toMatch('/^odk-link:[0-9a-f]{20}$/')
            ->toBe('odk-link:' . substr(hash_hmac('sha256', 'project|12', config('app.key')), 0, 20))
            ->not->toBe($identity->marker(13))
            ->not->toBe($identity->marker(0))
            ->and(last(explode("\n", $identity->description(12))))->toBe($marker);

        config()->set('app.key', 'base64:' . base64_encode(str_repeat('b', 32)));

        expect($identity->marker(12))->not->toBe($marker);
    });

    it('recognises its marker wherever an administrator left it in the description, and nothing else', function (?string $description, bool $marked) {
        $description = $description === null ? null : str_replace('{marker}', app(ProjectIdentity::class)->marker(12), $description);

        expect(app(ProjectIdentity::class)->isMarked(new RemoteProject(8, 'Any', $description, false), 12))->toBe($marked);
    })->with([
        'as the last line' => ["Managed by the platform.\n{marker}", true],
        'with a note added after it' => ["{marker}\nDo not delete. Ask the data team.", true],
        'no description' => [null, false],
        'another description' => ['A project made by hand.', false],
        'a marker cut short' => ['odk-link:0000', false],
    ]);
});
