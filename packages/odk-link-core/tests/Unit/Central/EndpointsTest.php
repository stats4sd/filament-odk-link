<?php

/*
 * C5 design, section 3.1: the typed endpoints hold every URL. Each case states the request an endpoint method
 * sends and the few statuses it reads as an answer. Holds the three cases of the old OdkFormServiceTest that
 * C5 restores: the draft details and the two deletes (L88, P17), and the draft attachment list of the old
 * OdkFormMediaServiceTest, with the six form methods C6 adds. The role in every assignment URL is `app-user`,
 * on a form: no endpoint can give an app user a role on a project (P1).
 */

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Stats4sd\OdkLink\Core\Central\AppUsersEndpoint;
use Stats4sd\OdkLink\Core\Central\AssignmentsEndpoint;
use Stats4sd\OdkLink\Core\Central\CentralFailure;
use Stats4sd\OdkLink\Core\Central\FormsEndpoint;
use Stats4sd\OdkLink\Core\Central\ProjectsEndpoint;
use Stats4sd\OdkLink\Core\Central\RemoteAppUser;
use Stats4sd\OdkLink\Core\Central\RemoteAttachment;
use Stats4sd\OdkLink\Core\Central\RemoteForm;
use Stats4sd\OdkLink\Core\Central\RemoteProject;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

const ENDPOINT_FORM = 'synthetic_household_survey';

function expectCentralRequest(string $method, string $url): void
{
    Http::assertSent(fn (Request $request) => $request->method() === $method && $request->url() === "https://odk.test/v1{$url}");
}

beforeEach(function () {
    $this->central = (new FakeOdkCentral)->hasProject(7, 'Synthetic Project')->fake();
});

describe('projects', function () {
    it('lists every project with GET /projects', function () {
        $this->central->hasProject(9, 'Another Synthetic Project');

        $projects = app(ProjectsEndpoint::class)->list();

        expect(array_map(fn (RemoteProject $project) => [$project->id, $project->name, $project->archived], $projects))
            ->toBe([[7, 'Synthetic Project', false], [9, 'Another Synthetic Project', false]]);
        expectCentralRequest('GET', '/projects');
    });

    it('reads one project with GET /projects/{id}, and answers null when ODK Central has none', function () {
        $found = app(ProjectsEndpoint::class)->find(7);
        $missing = app(ProjectsEndpoint::class)->find(8);

        expect($found)->toBeInstanceOf(RemoteProject::class)
            ->and($found->id)->toBe(7)
            ->and($found->description)->toBeNull()
            ->and($missing)->toBeNull();
        expectCentralRequest('GET', '/projects/7');
        expectCentralRequest('GET', '/projects/8');
    });

    it('creates a project with POST /projects, sending its name and description', function () {
        $created = app(ProjectsEndpoint::class)->create('Synthetic Team Project', "Managed by the platform.\nodk-link:synthetic");

        expect($created->id)->toBe(8)
            ->and($created->name)->toBe('Synthetic Team Project')
            ->and($created->description)->toBe("Managed by the platform.\nodk-link:synthetic")
            ->and($created->archived)->toBeFalse();

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://odk.test/v1/projects'
            && $request->data() === ['name' => 'Synthetic Team Project', 'description' => "Managed by the platform.\nodk-link:synthetic"]);
    });

    it('reads an archived project as archived, and a project ODK Central never archived as open', function (mixed $archived, bool $expected) {
        expect(RemoteProject::fromResponse(['id' => 7, 'name' => 'Synthetic Project', 'archived' => $archived])->archived)->toBe($expected);
    })->with([[true, true], [false, false], [null, false]]);

    it('does not take the 404 page of a proxy for a project that is gone', function () {
        $this->central->failNext('GET', '/projects/7', 404);

        expect(fn () => app(ProjectsEndpoint::class)->find(7))
            ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->failure)->toBe(CentralFailure::NotFound));
    });

    it('fails with central_unexpected_response when a project comes without its id or its name', function (array $body) {
        expect(fn () => RemoteProject::fromResponse($body))
            ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->failure)->toBe(CentralFailure::UnexpectedResponse));
    })->with([
        'no id' => [['name' => 'Synthetic Project']],
        'no name' => [['id' => 7]],
        'an id that is not a number' => [['id' => 'seven', 'name' => 'Synthetic Project']],
    ]);
});

