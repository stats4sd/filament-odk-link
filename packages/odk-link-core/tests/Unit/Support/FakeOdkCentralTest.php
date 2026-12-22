<?php

/*
 * The stateful behaviour of the fake Central that later milestones lean on. Each test names a
 * fact measured on ODK Central v2026.3.1 unless its title says "documented".
 */

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Stats4sd\OdkLink\Core\Tests\Support\Central\WorkerKilled;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

const FAKED_FORM = '/projects/7/forms/synthetic_household_survey';

beforeEach(function () {
    $this->central = (new FakeOdkCentral)->hasProject(7)->fake();
});

/** @return array<int, string> the `__id` of every row of a feed page */
function idsOn(array $page): array
{
    return array_column($page['value'], '__id');
}

function publishSyntheticForm(FakeOdkCentral $central): void
{
    uploadFormToCentral(7, 'template-v1.xlsx', publish: true);
    $central->useForm(7, 'synthetic_household_survey');
}

// ─── Sessions and failures ───────────────────────────────────────────────────

it('answers 401.2 once its sessions are dropped and serves a new session', function () {
    $api = centralApi();

    $this->central->invalidateSessions();

    expect($api->get('/projects')->json('code'))->toBe(401.2)
        ->and(Http::withToken('never-issued')->get('https://central.test/v1/projects')->json('code'))->toBe(401.2)
        ->and(Http::get('https://central.test/v1/projects')->json('code'))->toBe(401.2)
        ->and(centralApi()->get('/projects')->status())->toBe(200)
        ->and($this->central->sessionsOpened())->toBe(2);
});

it('refuses credentials other than the ones it was told to accept', function () {
    $this->central->acceptOnly('platform@central.test', 'synthetic');

    $refused = Http::post('https://central.test/v1/sessions', ['email' => 'platform@central.test', 'password' => 'wrong']);

    expect($refused->json('code'))->toBe(401.2)
        ->and(centralApi()->get('/projects')->status())->toBe(200);
});

it('fails a chosen request the stated number of times and changes nothing while it does', function () {
    $api = centralApi();
    $this->central->failNext('POST', '/projects', status: 503);

    $failed = $api->post('/projects', ['name' => 'Synthetic Team Project']);
    $retried = $api->post('/projects', ['name' => 'Synthetic Team Project']);

    expect($failed->status())->toBe(503)
        ->and($failed->json())->toBeNull()
        ->and($retried->status())->toBe(200)
        ->and($api->get('/projects')->json())->toHaveCount(2)
        ->and($this->central->requests('POST', '/projects'))->toHaveCount(2);
});

it('fails a chosen request with one of Central\'s coded problems', function () {
    $this->central->failNext('POST', '/projects/7/forms', status: 400, code: 400.15, message: 'The given XLSForm file was not valid.');

    $refused = uploadFormToCentral(7, 'template-v1.xlsx');

    expect([$refused->status(), $refused->json('code')])->toBe([400, 400.15])
        ->and(centralApi()->get('/projects/7/forms')->json())->toBe([]);
});

it('times out a chosen request', function () {
    $api = centralApi();
    $this->central->timeOutNext('GET', '/projects/*');

    expect(fn () => $api->get('/projects/7'))->toThrow(ConnectionException::class)
        ->and($api->get('/projects/7')->status())->toBe(200);
});

it('does what a request asks and then loses the answer', function () {
    $api = centralApi();
    $this->central->loseAnswerOf('POST', '/projects');

    expect(fn () => $api->post('/projects', ['name' => 'Synthetic Team Project']))->toThrow(ConnectionException::class)
        ->and($api->get('/projects')->json())->toHaveCount(2)
        ->and($api->post('/projects', ['name' => 'Another Synthetic Project'])->status())->toBe(200);
});

