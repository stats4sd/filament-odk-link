<?php

use App\Models\Team;
use Database\Seeders\ReferenceUsersSeeder;
use Stats4sd\OdkLink\Core\Actions\CreateEnumeratorAppUser;
use Stats4sd\OdkLink\Core\Actions\EnsureAppUser;
use Stats4sd\OdkLink\Core\Actions\ReadAppUserCredential;
use Stats4sd\OdkLink\Core\Actions\RevokeAppUser;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\Project;
use Tests\Support\FakedCentral;

/*
 * A team's access to ODK Central in this app, on the four seeded profiles: who may give the Reference Team
 * its shared app user, make an enumerator's, revoke one and read a credential. For the Reference Team the
 * manager is the allowed actor, the member the denied one, and the panel admin another team's user; the
 * platform admin sees every team's access and changes none (the read-only admin pattern, D27–28).
 *
 * ODK Central is faked by this app's own `FakedCentral`.
 */

beforeEach(function () {
    $this->central = FakedCentral::install();
});

function teamWithAccess(): Team
{
    return Team::query()->where('name', ReferenceUsersSeeder::ReferenceTeam)->sole();
}

/** Whether the closure ran, or the package refused the actor. */
function mayChangeAccess(Closure $attempt): bool
{
    try {
        $attempt();

        return true;
    } catch (AccessDenied) {
        return false;
    }
}

dataset('profiles that change the Reference Team\'s access', [
    // The read-only admin pattern: a member of the team, and still not allowed to change its access.
    'the platform admin' => [ReferenceUsersSeeder::PlatformAdminEmail, false],
    'a panel admin, of another team' => [ReferenceUsersSeeder::PanelAdminEmail, false],
    'the team\'s manager' => [ReferenceUsersSeeder::TeamManagerEmail, true],
    'a team member' => [ReferenceUsersSeeder::TeamMemberEmail, false],
]);

it('lets the team\'s manager, and nobody else, give the team its shared app user', function (string $email, bool $expected) {
    $user = seededUser($email);
    $team = teamWithAccess();

    $may = mayChangeAccess(fn () => app(EnsureAppUser::class)->handle(Actor::user($user), $team));

    expect($may)->toBe($expected)
        ->and(AppUser::query()->count())->toBe($expected ? 1 : 0)
        ->and(Project::query()->count())->toBe($expected ? 1 : 0)
        ->and($this->central->appUsers())->toHaveCount($expected ? 1 : 0)
        // A refused actor reaches ODK Central with nothing, not even a sign-in.
        ->and($this->central->requests() === [])->toBe(! $expected);
})->with('profiles that change the Reference Team\'s access');

it('lets the team\'s manager, and nobody else, make an enumerator\'s app user', function (string $email, bool $expected) {
    $user = seededUser($email);
    $team = teamWithAccess();

    $may = mayChangeAccess(fn () => app(CreateEnumeratorAppUser::class)->handle(Actor::user($user), $team, 'Synthetic Enumerator'));

    expect($may)->toBe($expected)
        ->and(AppUser::query()->pluck('display_name')->all())->toBe($expected ? ['Synthetic Enumerator'] : [])
        ->and(array_column($this->central->appUsers(), 'displayName'))->toBe($expected ? ['Synthetic Enumerator'] : [])
        ->and($this->central->requests() === [])->toBe(! $expected);
})->with('profiles that change the Reference Team\'s access');

it('lets the team\'s manager, and nobody else, revoke an app user of the team', function (string $email, bool $expected) {
    $user = seededUser($email);
    $appUser = app(CreateEnumeratorAppUser::class)->handle(Actor::system('reference test'), teamWithAccess(), 'Synthetic Enumerator');

    $may = mayChangeAccess(fn () => app(RevokeAppUser::class)->handle(Actor::user($user), $appUser));

    expect($may)->toBe($expected)
        ->and($appUser->refresh()->revoked_at !== null)->toBe($expected)
        ->and($this->central->appUsers())->toHaveCount($expected ? 0 : 1)
        ->and($this->central->requests('DELETE'))->toHaveCount($expected ? 1 : 0);
})->with('profiles that change the Reference Team\'s access');

it('does not let a team\'s manager touch the access of another team', function () {
    $manager = seededUser(ReferenceUsersSeeder::TeamManagerEmail);
    $secondTeam = Team::query()->where('name', ReferenceUsersSeeder::SecondTeam)->sole();
    $theirs = app(CreateEnumeratorAppUser::class)->handle(Actor::system('reference test'), $secondTeam, 'Synthetic Enumerator');
    $sent = count($this->central->requests());

    $may = [
        'ensure' => mayChangeAccess(fn () => app(EnsureAppUser::class)->handle(Actor::user($manager), $secondTeam)),
        'create' => mayChangeAccess(fn () => app(CreateEnumeratorAppUser::class)->handle(Actor::user($manager), $secondTeam, 'Another Enumerator')),
        'revoke' => mayChangeAccess(fn () => app(RevokeAppUser::class)->handle(Actor::user($manager), $theirs)),
        'read' => mayChangeAccess(fn () => app(ReadAppUserCredential::class)->handle(Actor::user($manager), $theirs)),
    ];

    expect($may)->toBe(['ensure' => false, 'create' => false, 'revoke' => false, 'read' => false])
        ->and($this->central->requests())->toHaveCount($sent)
        ->and($theirs->refresh()->revoked_at)->toBeNull();
});

it('lets everyone who may view the team\'s content read a credential, and gives it the address of the faked server', function (string $email) {
    $user = seededUser($email);
    $appUser = app(EnsureAppUser::class)->handle(Actor::system('reference test'), teamWithAccess());
    $onCentral = $this->central->appUsers()[0];

    $credential = app(ReadAppUserCredential::class)->handle(Actor::user($user), $appUser);

    expect($credential->serverUrl())->toBe(FakedCentral::Url."/v1/key/{$onCentral['token']}/projects/{$onCentral['projectId']}")
        ->and($credential->collectSettings()['project']['name'])->toBe($appUser->project->name);
})->with([
    'the platform admin, who changes nothing' => [ReferenceUsersSeeder::PlatformAdminEmail],
    'a panel admin, of another team' => [ReferenceUsersSeeder::PanelAdminEmail],
    'the team\'s manager' => [ReferenceUsersSeeder::TeamManagerEmail],
    'a team member' => [ReferenceUsersSeeder::TeamMemberEmail],
]);