describe('forms', function () {
    it('creates a form that has only a draft with POST …/forms?publish=false, and waives warnings only when told to', function (bool $ignoreWarnings, string $query) {
        $created = app(FormsEndpoint::class)->create(7, workbookPath('template-v1.xlsx'), $ignoreWarnings);

        expect($created)->toBeInstanceOf(RemoteForm::class)
            ->and($created->xmlFormId)->toBe(ENDPOINT_FORM)
            ->and($created->publishedAt)->toBeNull()
            ->and($created->draftToken)->not->toBeNull();

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === "https://odk.test/v1/projects/7/forms?{$query}"
            && $request->hasHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            && $request->body() === file_get_contents(workbookPath('template-v1.xlsx')));
    })->with([
        'by default' => [false, 'publish=false&ignoreWarnings=false'],
        'when told to' => [true, 'publish=false&ignoreWarnings=true'],
    ]);

    it('reads a form with GET …/forms/{id}, and answers null when the project has none', function () {
        uploadFormToCentral(7, 'template-v1.xlsx', publish: true);

        $found = app(FormsEndpoint::class)->find(7, ENDPOINT_FORM);

        expect($found->xmlFormId)->toBe(ENDPOINT_FORM)
            ->and($found->version)->toBe('2026010101')
            ->and($found->state)->toBe('open')
            ->and($found->publishedAt)->not->toBeNull()
            ->and(app(FormsEndpoint::class)->find(7, 'no_such_form'))->toBeNull();
        expectCentralRequest('GET', '/projects/7/forms/' . ENDPOINT_FORM);
    });

    // Restored from OdkFormServiceTest "getXlsformDraftDetails GETs the draft from ODK Central and returns the decoded JSON".
    it('reads the draft with GET …/forms/{id}/draft: its form id, draft token and version', function () {
        app(FormsEndpoint::class)->create(7, workbookPath('template-v1.xlsx'));

        $draft = app(FormsEndpoint::class)->draft(7, ENDPOINT_FORM);

        expect($draft->xmlFormId)->toBe(ENDPOINT_FORM)
            ->and($draft->draftToken)->toBeString()->not->toBe('')
            ->and($draft->version)->toBe('2026010101')
            ->and($draft->publishedAt)->toBeNull();
        expectCentralRequest('GET', '/projects/7/forms/' . ENDPOINT_FORM . '/draft');
    });

    it('answers null for the draft of a form that has none', function () {
        uploadFormToCentral(7, 'template-v1.xlsx', publish: true);

        expect(app(FormsEndpoint::class)->draft(7, ENDPOINT_FORM))->toBeNull();
    });

    it('replaces the draft with POST …/forms/{id}/draft, and waives warnings only when told to', function (bool $ignoreWarnings, string $query) {
        app(FormsEndpoint::class)->create(7, workbookPath('template-v1.xlsx'));
        $first = app(FormsEndpoint::class)->draft(7, ENDPOINT_FORM);

        app(FormsEndpoint::class)->replaceDraft(7, ENDPOINT_FORM, workbookPath('template-v2.xlsx'), $ignoreWarnings);

        expect(app(FormsEndpoint::class)->draft(7, ENDPOINT_FORM)->version)->toBe('2026020202')
            ->and($first->version)->toBe('2026010101');

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://odk.test/v1/projects/7/forms/' . ENDPOINT_FORM . "/draft?{$query}"
            && $request->body() === file_get_contents(workbookPath('template-v2.xlsx')));
    })->with([
        'by default' => [false, 'ignoreWarnings=false'],
        'when told to' => [true, 'ignoreWarnings=true'],
    ]);

    // Restored from OdkFormServiceTest "deleteForm DELETEs the form on ODK Central and returns true".
    it('deletes a form with DELETE …/forms/{id}', function () {
        uploadFormToCentral(7, 'template-v1.xlsx', publish: true);

        app(FormsEndpoint::class)->delete(7, ENDPOINT_FORM);

        expect(app(FormsEndpoint::class)->find(7, ENDPOINT_FORM))->toBeNull();
        expectCentralRequest('DELETE', '/projects/7/forms/' . ENDPOINT_FORM);
    });

    // Restored from OdkFormServiceTest "deleteForm returns true without re-throwing when ODK Central responds 404".
    it('takes a form ODK Central no longer has as deleted', function () {
        app(FormsEndpoint::class)->delete(7, 'no_such_form');

        expect($this->central->requests('DELETE', '/projects/7/forms/no_such_form'))->toHaveCount(1);
    });

    it('fails a delete that ODK Central refuses for any other reason', function () {
        uploadFormToCentral(7, 'template-v1.xlsx', publish: true);
        $this->central->failNext('DELETE', '/projects/7/forms/*', 403, 403.1, 'The authentication you provided does not have rights to perform that action.');

        expect(fn () => app(FormsEndpoint::class)->delete(7, ENDPOINT_FORM))
            ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->failure)->toBe(CentralFailure::Forbidden));
    });

    it('makes a draft of the published version with POST …/forms/{id}/draft and no body', function () {
        uploadFormToCentral(7, 'template-v1.xlsx', publish: true);

        app(FormsEndpoint::class)->restoreDraft(7, ENDPOINT_FORM);

        expect(app(FormsEndpoint::class)->draft(7, ENDPOINT_FORM)->version)->toBe('2026010101');
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://odk.test/v1/projects/7/forms/' . ENDPOINT_FORM . '/draft'
            && in_array($request->body(), ['', '[]', '{}'], true));
    });

    it('publishes the draft with POST …/forms/{id}/draft/publish, always naming the version', function () {
        app(FormsEndpoint::class)->create(7, workbookPath('template-v1.xlsx'));

        app(FormsEndpoint::class)->publish(7, ENDPOINT_FORM, '20261222101500.3');

        expect(app(FormsEndpoint::class)->find(7, ENDPOINT_FORM)->version)->toBe('20261222101500.3');
        expectCentralRequest('POST', '/projects/7/forms/' . ENDPOINT_FORM . '/draft/publish?version=20261222101500.3');
    });

    it('reads the fields of the draft with GET …/forms/{id}/draft/fields?odata=false', function () {
        app(FormsEndpoint::class)->create(7, workbookPath('template-v1.xlsx'));

        $fields = app(FormsEndpoint::class)->draftFields(7, ENDPOINT_FORM);

        expect($fields)->not->toBeEmpty()
            ->and($fields[0])->toHaveKeys(['path', 'name', 'type']);
        expectCentralRequest('GET', '/projects/7/forms/' . ENDPOINT_FORM . '/draft/fields?odata=false');
    });

    // Restored from OdkFormMediaServiceTest "getDraftAttachments GETs the draft attachment list from ODK Central".
    // The linking of entity lists that L93 asks for is C8's.
    it('reads what the draft expects with GET …/forms/{id}/draft/attachments: each name, whether ODK Central has it, and its hash', function () {
        app(FormsEndpoint::class)->create(7, workbookPath('template-v1.xlsx'));
        app(FormsEndpoint::class)->uploadDraftAttachment(7, ENDPOINT_FORM, 'logo.png', fileWith('synthetic logo'), 'image/png');

        $attachments = collect(app(FormsEndpoint::class)->draftAttachments(7, ENDPOINT_FORM))->keyBy('name');

        expect($attachments->keys()->sort()->values()->all())->toBe(['farms.csv', 'logo.png', 'villages.csv'])
            ->and($attachments['logo.png'])->toBeInstanceOf(RemoteAttachment::class)
            ->and([$attachments['logo.png']->exists, $attachments['logo.png']->blobExists, $attachments['logo.png']->datasetExists])->toBe([true, true, false])
            ->and($attachments['logo.png']->hash)->toBe(md5('synthetic logo'))
            ->and([$attachments['villages.csv']->exists, $attachments['villages.csv']->blobExists, $attachments['villages.csv']->hash])->toBe([false, false, null]);
        expectCentralRequest('GET', '/projects/7/forms/' . ENDPOINT_FORM . '/draft/attachments');
    });

    it('sends the bytes of one file with POST …/forms/{id}/draft/attachments/{name}, under its content type', function () {
        app(FormsEndpoint::class)->create(7, workbookPath('template-v1.xlsx'));

        app(FormsEndpoint::class)->uploadDraftAttachment(7, ENDPOINT_FORM, 'villages.csv', fileWith("name,label\nv1,Village"), 'text/csv');

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://odk.test/v1/projects/7/forms/' . ENDPOINT_FORM . '/draft/attachments/villages.csv'
            && $request->hasHeader('Content-Type', 'text/csv')
            && $request->body() === "name,label\nv1,Village");
    });

    it('counts the submissions of a form with GET …/forms/{id}.svc/Submissions?$top=0&$count=true', function () {
        uploadFormToCentral(7, 'template-v1.xlsx', publish: true);
        $this->central->useForm(7, ENDPOINT_FORM)->submit('uuid:synthetic-1', []);
        $this->central->submit('uuid:synthetic-2', []);

        expect(app(FormsEndpoint::class)->submissionCount(7, ENDPOINT_FORM))->toBe(2);
        expectCentralRequest('GET', '/projects/7/forms/' . ENDPOINT_FORM . '.svc/Submissions?%24top=0&%24count=true');
    });

    it('answers null for the submissions of a form ODK Central does not have published', function () {
        app(FormsEndpoint::class)->create(7, workbookPath('template-v1.xlsx'));

        expect(app(FormsEndpoint::class)->submissionCount(7, ENDPOINT_FORM))->toBeNull()
            ->and(app(FormsEndpoint::class)->submissionCount(7, 'no_such_form'))->toBeNull();
    });

    it('fails with central_unexpected_response when an attachment comes without its name, or a count without its number', function () {
        uploadFormToCentral(7, 'template-v1.xlsx', publish: true);
        $this->central->answerNext('GET', '/projects/7/forms/*.svc/Submissions', 200, '{"value":[]}', ['Content-Type' => 'application/json']);

        expect(fn () => RemoteAttachment::fromResponse(['type' => 'file']))
            ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->failure)->toBe(CentralFailure::UnexpectedResponse))
            ->and(fn () => app(FormsEndpoint::class)->submissionCount(7, ENDPOINT_FORM))
            ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->failure)->toBe(CentralFailure::UnexpectedResponse));
    });

    it('encodes a form id that is not safe in a URL', function () {
        expect(app(FormsEndpoint::class)->find(7, 'household survey?2026#a'))->toBeNull();

        expectCentralRequest('GET', '/projects/7/forms/household%20survey%3F2026%23a');
    });

    it('fails with central_unexpected_response when a form comes without its id', function () {
        expect(fn () => RemoteForm::fromResponse(['version' => '1']))
            ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->failure)->toBe(CentralFailure::UnexpectedResponse));
    });
});