it('runs a callback once while a chosen request is in flight, before it is handled', function () {
    $api = centralApi();
    $seen = [];
    $this->central->duringNext('POST', '/projects', function () use (&$seen) {
        $seen[] = count($this->central->requests('POST', '/projects')) . ' sent, ' . count(centralApi()->get('/projects')->json()) . ' stored';
    });

    $api->post('/projects', ['name' => 'Synthetic Team Project']);
    $api->post('/projects', ['name' => 'Another Synthetic Project']);

    expect($seen)->toBe(['1 sent, 1 stored']);
});

it('lists the actors that hold a role on a form, by the role\'s system name', function () {
    $api = centralApi();
    uploadFormToCentral(7, 'template-v1.xlsx', publish: true);
    $form = '/projects/7/forms/synthetic_household_survey';
    $assigned = $api->post('/projects/7/app-users', ['displayName' => 'Synthetic Shared Device'])->json('id');
    $api->post('/projects/7/app-users', ['displayName' => 'Synthetic Other Device']);
    $api->post("{$form}/assignments/app-user/{$assigned}");

    $actors = $api->get("{$form}/assignments/app-user")->json();

    expect(array_column($actors, 'id'))->toBe([$assigned])
        ->and($actors[0])->not->toHaveKey('token')
        ->and($api->get("{$form}/assignments/manager")->json())->toBe([])
        ->and($api->get("{$form}/assignments/no-such-role")->json('code'))->toBe(404.1);
});

it('throws rather than answer a request it does not fake', function () {
    expect(fn () => centralApi()->get('/projects/7/forms/any/submissions.csv.zip'))->toThrow(LogicException::class);
});

// ─── Projects and access ─────────────────────────────────────────────────────

it('creates, lists, archives and deletes projects (documented)', function () {
    $api = centralApi();

    $projectId = $api->post('/projects', ['name' => 'Synthetic Team Project'])->json('id');
    $api->patch("/projects/{$projectId}", ['archived' => true]);

    expect(array_column($api->get('/projects')->json(), 'name'))->toBe(['Synthetic Project', 'Synthetic Team Project'])
        ->and($api->get("/projects/{$projectId}")->json('archived'))->toBeTrue()
        ->and($api->delete("/projects/{$projectId}")->json('success'))->toBeTrue()
        ->and($api->get("/projects/{$projectId}")->json('code'))->toBe(404.1);
});

it('lets an app user read a form only through a form-level app-user assignment given by system name', function () {
    $api = centralApi();
    publishSyntheticForm($this->central);
    $appUser = $api->post('/projects/7/app-users', ['displayName' => 'Synthetic Shared Device'])->json();
    $formAsAppUser = "https://central.test/v1/key/{$appUser['token']}" . FAKED_FORM;

    $beforeAssignment = Http::get($formAsAppUser);
    $assigned = $api->post(FAKED_FORM . "/assignments/app-user/{$appUser['id']}");
    $afterAssignment = Http::get($formAsAppUser);

    expect($beforeAssignment->json('code'))->toBe(403.1)
        ->and($assigned->json('success'))->toBeTrue()
        ->and($afterAssignment->json('xmlFormId'))->toBe('synthetic_household_survey')
        ->and($this->central->formRolesOf(7, 'synthetic_household_survey', $appUser['id']))->toBe(['app-user'])
        ->and($this->central->projectRolesOf(7, $appUser['id']))->toBe([])
        ->and($api->get(FAKED_FORM . '/assignments')->json())->toBe([['actorId' => $appUser['id'], 'roleId' => $this->central->roleId('app-user')]]);
});

it('refuses a revoked app user at once and drops it from the list', function () {
    $api = centralApi();
    publishSyntheticForm($this->central);
    $appUser = $api->post('/projects/7/app-users', ['displayName' => 'Synthetic Shared Device'])->json();
    $api->post(FAKED_FORM . "/assignments/app-user/{$appUser['id']}");

    $revoked = $api->delete("/projects/7/app-users/{$appUser['id']}");

    expect($revoked->json('success'))->toBeTrue()
        ->and(Http::get("https://central.test/v1/key/{$appUser['token']}" . FAKED_FORM)->status())->toBe(403)
        ->and($api->get('/projects/7/app-users')->json())->toBe([]);
});

