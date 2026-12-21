<?php

use App\Models\Team;
use App\Models\User;
use Database\Seeders\ReferenceUsersSeeder;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Submission;
use Stats4sd\OdkLink\Core\Models\SubmissionAttachment;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

/*
 * P30 / L82, L84: the cross-team download check, repeated in a real host with its seeded users, its own
 * authoriser, its session guard and its published config.
 */

const REFERENCE_FILE_BYTES = "PK\x03\x04 reference team file \x00\xff";

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
});

function referenceTeamFile(string $kind): Media
{
    $team = Team::query()->where('name', ReferenceUsersSeeder::ReferenceTeam)->sole();
    $form = Form::factory()->ownedBy($team)->create();

    $owningRow = match ($kind) {
        'private template workbook' => TemplateRevision::factory()->create(['template_id' => Template::factory()->ownedBy($team)]),
        'form build workbook' => FormBuild::factory()->create(['form_id' => $form->getKey()]),
        'submission photo' => SubmissionAttachment::factory()->create(['submission_id' => Submission::factory()->create(['form_id' => $form->getKey()])]),
    };

    return $owningRow->addMediaFromString(REFERENCE_FILE_BYTES)->usingFileName('reference.bin')->toMediaCollection($kind === 'submission photo' ? 'file' : 'workbook');
}

dataset('reference team files', ['private template workbook', 'form build workbook', 'submission photo']);

it('lists the download route behind the web and auth middleware', function () {
    $route = Route::getRoutes()->getByName('odk-link.files.download');

    expect($route->uri())->toBe('odk-link/files/{uuid}')
        ->and($route->gatherMiddleware())->toBe(['web', 'auth']);
});

it('sends a guest to the login page', function (string $kind) {
    seededAdmin();
    $media = referenceTeamFile($kind);

    get("/odk-link/files/{$media->uuid}")->assertRedirect(route('filament.admin.auth.login'));
})->with('reference team files');

it('serves a Reference Team file to the seeded users who may view that team', function (string $email, string $kind) {
    $user = seededUser($email);
    $media = referenceTeamFile($kind);

    $response = actingAs($user)->get("/odk-link/files/{$media->uuid}");

    $response->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename=reference.bin')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->streamedContent())->toBe(REFERENCE_FILE_BYTES);
})->with([
    'team manager' => [ReferenceUsersSeeder::TeamManagerEmail],
    'team member' => [ReferenceUsersSeeder::TeamMemberEmail],
    'platform admin, read-only' => [ReferenceUsersSeeder::PlatformAdminEmail],
    'panel admin of another team, read-only' => [ReferenceUsersSeeder::PanelAdminEmail],
])->with('reference team files');

it('answers 403 to another team\'s manager and to a user with nothing', function (string $kind) {
    seededAdmin();
    $media = referenceTeamFile($kind);
    $secondTeamManager = User::factory()->create();
    $secondTeamManager->assignRole('Team Manager');
    $secondTeamManager->teams()->attach(Team::query()->where('name', ReferenceUsersSeeder::SecondTeam)->sole());

    actingAs($secondTeamManager)->get("/odk-link/files/{$media->uuid}")->assertForbidden();
    actingAs(User::factory()->create())->get("/odk-link/files/{$media->uuid}")->assertForbidden();
})->with('reference team files');

it('stores the files on the private disk and gives them no public address', function (string $kind) {
    $manager = seededUser(ReferenceUsersSeeder::TeamManagerEmail);
    $media = referenceTeamFile($kind);

    expect($media->disk)->toBe('local')
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(config('filesystems.disks.local.root'))->not->toContain('app/public');

    // The skeleton's `local` disk has `serve => true`: Laravel answers only a signed temporary URL there,
    // and the package never generates one (the core's PrivateFilesTest).
    get("/storage/{$media->getPathRelativeToRoot()}")->assertForbidden();
    actingAs($manager)->get("/storage/{$media->getPathRelativeToRoot()}")->assertForbidden();
})->with('reference team files');