describe('app users', function () {
    it('creates an app user with POST …/app-users, sending its display name, and reads its id and token', function () {
        $created = app(AppUsersEndpoint::class)->create(7, 'Synthetic Shared Device');

        $onCentral = centralApi()->get('/projects/7/app-users')->json(0);

        expect($created)->toBeInstanceOf(RemoteAppUser::class)
            ->and($created->id)->toBe($onCentral['id'])
            ->and($created->displayName)->toBe('Synthetic Shared Device')
            ->and($created->token)->toBe($onCentral['token']);

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://odk.test/v1/projects/7/app-users'
            && $request->data() === ['displayName' => 'Synthetic Shared Device']);
    });

    it('lists the app users of a project with GET …/app-users, each with its token', function () {
        $first = app(AppUsersEndpoint::class)->create(7, 'Synthetic Shared Device');
        $second = app(AppUsersEndpoint::class)->create(7, 'Synthetic Enumerator');
        $this->central->endAppUserSession($second->id);

        $listed = app(AppUsersEndpoint::class)->list(7);

        expect(array_map(fn (RemoteAppUser $appUser) => [$appUser->id, $appUser->displayName, $appUser->token], $listed))
            ->toBe([[$first->id, 'Synthetic Shared Device', $first->token], [$second->id, 'Synthetic Enumerator', null]]);
        expectCentralRequest('GET', '/projects/7/app-users');
    });

    it('revokes an app user with DELETE …/app-users/{id}', function () {
        $appUser = app(AppUsersEndpoint::class)->create(7, 'Synthetic Shared Device');

        app(AppUsersEndpoint::class)->revoke(7, $appUser->id);

        expect(app(AppUsersEndpoint::class)->list(7))->toBe([]);
        expectCentralRequest('DELETE', "/projects/7/app-users/{$appUser->id}");
    });

    it('takes an app user ODK Central no longer has as revoked', function () {
        app(AppUsersEndpoint::class)->revoke(7, 999);

        expect($this->central->requests('DELETE', '/projects/7/app-users/999'))->toHaveCount(1);
    });

    it('fails a revocation that ODK Central refuses for any other reason, the 404 page of a proxy included', function (int $status, ?float $code, CentralFailure $failure) {
        $appUser = app(AppUsersEndpoint::class)->create(7, 'Synthetic Shared Device');
        $this->central->failNext('DELETE', '/projects/7/app-users/*', $status, $code);

        expect(fn () => app(AppUsersEndpoint::class)->revoke(7, $appUser->id))
            ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->failure)->toBe($failure));
    })->with([
        'forbidden' => [403, 403.1, CentralFailure::Forbidden],
        'a 404 that is not ODK Central\'s own' => [404, null, CentralFailure::NotFound],
    ]);

    it('fails with central_unexpected_response when an app user comes without its id or its display name', function (array $body) {
        expect(fn () => RemoteAppUser::fromResponse($body))
            ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->failure)->toBe(CentralFailure::UnexpectedResponse));
    })->with([
        'no id' => [['displayName' => 'Synthetic Shared Device', 'token' => 'synthetic']],
        'no display name' => [['id' => 101, 'token' => 'synthetic']],
    ]);

    it('reads an app user without a usable token as having none', function (array $body) {
        expect(RemoteAppUser::fromResponse(['id' => 101, 'displayName' => 'Synthetic Shared Device', ...$body])->token)->toBeNull();
    })->with([
        'a null token' => [['token' => null]],
        'no token key' => [[]],
        'an empty token' => [['token' => '']],
    ]);
});