// ─── Forms, drafts and versions ──────────────────────────────────────────────

it('reads the form id, version, fields and expected attachments from the uploaded workbook', function () {
    $api = centralApi();

    $draft = uploadFormToCentral(7, 'template-v1.xlsx')->json();
    $fields = collect($api->get(FAKED_FORM . '/draft/fields')->json())->keyBy('path');

    expect([$draft['xmlFormId'], $draft['version'], $draft['name'], $draft['publishedAt']])->toBe(['synthetic_household_survey', '2026010101', 'Synthetic Household Survey', null])
        ->and(array_column($api->get(FAKED_FORM . '/draft/attachments')->json(), 'type', 'name'))->toBe(['farms.csv' => 'file', 'logo.png' => 'image', 'villages.csv' => 'file'])
        ->and($fields['/hh_group/location']['type'])->toBe('geopoint')
        ->and($fields['/hh_group/photo']['binary'])->toBeTrue()
        ->and($fields['/crop_rep']['type'])->toBe('repeat')
        ->and($fields['/crop_rep/crop_uses']['selectMultiple'])->toBeTrue()
        ->and($fields['/crop_rep/plot_rep/plot_trees']['type'])->toBe('int')
        ->and($api->get(FAKED_FORM . '/draft.xlsx')->body())->toBe(workbookFixture('template-v1.xlsx'))
        // Recorded: a form that has only a draft describes itself as that draft.
        ->and($api->get(FAKED_FORM)->json('version'))->toBe('2026010101')
        ->and($api->get(FAKED_FORM)->json('publishedAt'))->toBeNull();
});

it('refuses a second form with the same id (409.3)', function () {
    uploadFormToCentral(7, 'template-v1.xlsx');

    expect(uploadFormToCentral(7, 'template-v2.xlsx')->json('code'))->toBe(409.3);
});

it('accepts a draft that repeats the published version, refuses to publish it, and publishes it under an explicit new version', function () {
    $api = centralApi();
    publishSyntheticForm($this->central);
    $xlsx = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    $draft = centralApi()->withBody(workbookFixture('template-v1.xlsx'), $xlsx)->post(FAKED_FORM . '/draft?ignoreWarnings=true');
    $repeated = $api->post(FAKED_FORM . '/draft/publish');
    $repeatedExplicitly = $api->post(FAKED_FORM . '/draft/publish?version=2026010101');
    $renamed = $api->post(FAKED_FORM . '/draft/publish?version=2026010101-b');

    expect($draft->json('success'))->toBeTrue()
        ->and($repeated->json('code'))->toBe(409.6)
        ->and($repeatedExplicitly->json('code'))->toBe(409.6)
        ->and($renamed->json('success'))->toBeTrue()
        ->and(array_column($api->get(FAKED_FORM . '/versions')->json(), 'version'))->toBe(['2026010101-b', '2026010101'])
        ->and($api->get(FAKED_FORM)->json('version'))->toBe('2026010101-b')
        ->and($api->get(FAKED_FORM . '/draft')->json('code'))->toBe(404.1);
});

it('keeps an uploaded attachment and the draft token when the draft is replaced, and refuses a file the form does not expect', function () {
    $api = centralApi();
    uploadFormToCentral(7, 'template-v1.xlsx');
    $xlsx = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    $uploaded = centralApi()->withBody(workbookFixture('attachments/villages.csv'), 'text/csv')->post(FAKED_FORM . '/draft/attachments/villages.csv');
    $unexpected = centralApi()->withBody('synthetic', 'text/csv')->post(FAKED_FORM . '/draft/attachments/not-in-the-form.csv');
    $firstToken = $api->get(FAKED_FORM . '/draft')->json('draftToken');
    centralApi()->withBody(workbookFixture('template-v2.xlsx'), $xlsx)->post(FAKED_FORM . '/draft?ignoreWarnings=true');

    $attachments = collect($api->get(FAKED_FORM . '/draft/attachments')->json())->keyBy('name');

    // Recorded: an upload is answered with the attachment, and the draft that replaces another keeps its token.
    expect($uploaded->json())->toMatchArray(['name' => 'villages.csv', 'blobExists' => true, 'hash' => md5(workbookFixture('attachments/villages.csv'))])
        ->and($unexpected->json('code'))->toBe(404.1)
        ->and($api->get(FAKED_FORM . '/draft')->json('version'))->toBe('2026020202')
        ->and($api->get(FAKED_FORM . '/draft')->json('draftToken'))->toBe($firstToken)
        ->and($attachments['villages.csv'])->toMatchArray(['exists' => true, 'blobExists' => true, 'datasetExists' => false])
        ->and($attachments['logo.png']['exists'])->toBeFalse()
        ->and($api->get(FAKED_FORM . '/draft/attachments/villages.csv')->body())->toBe(workbookFixture('attachments/villages.csv'));
});

