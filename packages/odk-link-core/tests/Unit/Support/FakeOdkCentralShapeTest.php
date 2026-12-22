<?php

/*
 * The fake Central must answer in the shapes of tests/fixtures/central: the key structure a real
 * ODK Central returns, with synthetic values. Each fixture says whether its shape was recorded
 * from ODK Central v2026.3.1 (in the round-two review, or by the real-Central suite of the reference
 * app in C5 and C6) or written from the API reference. A key added to or dropped from the fake without the
 * fixture fails here.
 */

use Illuminate\Support\Facades\Http;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

const SYNTHETIC_FORM = '/projects/7/forms/synthetic_household_survey';

/** The keys of a decoded JSON value, all the way down. A list is described by its first item. */
function keyStructure(mixed $value): mixed
{
    if (! is_array($value)) {
        return '*';
    }

    if (array_is_list($value)) {
        return $value === [] ? [] : [keyStructure($value[0])];
    }

    ksort($value);

    return array_map(keyStructure(...), $value);
}

function expectCentralShape(string $fixture, mixed $actual): void
{
    $recorded = json_decode((string) file_get_contents(__DIR__ . "/../../fixtures/central/{$fixture}.json"), true);

    expect(keyStructure($actual))->toBe(keyStructure($recorded['body']), "The fake's answer does not have the shape of {$fixture}.json ({$recorded['request']}).");
}

beforeEach(function () {
    $this->central = (new FakeOdkCentral)
        ->hasProject(7)
        ->hasEntityList(7, 'farms', ['village'])
        ->fake();
});

/** One submission with a location, a photo still to come, and a repeat with a nested repeat. */
function submitSyntheticHousehold(FakeOdkCentral $central, string $instanceId): void
{
    $central->submit($instanceId, [
        'respondent_name' => 'Synthetic Respondent',
        'hh_size' => 0,
        'location' => ['type' => 'Point', 'coordinates' => [10.5, 20.25, 300], 'properties' => ['accuracy' => 4.5]],
        'photo' => 'photo.jpg',
        'crop_rep' => [
            ['crop' => 'maize', 'area' => 1.5, 'plot_rep' => [['plot_name' => 'maize-plot1', 'plot_trees' => 0]]],
        ],
    ], attachments: ['photo.jpg' => null]);
}

it('opens a session in the recorded shape', function () {
    $session = Http::post('https://central.test/v1/sessions', ['email' => 'platform@central.test', 'password' => 'synthetic']);

    expectCentralShape('session', $session->json());
});

it('answers problems with Central\'s message and numeric code', function () {
    $api = centralApi();
    uploadFormToCentral(7, 'template-v1.xlsx', publish: true);
    $this->central->useForm(7, 'synthetic_household_survey');
    submitSyntheticHousehold($this->central, 'uuid:hh-1');

    $missingAttachment = $api->get(SYNTHETIC_FORM . '/submissions/uuid:hh-1/attachments/photo.jpg');

    $api->post(SYNTHETIC_FORM . '/draft');
    $repeatedVersion = $api->post(SYNTHETIC_FORM . '/draft/publish');

    $this->central->invalidateSessions();
    $droppedSession = $api->get('/projects');

    expectCentralShape('problem-404.1', $missingAttachment->json());
    expectCentralShape('problem-409.6', $repeatedVersion->json());
    expectCentralShape('problem-401.2', $droppedSession->json());

    expect([$missingAttachment->status(), $missingAttachment->json('code')])->toBe([404, 404.1])
        ->and([$repeatedVersion->status(), $repeatedVersion->json('code')])->toBe([409, 409.6])
        ->and([$droppedSession->status(), $droppedSession->json('code')])->toBe([401, 401.2]);
});

it('describes a project as it was created, read and listed, each in its recorded shape', function () {
    $api = centralApi();

    $project = $api->post('/projects', ['name' => 'Synthetic Team Project', 'description' => "Synthetic description.\nodk-link:00000000000000000000"]);

    expectCentralShape('project', $project->json());
    expectCentralShape('project-read', $api->get("/projects/{$project->json('id')}")->json());
    expectCentralShape('projects-list', $api->get('/projects')->json());
    expect($project->json('description'))->toBe("Synthetic description.\nodk-link:00000000000000000000")
        ->and($project->json('archived'))->toBeNull()
        ->and($api->get('/projects')->json('0.archived'))->toBeNull();
});

it('describes a new app user and a form assignment in the recorded shapes', function () {
    $api = centralApi();
    uploadFormToCentral(7, 'template-v1.xlsx', publish: true);

    $appUser = $api->post('/projects/7/app-users', ['displayName' => 'Synthetic Shared Device']);
    $assigned = $api->post(SYNTHETIC_FORM . "/assignments/app-user/{$appUser->json('id')}");

    expectCentralShape('app-user', $appUser->json());
    expectCentralShape('success', $assigned->json());
    expectCentralShape('form-assignments', $api->get(SYNTHETIC_FORM . '/assignments')->json());
});

