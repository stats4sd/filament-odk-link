<?php

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Actions\DownloadFile;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;
use Stats4sd\OdkLink\Core\Tests\Support\StoredFiles;

/*
 * P30 / L82, L84: a package file leaves the private disk only through the gate. Each owning model is
 * checked against the ability and subject in section 4.6 of the C2 design.
 */

beforeEach(function () {
    Storage::fake('local');
    Route::get('login', fn () => 'Sign in')->name('login');
});

function downloadUrl(string $uuid): string
{
    return "/odk-link/files/{$uuid}";
}

dataset('owning models', StoredFiles::owningModels());

it('registers the download route behind the configured middleware', function () {
    $route = Route::getRoutes()->getByName('odk-link.files.download');

    expect($route->uri())->toBe('odk-link/files/{uuid}')
        ->and($route->methods())->toBe(['GET', 'HEAD'])
        ->and($route->gatherMiddleware())->toBe(['web', 'auth']);
});

it('sends a guest to sign in, or answers 401 to an API client', function (Ability $ability, Closure $storeFor) {
    [$media] = $storeFor(Team::factory()->create());

    $this->get(downloadUrl($media->uuid))->assertRedirect('/login');
    $this->getJson(downloadUrl($media->uuid))->assertUnauthorized();
})->with('owning models');

it('answers 403 to a signed-in user the host has granted nothing', function (Ability $ability, Closure $storeFor) {
    [$media] = $storeFor(Team::factory()->create());

    $this->actingAs(User::create(['name' => 'Ungranted user']))
        ->get(downloadUrl($media->uuid))
        ->assertForbidden();
})->with('owning models');

it('answers 403 to another team\'s user, whatever that user may do for their own team', function (Ability $ability, Closure $storeFor) {
    [$media] = $storeFor(Team::factory()->create());
    $otherTeamUser = User::create(['name' => 'Other team user']);
    GrantTable::install()->grant($otherTeamUser, null, [Access::View, Access::Change], Team::factory()->create());

    $this->actingAs($otherTeamUser)
        ->get(downloadUrl($media->uuid))
        ->assertForbidden();
})->with('owning models');

it('answers 403 to a platform admin whose grant does not cover the owner', function (Ability $ability, Closure $storeFor) {
    [$media] = $storeFor(Team::factory()->create());
    $admin = User::create(['name' => 'Platform admin']);
    GrantTable::install()->grant($admin, null, [Access::View, Access::Change]);

    $this->actingAs($admin)->get(downloadUrl($media->uuid))->assertForbidden();
})->with('owning models');

it('answers 403 to a team member who holds a different ability', function (Ability $ability, Closure $storeFor) {
    $owner = Team::factory()->create();
    [$media] = $storeFor($owner);
    $member = User::create(['name' => 'Member with other abilities']);
    $otherAbilities = array_values(array_filter(Ability::cases(), fn (Ability $other) => $other !== $ability));
    GrantTable::install()
        ->grant($member, $otherAbilities, [Access::View, Access::Change], $owner)
        ->grant($member, $ability, Access::Change, $owner);

    $this->actingAs($member)->get(downloadUrl($media->uuid))->assertForbidden();
})->with('owning models');

it('streams the exact bytes as an attachment to a user granted the view', function (Ability $ability, Closure $storeFor) {
    $owner = Team::factory()->create();
    [$media, $subject] = $storeFor($owner);
    $member = User::create(['name' => 'Granted member']);
    $grants = GrantTable::install()->grant($member, $ability, Access::View, $owner);

    $response = $this->actingAs($member)->get(downloadUrl($media->uuid));

    $response->assertOk()
        ->assertHeader('Content-Disposition', "attachment; filename={$media->file_name}")
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->streamedContent())->toBe(StoredFiles::BYTES)
        ->and($grants->requests)->toHaveCount(1)
        ->and($grants->requests[0]->ability)->toBe($ability)
        ->and($grants->requests[0]->access)->toBe(Access::View)
        ->and($grants->requests[0]->subject->is($subject))->toBeTrue()
        ->and($grants->requests[0]->owner->is($owner))->toBeTrue();
})->with('owning models');

it('serves a file of a shared template to a user granted the view at platform scope only', function () {
    $media = StoredFiles::store(TemplateRevision::factory()->create(['template_id' => Template::factory()->shared()]), TemplateRevision::WORKBOOK_COLLECTION);
    $admin = User::create(['name' => 'Platform admin']);
    $teamMember = User::create(['name' => 'Team member']);
    GrantTable::install()
        ->grant($admin, Ability::TemplatesManage, Access::View)
        ->grant($teamMember, null, [Access::View, Access::Change], Team::factory()->create());

    $this->actingAs($admin)->get(downloadUrl($media->uuid))->assertOk();
    $this->actingAs($teamMember)->get(downloadUrl($media->uuid))->assertForbidden();
});

it('asks the ability of the operation type for an operation input', function (OperationType $type, Ability $ability) {
    $template = Template::factory()->shared()->create();
    $media = StoredFiles::store(Operation::factory()->forSubject($template, $type)->create(), Operation::INPUT_COLLECTION);
    $admin = User::create(['name' => 'Platform admin']);
    $grants = GrantTable::install()->grant($admin, $ability, Access::View);

    $this->actingAs($admin)->get(downloadUrl($media->uuid))->assertOk();

    expect($grants->requests[0]->ability)->toBe($ability)
        ->and($grants->requests[0]->subject->is($template))->toBeTrue();
})->with([
    [OperationType::TemplateImport, Ability::TemplatesManage],
    [OperationType::TranslationImport, Ability::TextsManage],
]);