it('links an entity list to a form by itself only at the first draft, and by an explicit link afterwards', function () {
    $api = centralApi();
    $xlsx = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    $farms = fn () => collect($api->get(FAKED_FORM . '/draft/attachments')->json())->firstWhere('name', 'farms.csv');

    uploadFormToCentral(7, 'template-v1.xlsx');
    $withoutTheList = $farms();
    $linkBeforeTheListExists = $api->patch(FAKED_FORM . '/draft/attachments/farms.csv', ['dataset' => true]);

    $api->post('/projects/7/datasets', ['name' => 'farms']);
    centralApi()->withBody(workbookFixture('template-v2.xlsx'), $xlsx)->post(FAKED_FORM . '/draft?ignoreWarnings=true');
    $onALaterDraft = $farms();

    $linked = $api->patch(FAKED_FORM . '/draft/attachments/farms.csv', ['dataset' => true]);

    expect($withoutTheList)->toMatchArray(['exists' => false, 'datasetExists' => false])
        ->and($linkBeforeTheListExists->json('code'))->toBe(404.1)
        ->and($onALaterDraft)->toMatchArray(['exists' => false, 'datasetExists' => false])
        ->and($linked->json())->toMatchArray(['exists' => true, 'blobExists' => false, 'datasetExists' => true])
        ->and($farms()['datasetExists'])->toBeTrue();
});

it('links an entity list that exists when the form is first created', function () {
    $this->central->hasEntityList(7, 'farms');

    uploadFormToCentral(7, 'template-v1.xlsx');

    $farms = collect(centralApi()->get(FAKED_FORM . '/draft/attachments')->json())->firstWhere('name', 'farms.csv');

    expect($farms)->toMatchArray(['exists' => true, 'blobExists' => false, 'datasetExists' => true]);
});

it('closes and deletes a form (documented)', function () {
    $api = centralApi();
    publishSyntheticForm($this->central);

    $closed = $api->patch(FAKED_FORM, ['state' => 'closed']);
    $deleted = $api->delete(FAKED_FORM);

    expect($closed->json('state'))->toBe('closed')
        ->and($deleted->json('success'))->toBeTrue()
        ->and($api->get(FAKED_FORM)->json('code'))->toBe(404.1)
        ->and($api->get('/projects/7/forms')->json())->toBe([]);
});

// ─── Submissions ─────────────────────────────────────────────────────────────

it('keeps __id and changes the instance id when a submission is edited', function () {
    $api = centralApi();
    publishSyntheticForm($this->central);
    $this->central->submit('uuid:hh-1', ['hh_size' => 4]);

    $newInstanceId = $this->central->edit('uuid:hh-1', ['hh_size' => 5]);

    $row = $api->get(FAKED_FORM . '.svc/Submissions')->json('value.0');
    $listed = $api->get(FAKED_FORM . '/submissions')->json(0);

    expect($newInstanceId)->not->toBe('uuid:hh-1')
        ->and($row['__id'])->toBe('uuid:hh-1')
        ->and($row['meta']['instanceID'])->toBe($newInstanceId)
        ->and($row['hh_size'])->toBe(5)
        ->and($row['__system'])->toMatchArray(['edits' => 1, 'reviewState' => 'edited', 'formVersion' => '2026010101'])
        ->and($row['__system']['updatedAt'])->not->toBeNull()
        ->and([$listed['instanceId'], $listed['currentVersion']['instanceId']])->toBe(['uuid:hh-1', $newInstanceId]);
});