it('keeps an app user whose access was revoked in the list, with a null token', function () {
    $api = centralApi();
    $kept = $api->post('/projects/7/app-users', ['displayName' => 'Synthetic Shared Device']);
    $revoked = $api->post('/projects/7/app-users', ['displayName' => 'Synthetic Revoked Device']);

    $this->central->endAppUserSession($revoked->json('id'));
    $listed = $api->get('/projects/7/app-users')->json();
    $recorded = json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/central/app-users-list.json'), true)['body'];

    expect(array_map(keyStructure(...), $listed))->toBe(array_map(keyStructure(...), $recorded))
        ->and(array_map(fn (array $appUser): bool => $appUser['token'] === null, $listed))->toBe([false, true])
        ->and(array_map(fn (array $appUser): bool => $appUser['token'] === null, $recorded))->toBe([false, true]);
});

it('lists the actors that hold a role on a form in the recorded shape', function () {
    $api = centralApi();
    uploadFormToCentral(7, 'template-v1.xlsx', publish: true);
    $appUser = $api->post('/projects/7/app-users', ['displayName' => 'Synthetic Shared Device']);
    $api->post(SYNTHETIC_FORM . "/assignments/app-user/{$appUser->json('id')}");

    expectCentralShape('form-assignments-by-role', $api->get(SYNTHETIC_FORM . '/assignments/app-user')->json());
});

it('lists app users, and refuses the key of a revoked one, in the recorded shapes', function () {
    $api = centralApi();
    uploadFormToCentral(7, 'template-v1.xlsx', publish: true);
    $appUser = $api->post('/projects/7/app-users', ['displayName' => 'Synthetic Shared Device']);
    $api->post(SYNTHETIC_FORM . "/assignments/app-user/{$appUser->json('id')}");

    $listed = $api->get('/projects/7/app-users');
    $api->delete("/projects/7/app-users/{$appUser->json('id')}");
    $refused = Http::get("https://central.test/v1/key/{$appUser->json('token')}" . SYNTHETIC_FORM);

    expectCentralShape('app-users-list', $listed->json());
    expectCentralShape('problem-403.1', $refused->json());
    expect([$refused->status(), $refused->json('code')])->toBe([403, 403.1])
        ->and($api->get('/projects/7/app-users')->json())->toBe([]);
});

it('refuses a repeated assignment with the recorded code, naming the table that refused it', function () {
    $api = centralApi();
    uploadFormToCentral(7, 'template-v1.xlsx', publish: true);
    $appUser = $api->post('/projects/7/app-users', ['displayName' => 'Synthetic Shared Device']);
    $api->post(SYNTHETIC_FORM . "/assignments/app-user/{$appUser->json('id')}");

    $repeated = $api->post(SYNTHETIC_FORM . "/assignments/app-user/{$appUser->json('id')}");

    expectCentralShape('problem-409.3', $repeated->json());
    expect([$repeated->status(), $repeated->json('code')])->toBe([409, 409.3])
        ->and($repeated->json('details.fields'))->toBe(['actorId', 'roleId', 'acteeId'])
        ->and($repeated->json('details.table'))->toBe('assignments');
});

it('refuses a form id the project already has in the recorded shape', function () {
    uploadFormToCentral(7, 'template-v1.xlsx');

    $repeated = uploadFormToCentral(7, 'template-v1.xlsx');

    expectCentralShape('problem-409.3', $repeated->json());
    expect([$repeated->status(), $repeated->json('code')])->toBe([409, 409.3])
        ->and($repeated->json('details'))->toBe(['fields' => ['projectId', 'xmlFormId'], 'values' => ['7', 'synthetic_household_survey'], 'table' => 'forms']);
});

// The fake does not convert workbooks: a test injects the answer of a conversion, in the recorded shape.
it('answers an injected conversion problem in the recorded shape', function (string $fixture, float $code) {
    $documented = json_decode((string) file_get_contents(__DIR__ . "/../../fixtures/central/{$fixture}.json"), true)['body'];
    $this->central->failNext('POST', '/projects/7/forms', 400, $code, $documented['message'], details: $documented['details']);

    $answer = uploadFormToCentral(7, 'template-v1.xlsx');

    expectCentralShape($fixture, $answer->json());
    expect([$answer->status(), $answer->json('code')])->toBe([400, $code])
        ->and(centralApi()->get('/projects/7/forms')->json())->toBe([]);
})->with([
    'a workbook that does not convert' => ['problem-400.15', 400.15],
    'a workbook that converts with warnings' => ['problem-400.16', 400.16],
]);

