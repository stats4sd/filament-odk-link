<?php

/*
 * The fake Central must answer in the shapes of tests/fixtures/central: the key structure a real
 * ODK Central returns, with synthetic values. Each fixture says whether its shape was recorded
 * from ODK Central v2026.3.1 or written from the API reference. A key added to or dropped from
 * the fake without the fixture fails here.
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

it('opens a session in the documented shape', function () {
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

it('describes projects, app users and form assignments in the documented shapes', function () {
    $api = centralApi();
    uploadFormToCentral(7, 'template-v1.xlsx', publish: true);

    $project = $api->post('/projects', ['name' => 'Synthetic Team Project']);
    $appUser = $api->post('/projects/7/app-users', ['displayName' => 'Synthetic Shared Device']);
    $assigned = $api->post(SYNTHETIC_FORM . "/assignments/app-user/{$appUser->json('id')}");

    expectCentralShape('project', $project->json());
    expectCentralShape('project', $api->get('/projects')->json(0));
    expectCentralShape('app-user', $appUser->json());
    expectCentralShape('app-user', $api->get('/projects/7/app-users')->json(0));
    expectCentralShape('success', $assigned->json());
    expectCentralShape('form-assignments', $api->get(SYNTHETIC_FORM . '/assignments')->json());
});

it('lists projects and the actors that hold a role on a form in the documented shapes', function () {
    $api = centralApi();
    uploadFormToCentral(7, 'template-v1.xlsx', publish: true);
    $appUser = $api->post('/projects/7/app-users', ['displayName' => 'Synthetic Shared Device']);
    $api->post(SYNTHETIC_FORM . "/assignments/app-user/{$appUser->json('id')}");

    expectCentralShape('projects-list', $api->get('/projects')->json());
    expectCentralShape('form-assignments-by-role', $api->get(SYNTHETIC_FORM . '/assignments/app-user')->json());
});

it('lists app users, and refuses the key of a revoked one, in the documented shapes', function () {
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

it('refuses a repeated assignment with the documented code', function () {
    $api = centralApi();
    uploadFormToCentral(7, 'template-v1.xlsx', publish: true);
    $appUser = $api->post('/projects/7/app-users', ['displayName' => 'Synthetic Shared Device']);
    $api->post(SYNTHETIC_FORM . "/assignments/app-user/{$appUser->json('id')}");

    $repeated = $api->post(SYNTHETIC_FORM . "/assignments/app-user/{$appUser->json('id')}");

    expectCentralShape('problem-409.3', $repeated->json());
    expect([$repeated->status(), $repeated->json('code')])->toBe([409, 409.3]);
});

it('refuses a form id the project already has in the documented shape', function () {
    uploadFormToCentral(7, 'template-v1.xlsx');

    $repeated = uploadFormToCentral(7, 'template-v1.xlsx');

    expectCentralShape('problem-409.3', $repeated->json());
    expect([$repeated->status(), $repeated->json('code')])->toBe([409, 409.3]);
});

// The fake does not convert workbooks: a test injects the answer of a conversion, in the documented shape.
it('answers an injected conversion problem in the documented shape', function (string $fixture, float $code) {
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

it('describes a draft, its fields and its attachments in the documented shapes', function () {
    $api = centralApi();

    $created = uploadFormToCentral(7, 'template-v1.xlsx');

    expectCentralShape('form-draft', $created->json());
    expectCentralShape('form-draft', $api->get(SYNTHETIC_FORM . '/draft')->json());
    expectCentralShape('form-fields', $api->get(SYNTHETIC_FORM . '/draft/fields?odata=true')->json());
    expectCentralShape('form-draft-attachments', $api->get(SYNTHETIC_FORM . '/draft/attachments')->json());
    expectCentralShape('success', $api->post(SYNTHETIC_FORM . '/draft/publish?version=2026010101-a')->json());
});

it('describes a published form and its versions in the documented shape', function () {
    $api = centralApi();
    uploadFormToCentral(7, 'template-v1.xlsx', publish: true);

    expectCentralShape('form', $api->get(SYNTHETIC_FORM)->json());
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