it('drops a deleted submission from the list, the feed and the count, and shows it to a deletedAt filter', function () {
    $api = centralApi();
    publishSyntheticForm($this->central);
    $this->central->submit('uuid:hh-1', ['hh_size' => 4]);
    $this->central->submit('uuid:hh-2', ['hh_size' => 2]);

    $deleted = $api->delete(FAKED_FORM . '/submissions/uuid:hh-2');

    $feed = $api->get(FAKED_FORM . '.svc/Submissions', ['$count' => 'true'])->json();
    $deletedOnly = $api->get(FAKED_FORM . '.svc/Submissions', ['$filter' => '__system/deletedAt ne null'])->json();

    expect($deleted->json('success'))->toBeTrue()
        ->and(idsOn($feed))->toBe(['uuid:hh-1'])
        ->and($feed['@odata.count'])->toBe(1)
        ->and(array_column($api->get(FAKED_FORM . '/submissions')->json(), 'instanceId'))->toBe(['uuid:hh-1'])
        ->and(array_column($api->get(FAKED_FORM . '/submissions?deleted=true')->json(), 'instanceId'))->toBe(['uuid:hh-2'])
        ->and(idsOn($deletedOnly))->toBe(['uuid:hh-2'])
        ->and($api->get(FAKED_FORM . '/submissions/uuid:hh-2')->json('code'))->toBe(404.1);
});

it('pages the feed newest first and resumes after the last row served when submissions arrive between pages', function () {
    $api = centralApi();
    publishSyntheticForm($this->central);

    foreach (range(1, 5) as $number) {
        $this->central->submit("uuid:hh-{$number}", ['hh_size' => $number]);
    }

    $first = $api->get(FAKED_FORM . '.svc/Submissions', ['$select' => '__id,__system', '$top' => 2, '$count' => 'true'])->json();

    $this->central->submit('uuid:hh-6', ['hh_size' => 6]);
    $this->central->delete('uuid:hh-4');

    $second = Http::withToken('synthetic-session-1')->get($first['@odata.nextLink'])->json();
    $third = Http::withToken('synthetic-session-1')->get($second['@odata.nextLink'])->json();

    expect(idsOn($first))->toBe(['uuid:hh-5', 'uuid:hh-4'])
        ->and($first['@odata.count'])->toBe(5)
        ->and(array_keys($first['value'][0]))->toBe(['__id', '__system'])
        ->and(idsOn($second))->toBe(['uuid:hh-3', 'uuid:hh-2'])
        ->and(idsOn($third))->toBe(['uuid:hh-1'])
        ->and($third)->not->toHaveKey('@odata.nextLink');
});

it('pages the feed by offset with $skip', function () {
    $api = centralApi();
    publishSyntheticForm($this->central);

    foreach (range(1, 3) as $number) {
        $this->central->submit("uuid:hh-{$number}", ['hh_size' => $number]);
    }

    $page = $api->get(FAKED_FORM . '.svc/Submissions', ['$top' => 1, '$skip' => 1])->json();

    expect(idsOn($page))->toBe(['uuid:hh-2'])
        ->and($page)->toHaveKey('@odata.nextLink');
});