describe('assignments', function () {
    beforeEach(function () {
        uploadFormToCentral(7, 'template-v1.xlsx', publish: true);
        $this->actor = app(AppUsersEndpoint::class)->create(7, 'Synthetic Shared Device')->id;
        $this->assignments = '/projects/7/forms/' . ENDPOINT_FORM . '/assignments/app-user';
    });

    it('assigns an app user to a form with POST …/forms/{id}/assignments/app-user/{actor}, and to nothing else', function () {
        app(AssignmentsEndpoint::class)->assign(7, ENDPOINT_FORM, $this->actor);

        expect($this->central->formRolesOf(7, ENDPOINT_FORM, $this->actor))->toBe(['app-user'])
            ->and($this->central->projectRolesOf(7, $this->actor))->toBe([]);
        expectCentralRequest('POST', "{$this->assignments}/{$this->actor}");
    });

    it('takes an assignment ODK Central already has as made', function () {
        app(AssignmentsEndpoint::class)->assign(7, ENDPOINT_FORM, $this->actor);

        app(AssignmentsEndpoint::class)->assign(7, ENDPOINT_FORM, $this->actor);

        expect($this->central->requests('POST', "{$this->assignments}/{$this->actor}"))->toHaveCount(2)
            ->and($this->central->formRolesOf(7, ENDPOINT_FORM, $this->actor))->toBe(['app-user']);
    });

    it('fails an assignment to an actor or a form ODK Central does not have', function (Closure $call) {
        expect(fn () => $call($this->actor))
            ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->failure)->toBe(CentralFailure::NotFound));
    })->with([
        'no such actor' => [fn () => app(AssignmentsEndpoint::class)->assign(7, ENDPOINT_FORM, 999)],
        'no such form' => [fn (int $actor) => app(AssignmentsEndpoint::class)->assign(7, 'no_such_form', $actor)],
    ]);

    it('lists the actors assigned to a form with GET …/forms/{id}/assignments/app-user', function () {
        $other = app(AppUsersEndpoint::class)->create(7, 'Synthetic Enumerator')->id;
        app(AssignmentsEndpoint::class)->assign(7, ENDPOINT_FORM, $this->actor);
        app(AssignmentsEndpoint::class)->assign(7, ENDPOINT_FORM, $other);

        expect(app(AssignmentsEndpoint::class)->appUsersOf(7, ENDPOINT_FORM))->toBe([$this->actor, $other]);
        expectCentralRequest('GET', $this->assignments);
    });

    it('removes an assignment with DELETE …/forms/{id}/assignments/app-user/{actor}', function () {
        app(AssignmentsEndpoint::class)->assign(7, ENDPOINT_FORM, $this->actor);

        app(AssignmentsEndpoint::class)->unassign(7, ENDPOINT_FORM, $this->actor);

        expect(app(AssignmentsEndpoint::class)->appUsersOf(7, ENDPOINT_FORM))->toBe([]);
        expectCentralRequest('DELETE', "{$this->assignments}/{$this->actor}");
    });

    it('takes an assignment ODK Central does not have as removed', function () {
        app(AssignmentsEndpoint::class)->unassign(7, ENDPOINT_FORM, $this->actor);

        expect($this->central->requests('DELETE', "{$this->assignments}/{$this->actor}"))->toHaveCount(1);
    });

    it('fails with central_unexpected_response when an assigned actor comes without its id', function () {
        $this->central->answerNext('GET', $this->assignments, 200, json_encode([['displayName' => 'Synthetic Shared Device']]), ['Content-Type' => 'application/json']);

        expect(fn () => app(AssignmentsEndpoint::class)->appUsersOf(7, ENDPOINT_FORM))
            ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->failure)->toBe(CentralFailure::UnexpectedResponse));
    });

    it('offers no way to name a role or to assign on a project', function () {
        $methods = collect((new ReflectionClass(AssignmentsEndpoint::class))->getMethods(ReflectionMethod::IS_PUBLIC))
            ->reject(fn (ReflectionMethod $method) => $method->isConstructor())
            ->mapWithKeys(fn (ReflectionMethod $method) => [$method->getName() => array_map(fn (ReflectionParameter $parameter) => $parameter->getName(), $method->getParameters())])
            ->all();

        expect($methods)->toBe([
            'appUsersOf' => ['project', 'xmlFormId'],
            'assign' => ['project', 'xmlFormId', 'actorId'],
            'unassign' => ['project', 'xmlFormId', 'actorId'],
        ]);
    });
});