it('describes a draft and its fields in the recorded shapes', function () {
    $api = centralApi();

    $created = uploadFormToCentral(7, 'template-v1.xlsx');
    $draft = $api->get(SYNTHETIC_FORM . '/draft')->json();

    expectCentralShape('form-draft', $created->json());
    expectCentralShape('form-draft', $draft);
    // Recorded: a form that has only a draft describes itself as that draft, version and draft token included.
    expect($api->get(SYNTHETIC_FORM)->json())->toBe($draft)
        ->and($draft['enketoOnceId'])->toBeNull()
        ->and($draft['draftToken'])->not->toBeNull();
    expectCentralShape('form-fields', $api->get(SYNTHETIC_FORM . '/draft/fields?odata=false')->json());
    expectCentralShape('success', $api->post(SYNTHETIC_FORM . '/draft/publish?version=2026010101-a')->json());
    // Recorded: a draft made from the published version is answered like any other write.
    expectCentralShape('success', $api->post(SYNTHETIC_FORM . '/draft')->json());
    expectCentralShape('form-draft', $api->get(SYNTHETIC_FORM . '/draft')->json());
});

it('describes the files a draft expects in the recorded shapes, with and without a file', function () {
    $api = centralApi();
    uploadFormToCentral(7, 'template-v1.xlsx');
    $recorded = json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/central/form-draft-attachments.json'), true)['body'];

    $uploaded = $api->withBody('name,label', 'text/csv')->post(SYNTHETIC_FORM . '/draft/attachments/farms.csv')->json();
    $listed = array_slice($api->get(SYNTHETIC_FORM . '/draft/attachments')->json(), 0, 2);

    // An attachment that has no file yet has neither `updatedAt` nor `size`, so each entry is held to its own.
    expect(array_column($listed, 'name'))->toBe(array_column($recorded, 'name'))
        ->and(array_map(keyStructure(...), $listed))->toBe(array_map(keyStructure(...), $recorded))
        ->and(keyStructure($uploaded))->toBe(keyStructure($recorded[0]))
        ->and($listed[0]['hash'])->toBe(md5('name,label'))
        ->and($listed[0]['size'])->toBe(10)
        ->and($listed[1]['hash'])->toBeNull();
});

it('describes a published form and its versions in the recorded shape', function () {
    $api = centralApi();
    uploadFormToCentral(7, 'template-v1.xlsx', publish: true);

    expectCentralShape('form', $api->get(SYNTHETIC_FORM)->json());
    // The list of a project's forms is documented, not recorded.
    expectCentralShape('form', $api->get('/projects/7/forms')->json(0));
    expectCentralShape('form', $api->get(SYNTHETIC_FORM . '/versions')->json(0));
});

it('lists submissions and their attachments in the recorded shapes', function () {
    $api = centralApi();
    uploadFormToCentral(7, 'template-v1.xlsx', publish: true);
    $this->central->useForm(7, 'synthetic_household_survey');
    submitSyntheticHousehold($this->central, 'uuid:hh-1');

    expectCentralShape('submissions-list', $api->get(SYNTHETIC_FORM . '/submissions')->json());
    expectCentralShape('submission-attachments', $api->get(SYNTHETIC_FORM . '/submissions/uuid:hh-1/attachments')->json());
});

it('serves the OData feed in the recorded shapes, for ids only and expanded', function () {
    $api = centralApi();
    uploadFormToCentral(7, 'template-v1.xlsx', publish: true);
    $this->central->useForm(7, 'synthetic_household_survey');
    submitSyntheticHousehold($this->central, 'uuid:hh-1');
    submitSyntheticHousehold($this->central, 'uuid:hh-2');

    $idsOnly = $api->get(SYNTHETIC_FORM . '.svc/Submissions', ['$select' => '__id,__system', '$top' => 1, '$count' => 'true']);
    $expanded = $api->get(SYNTHETIC_FORM . '.svc/Submissions', ['$expand' => '*']);

    expectCentralShape('odata-submissions-ids', $idsOnly->json());
    expectCentralShape('odata-submissions-expanded', $expanded->json());
});

it('describes entity lists and entities in the documented shapes', function () {
    $api = centralApi();
    uploadFormToCentral(7, 'template-v1.xlsx', publish: true);

    $created = $api->post('/projects/7/datasets/farms/entities', [
        'uuid' => '11111111-1111-4111-8111-111111111111',
        'label' => 'Synthetic Farm One',
        'data' => ['village' => 'v_upper_1'],
    ]);

    expectCentralShape('entity-list', $api->get('/projects/7/datasets/farms')->json());
    expectCentralShape('entity', $created->json());
    expectCentralShape('entity', $api->get('/projects/7/datasets/farms/entities/11111111-1111-4111-8111-111111111111')->json());
    expectCentralShape('odata-entities', $api->get('/projects/7/datasets/farms.svc/Entities')->json());
    expectCentralShape('success', $api->post('/projects/7/datasets/farms/properties', ['name' => 'area_ha'])->json());
});