it('nests repeats only when asked to expand and gives a repeat with no instances no key', function () {
    $api = centralApi();
    publishSyntheticForm($this->central);
    $this->central->submit('uuid:hh-1', [
        'hh_size' => 0,
        'location' => ['type' => 'Point', 'coordinates' => [10.5, 20.25, 300], 'properties' => ['accuracy' => 4.5]],
        'crop_rep' => [['crop' => 'maize', 'plot_rep' => []]],
        'asset_rep' => [],
    ]);

    $flat = $api->get(FAKED_FORM . '.svc/Submissions')->json('value.0');
    $expanded = $api->get(FAKED_FORM . '.svc/Submissions', ['$expand' => '*'])->json('value.0');
    $asText = $api->get(FAKED_FORM . '.svc/Submissions', ['$wkt' => 'true'])->json('value.0');

    expect($flat)->toHaveKey('crop_rep@odata.navigationLink')
        ->and($flat)->not->toHaveKey('crop_rep')
        ->and($expanded['crop_rep'][0])->toHaveKeys(['crop', '__id'])
        ->and($expanded['crop_rep'][0])->not->toHaveKey('plot_rep')
        ->and($expanded)->not->toHaveKey('asset_rep')
        ->and($expanded['hh_size'])->toBe(0)
        ->and($expanded['location']['properties']['accuracy'])->toBe(4.5)
        ->and($asText['location'])->toBe('POINT (10.5 20.25 300)');
});

it('keeps a rejected submission in the feed and stamps updatedAt when it is reviewed', function () {
    $api = centralApi();
    publishSyntheticForm($this->central);
    $this->central->submit('uuid:hh-1', ['hh_size' => 4]);

    $reviewed = $api->patch(FAKED_FORM . '/submissions/uuid:hh-1', ['reviewState' => 'rejected']);

    $system = $api->get(FAKED_FORM . '.svc/Submissions')->json('value.0.__system');

    expect($reviewed->json('reviewState'))->toBe('rejected')
        ->and($system['reviewState'])->toBe('rejected')
        ->and($system['updatedAt'])->not->toBeNull()
        ->and($system['edits'])->toBe(0);
});

it('shows a late attachment in the counts only, and answers a missing file like an unknown one', function () {
    $api = centralApi();
    publishSyntheticForm($this->central);
    $this->central->submit('uuid:hh-1', ['photo' => 'photo.jpg'], attachments: ['photo.jpg' => null]);

    $notYetUploaded = $api->get(FAKED_FORM . '/submissions/uuid:hh-1/attachments/photo.jpg');
    $unknownName = $api->get(FAKED_FORM . '/submissions/uuid:hh-1/attachments/never-expected.jpg');
    $before = $api->get(FAKED_FORM . '.svc/Submissions')->json('value.0.__system');

    $this->central->uploadAttachment('uuid:hh-1', 'photo.jpg', 'synthetic-jpeg-bytes');

    $after = $api->get(FAKED_FORM . '.svc/Submissions')->json('value.0.__system');

    expect($notYetUploaded->status())->toBe(404)
        ->and($notYetUploaded->json())->toBe($unknownName->json())
        ->and([$before['attachmentsPresent'], $before['attachmentsExpected']])->toBe([0, 1])
        ->and([$after['attachmentsPresent'], $after['updatedAt']])->toBe([1, null])
        ->and($api->get(FAKED_FORM . '/submissions/uuid:hh-1/attachments')->json())->toBe([['name' => 'photo.jpg', 'exists' => true]])
        ->and($api->get(FAKED_FORM . '/submissions/uuid:hh-1/attachments/photo.jpg')->body())->toBe('synthetic-jpeg-bytes');
});

it('stamps a submission with the version live when it was made and still takes the previous version afterwards', function () {
    $api = centralApi();
    publishSyntheticForm($this->central);
    $this->central->submit('uuid:hh-on-version-one', ['hh_size' => 1]);

    $api->post(FAKED_FORM . '/draft');
    $api->post(FAKED_FORM . '/draft/publish?version=2026020202');
    $this->central->submit('uuid:hh-on-version-two', ['hh_size' => 2]);
    $this->central->submit('uuid:hh-late-on-version-one', ['hh_size' => 3], formVersion: '2026010101');

    $versions = array_column($api->get(FAKED_FORM . '.svc/Submissions')->json('value'), '__system', '__id');

    expect(array_map(fn (array $system) => $system['formVersion'], $versions))->toBe([
        'uuid:hh-late-on-version-one' => '2026010101',
        'uuid:hh-on-version-two' => '2026020202',
        'uuid:hh-on-version-one' => '2026010101',
    ]);
});

