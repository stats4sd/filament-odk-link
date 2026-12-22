<?php

/*
 * C5 design, section 3.1: the typed endpoints hold every URL. Each case states the request an endpoint method
 * sends and the few statuses it reads as an answer. Holds the three cases of the old OdkFormServiceTest that
 * C5 restores: the draft details and the two deletes (L88, P17).
 */

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Stats4sd\OdkLink\Core\Central\CentralFailure;
use Stats4sd\OdkLink\Core\Central\FormsEndpoint;
use Stats4sd\OdkLink\Core\Central\ProjectsEndpoint;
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

    it('encodes a form id that is not safe in a URL', function () {
        expect(app(FormsEndpoint::class)->find(7, 'household survey?2026#a'))->toBeNull();

        expectCentralRequest('GET', '/projects/7/forms/household%20survey%3F2026%23a');
    });

    it('fails with central_unexpected_response when a form comes without its id', function () {
        expect(fn () => RemoteForm::fromResponse(['version' => '1']))
            ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->failure)->toBe(CentralFailure::UnexpectedResponse));
    });
});