it('answers 404 for an unknown uuid and for a value that is not a uuid', function () {
    $admin = User::create(['name' => 'Platform admin']);
    GrantTable::install()->grant($admin, null, [Access::View, Access::Change]);

    $this->actingAs($admin)->get(downloadUrl((string) Str::uuid()))->assertNotFound();
    $this->actingAs($admin)->get(downloadUrl('1'))->assertNotFound();
    $this->actingAs($admin)->get(downloadUrl('../../.env'))->assertNotFound();
});

it('answers 404 for a host model\'s media, even to a user granted everything', function (string $modelType) {
    $team = Team::factory()->create();
    $uuid = (string) Str::uuid();
    DB::table('media')->insert([
        'model_type' => $modelType, 'model_id' => $team->getKey(), 'uuid' => $uuid, 'collection_name' => 'workbook',
        'name' => 'logo', 'file_name' => 'logo.png', 'mime_type' => 'image/png', 'disk' => 'local', 'conversions_disk' => 'local', 'size' => 4,
        'manipulations' => '[]', 'custom_properties' => '[]', 'generated_conversions' => '[]', 'responsive_images' => '[]',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    Storage::disk('local')->put(DB::table('media')->where('uuid', $uuid)->value('id') . '/logo.png', 'logo');
    $admin = User::create(['name' => 'Platform admin']);
    GrantTable::install()
        ->grant($admin, null, [Access::View, Access::Change])
        ->grant($admin, null, [Access::View, Access::Change], $team);

    $this->actingAs($admin)->get(downloadUrl($uuid))->assertNotFound();
})->with([
    'the host model class' => [Team::class],
    'the owner alias of operation subjects' => ['odk_owner'],
    'a package model that holds no files' => ['odk_template'],
]);

it('answers 404 for a package file in a collection the model does not serve, or whose row is gone', function (array $change) {
    $owner = Team::factory()->create();
    $media = StoredFiles::store(TemplateRevision::factory()->create(['template_id' => Template::factory()->ownedBy($owner)]), TemplateRevision::WORKBOOK_COLLECTION);
    DB::table('media')->where('id', $media->getKey())->update($change);
    $member = User::create(['name' => 'Granted member']);
    GrantTable::install()->grant($member, null, [Access::View, Access::Change], $owner);

    $this->actingAs($member)->get(downloadUrl($media->uuid))->assertNotFound();
})->with([
    'another collection' => [['collection_name' => 'default']],
    'a missing owning row' => [['model_id' => 999_999]],
]);

it('answers 404 when the file is no longer on the disk', function () {
    $owner = Team::factory()->create();
    $media = StoredFiles::store(TemplateRevision::factory()->create(['template_id' => Template::factory()->ownedBy($owner)]), TemplateRevision::WORKBOOK_COLLECTION);
    $member = User::create(['name' => 'Granted member']);
    GrantTable::install()->grant($member, Ability::TemplatesManage, Access::View, $owner);
    Storage::disk('local')->delete($media->getPathRelativeToRoot());

    $this->actingAs($member)->get(downloadUrl($media->uuid))->assertNotFound();
});

it('still lets a granted user download from an inactive owner', function () {
    $owner = Team::factory()->inactive()->create();
    $media = StoredFiles::store(TemplateRevision::factory()->create(['template_id' => Template::factory()->ownedBy($owner)]), TemplateRevision::WORKBOOK_COLLECTION);
    $member = User::create(['name' => 'Granted member']);
    GrantTable::install()->grant($member, Ability::TemplatesManage, Access::View, $owner);

    $this->actingAs($member)->get(downloadUrl($media->uuid))->assertOk();
});

it('answers 403 to a signed-in account that is not the configured user model', function () {
    [$media] = StoredFiles::owningModels()['a form build workbook'][1](Team::factory()->create());
    $stranger = (new Illuminate\Foundation\Auth\User)->forceFill(['id' => 1]);

    $this->actingAs($stranger)->get(downloadUrl($media->uuid))->assertForbidden();
});

it('applies the same check in the headless action', function (Ability $ability, Closure $storeFor) {
    $owner = Team::factory()->create();
    [$media] = $storeFor($owner);
    $member = User::create(['name' => 'Granted member']);
    $otherTeamUser = User::create(['name' => 'Other team user']);
    GrantTable::install()
        ->grant($member, $ability, Access::View, $owner)
        ->grant($otherTeamUser, null, [Access::View, Access::Change], Team::factory()->create());
    $download = app(DownloadFile::class);

    expect(fn () => $download->handle(Actor::user($otherTeamUser), $media))->toThrow(AccessDenied::class)
        ->and($download->handle(Actor::user($member), $media)->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($download->handle(Actor::system('export'), $media)->getStatusCode())->toBe(200);
})->with('owning models');

it('refuses a host file in the headless action too', function () {
    $media = StoredFiles::store(TemplateRevision::factory()->create(), TemplateRevision::WORKBOOK_COLLECTION);
    $media->forceFill(['model_type' => Team::class])->save();

    expect(fn () => app(DownloadFile::class)->handle(Actor::system('export'), $media->fresh()))->toThrow(ModelNotFoundException::class);
});

it('is guarded like every action', function (Ability $ability, Closure $storeFor) {
    [$media, $subject] = $storeFor(Team::factory()->create());

    expectGuarded(fn (Actor $by) => app(DownloadFile::class)->handle($by, $media), $ability, $subject, Access::View);
})->with('owning models');