it('refuses a filter on anything but system fields with 501.5', function () {
    $api = centralApi();
    publishSyntheticForm($this->central);

    expect($api->get(FAKED_FORM . '.svc/Submissions', ['$filter' => "hh_size eq '4'"])->json('code'))->toBe(501.5);
});

// ─── Entity lists ────────────────────────────────────────────────────────────

it('creates an entity list once and its properties once (documented)', function () {
    $api = centralApi();

    $created = $api->post('/projects/7/datasets', ['name' => 'farms']);
    $api->post('/projects/7/datasets/farms/properties', ['name' => 'village']);

    expect($created->json('name'))->toBe('farms')
        ->and($api->post('/projects/7/datasets', ['name' => 'farms'])->json('code'))->toBe(409.3)
        ->and($api->post('/projects/7/datasets/farms/properties', ['name' => 'village'])->json('code'))->toBe(409.3)
        ->and(array_column($api->get('/projects/7/datasets/farms')->json('properties'), 'name'))->toBe(['village'])
        ->and(array_column($api->get('/projects/7/datasets')->json(), 'name'))->toBe(['farms']);
});

it('versions an entity on update, refuses a stale base version and drops a deleted entity (documented)', function () {
    $api = centralApi();
    $this->central->hasEntityList(7, 'farms', ['village', 'area_ha']);
    $farm = '/projects/7/datasets/farms/entities/11111111-1111-4111-8111-111111111111';

    $api->post('/projects/7/datasets/farms/entities', ['uuid' => '11111111-1111-4111-8111-111111111111', 'label' => 'Synthetic Farm One', 'data' => ['village' => 'v_upper_1']]);

    $updated = $api->patch("{$farm}?baseVersion=1", ['data' => ['area_ha' => '0']]);
    $stale = $api->patch("{$farm}?baseVersion=1", ['label' => 'Stale']);
    $withoutBase = $api->patch($farm, ['label' => 'No base version']);
    $forced = $api->patch("{$farm}?force=true", ['label' => 'Synthetic Farm One (renamed)']);
    $duplicate = $api->post('/projects/7/datasets/farms/entities', ['uuid' => '11111111-1111-4111-8111-111111111111', 'label' => 'Again']);

    expect($updated->json('currentVersion'))->toMatchArray(['version' => 2, 'baseVersion' => 1, 'data' => ['village' => 'v_upper_1', 'area_ha' => '0']])
        ->and($stale->json('code'))->toBe(409.15)
        ->and($withoutBase->json('code'))->toBe(400.2)
        ->and($forced->json('currentVersion.version'))->toBe(3)
        ->and($duplicate->json('code'))->toBe(409.3)
        ->and($api->delete($farm)->json('success'))->toBeTrue()
        ->and($api->get($farm)->json('code'))->toBe(404.1)
        ->and($api->get('/projects/7/datasets/farms/entities')->json())->toBe([]);
});

it('lists an entity a submission created next to the ones the platform pushed (documented)', function () {
    $api = centralApi();
    $this->central->hasEntityList(7, 'farms', ['village']);
    $this->central->hasEntity(7, 'farms', '22222222-2222-4222-8222-222222222222', 'Synthetic Farm Two', ['village' => 'v_lower_1']);

    $api->post('/projects/7/datasets/farms/entities', [
        'source' => ['name' => 'synthetic-bulk', 'size' => 1],
        'entities' => [['uuid' => '11111111-1111-4111-8111-111111111111', 'label' => 'Synthetic Farm One', 'data' => ['village' => 'v_upper_1']]],
    ]);

    $feed = $api->get('/projects/7/datasets/farms.svc/Entities', ['$count' => 'true'])->json();

    expect(array_column($api->get('/projects/7/datasets/farms/entities')->json(), 'uuid'))->toEqualCanonicalizing(['11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222'])
        ->and($feed['@odata.count'])->toBe(2)
        ->and(array_column($feed['value'], 'village', '__id'))->toMatchArray(['22222222-2222-4222-8222-222222222222' => 'v_lower_1']);
});

