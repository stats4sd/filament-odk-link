<?php

/*
 * C5 design, sections 2 and 6.3: the only way an app user's token leaves the model. Viewing an owner's app
 * users is enough to read a credential; nothing is asked of ODK Central.
 */

use Stats4sd\OdkLink\Core\Actions\ReadAppUserCredential;
use Stats4sd\OdkLink\Core\Actions\RevokeAppUser;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\AppUserCredential;
use Stats4sd\OdkLink\Core\Exceptions\AppUserRefused;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;

function readCredential(AppUser $appUser): AppUserCredential
{
    return app(ReadAppUserCredential::class)->handle(accessActor(), $appUser);
}

beforeEach(function () {
    config()->set('odk-link.odk.platform_project_id', null);
    $this->central = (new FakeOdkCentral)->fake();
    $this->team = Team::factory()->create(['name' => 'Synthetic Team']);
    $this->project = projectOnCentral($this->team);
});

it('is guarded as a view of the app user', function () {
    $appUser = finishedAppUser($this->project);

    expectGuarded(
        fn (Actor $by) => app(ReadAppUserCredential::class)->handle($by, $appUser),
        Ability::AppUsersManage,
        $appUser,
        Access::View,
    );
});

it('lets a user who may only view the owner\'s app users read a credential', function () {
    $appUser = finishedAppUser($this->project);
    $viewer = User::create(['name' => 'Viewing admin']);
    GrantTable::install()->grant($viewer, Ability::AppUsersManage, Access::View, $this->team);

    expect(app(ReadAppUserCredential::class)->handle(Actor::user($viewer), $appUser))->toBeInstanceOf(AppUserCredential::class);
});

it('gives the server address that carries the token, and the settings ODK Collect reads', function () {
    config()->set('odk-link.odk.url', 'https://odk.test/v1/');
    $appUser = finishedAppUser($this->project, 'Synthetic Enumerator');
    $token = $appUser->token;

    $sent = centralRequestsDuring($this->central, function () use (&$credential, $appUser) {
        $credential = readCredential($appUser);
    });

    $serverUrl = "https://odk.test/v1/key/{$token}/projects/{$this->project->central_project_id}";
    $settings = json_decode((string) gzuncompress((string) base64_decode($credential->qrPayload(), true)), true);

    expect($sent)->toBe([])
        ->and($credential->serverUrl())->toBe($serverUrl)
        ->and($credential->displayName)->toBe('Synthetic Enumerator')
        ->and($credential->projectName)->toBe($this->project->name)
        ->and($credential->collectSettings()['general'])->toBe(['server_url' => $serverUrl])
        ->and($credential->collectSettings()['project'])->toBe(['name' => $this->project->name])
        ->and($settings)->toBe(['general' => ['server_url' => $serverUrl], 'project' => ['name' => $this->project->name], 'admin' => []])
        ->and(gzuncompress((string) base64_decode($credential->qrPayload(), true)))->toContain('"admin":{}');
});

it('has no JSON or string form that would carry the token', function () {
    $credential = readCredential(finishedAppUser($this->project));

    expect($credential)->not->toBeInstanceOf(JsonSerializable::class)
        ->and($credential)->not->toBeInstanceOf(Stringable::class)
        ->and(json_encode($credential))->toBe(json_encode(['projectName' => $this->project->name, 'displayName' => 'Synthetic Enumerator']));
});

it('refuses with not_available once the app user is revoked', function () {
    $appUser = finishedAppUser($this->project);
    app(RevokeAppUser::class)->handle(accessActor(), $appUser);

    expect(fn () => readCredential($appUser))
        ->toThrow(fn (AppUserRefused $refused) => expect($refused->reason())->toBe('not_available'));
});

it('refuses with not_available for an app user that is not finished', function (Closure $unfinished) {
    $appUser = $unfinished($this->project);

    expect(fn () => readCredential($appUser))
        ->toThrow(fn (AppUserRefused $refused) => expect($refused->reason())->toBe('not_available'));
})->with([
    'ODK Central has not made it yet' => [fn ($project) => AppUser::factory()->create(['project_id' => $project->id])],
    'it is recorded without its token' => [fn ($project) => tap(AppUser::factory()->create(['project_id' => $project->id]), fn (AppUser $appUser) => $appUser->forceFill(['central_id' => 4])->save())],
    'it is revoked, with a token left on the row' => [fn ($project) => tap(finishedAppUser($project), fn (AppUser $appUser) => $appUser->forceFill(['revoked_at' => now()])->save())],
]);

it('refuses with the precondition of the check when ODK Central is not configured', function () {
    $appUser = finishedAppUser($this->project);
    config()->set('odk-link.odk.url', null);

    expect(fn () => readCredential($appUser))
        ->toThrow(fn (MissingPrecondition $missing) => expect($missing->preconditionCode())->toBe('central.url'));
});