// ─── What C6 added: the deploy and publish of a build (recorded on ODK Central: see tests/fixtures/README.md) ───

it('copies the published version into a new draft, its attachments included, under a new draft token', function () {
    $api = centralApi();
    uploadFormToCentral(7, 'template-v1.xlsx');
    centralApi()->withBody('synthetic logo', 'image/png')->post(FAKED_FORM . '/draft/attachments/logo.png');
    $firstToken = $api->get(FAKED_FORM . '/draft')->json('draftToken');
    $api->post(FAKED_FORM . '/draft/publish?version=2026010101');

    $restored = $api->post(FAKED_FORM . '/draft');

    expect($restored->json('success'))->toBeTrue()
        ->and($this->central->draftOf(7, 'synthetic_household_survey'))->toMatchArray([
            'version' => '2026010101',
            'attachments' => ['farms.csv' => null, 'logo.png' => md5('synthetic logo'), 'villages.csv' => null],
        ])
        ->and($this->central->draftOf(7, 'synthetic_household_survey')['draftToken'])->toBeString()->not->toBe($firstToken)
        ->and($this->central->versionsOf(7, 'synthetic_household_survey'))->toBe(['2026010101']);
});

it('answers 400.16 to an upload it was told to warn about, stores nothing, and accepts the same upload with the warnings waived', function () {
    $xlsx = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    $this->central->warnOnUpload('synthetic_household_survey', ['xlsFormWarnings' => ['Synthetic warning'], 'workflowWarnings' => []]);

    $warned = centralApi()->withBody(workbookFixture('template-v1.xlsx'), $xlsx)->post('/projects/7/forms?publish=false&ignoreWarnings=false');
    $stored = $this->central->draftOf(7, 'synthetic_household_survey');
    $waived = centralApi()->withBody(workbookFixture('template-v1.xlsx'), $xlsx)->post('/projects/7/forms?publish=false&ignoreWarnings=true');

    expect($warned->json('code'))->toBe(400.16)
        ->and($warned->json('details.warnings.xlsFormWarnings'))->toBe(['Synthetic warning'])
        ->and($stored)->toBeNull()
        ->and($waived->status())->toBe(200)
        ->and($this->central->draftOf(7, 'synthetic_household_survey')['version'])->toBe('2026010101');
});

it('answers 400.15 to every upload of a form it was told to reject, waived or not', function () {
    $xlsx = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    $this->central->rejectUpload('synthetic_household_survey', 'Synthetic conversion error');

    $rejected = centralApi()->withBody(workbookFixture('template-v1.xlsx'), $xlsx)->post('/projects/7/forms?publish=false&ignoreWarnings=true');

    expect($rejected->json('code'))->toBe(400.15)
        ->and($rejected->json('details'))->toBe(['error' => 'Synthetic conversion error', 'warnings' => null])
        ->and($this->central->draftOf(7, 'synthetic_household_survey'))->toBeNull()
        ->and($this->central->versionsOf(7, 'synthetic_household_survey'))->toBe([]);
});

it('does what a request asks and then kills the process that asked', function () {
    $api = centralApi();
    $this->central->dieAfter('POST', '/projects');

    expect(fn () => $api->post('/projects', ['name' => 'Synthetic Team Project']))->toThrow(WorkerKilled::class)
        ->and($api->get('/projects')->json())->toHaveCount(2)
        ->and($api->post('/projects', ['name' => 'Another Synthetic Project'])->status())->toBe(200);
});

it('lists the app users assigned to one form', function () {
    $api = centralApi();
    publishSyntheticForm($this->central);
    $first = $api->post('/projects/7/app-users', ['displayName' => 'Synthetic Enumerator'])->json('id');
    $second = $api->post('/projects/7/app-users', ['displayName' => 'Another Synthetic Enumerator'])->json('id');
    $api->post(FAKED_FORM . "/assignments/app-user/{$second}");

    expect($this->central->assignedAppUsers(7, 'synthetic_household_survey'))->toBe([$second])
        ->and($first)->not->toBe($second);
});
