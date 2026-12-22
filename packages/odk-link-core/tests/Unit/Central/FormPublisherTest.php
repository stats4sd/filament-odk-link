<?php

/*
 * C6 design, section 6.3: `Central\FormPublisher` makes a build's version the live one, once. It looks before
 * it sends and reads once after an answer it cannot trust, so an unchanged build is never published twice
 * (L58, F38, P18).
 */

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Stats4sd\OdkLink\Core\Central\CentralFailure;
use Stats4sd\OdkLink\Core\Central\FormPublisher;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\DeploymentFailed;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

beforeEach(function () {
    prepareImports();
    $this->central = (new FakeOdkCentral)->fake();
    [$this->form, $this->template] = buildableForm();
    $this->build = buildReadyToSend($this->form);
    sendDraft($this->build);
    $this->formRoute = '/projects/' . centralProjectOf($this->form) . "/forms/{$this->form->central_form_id}";
});

it('publishes the draft under the version of the build, named in the request', function () {
    expect(app(FormPublisher::class)->isLive($this->build))->toBeFalse();

    app(FormPublisher::class)->publish($this->build);

    expect(versionsOnCentral($this->central, $this->form))->toBe([$this->build->central_version])
        ->and(app(FormPublisher::class)->isLive($this->build))->toBeTrue();

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && str_ends_with($request->url(), "/draft/publish?version={$this->build->central_version}"));
});

it('sends nothing when the version is already live', function () {
    app(FormPublisher::class)->publish($this->build);

    $sent = centralRequestsDuring($this->central, fn () => app(FormPublisher::class)->publish($this->build));

    expect($sent)->toBe(["GET {$this->formRoute}"])
        ->and(versionsOnCentral($this->central, $this->form))->toBe([$this->build->central_version]);
});

it('reads once after a lost answer and does not publish again', function () {
    $this->central->loseAnswerOf('POST', "{$this->formRoute}/draft/publish");

    $sent = centralRequestsDuring($this->central, fn () => app(FormPublisher::class)->publish($this->build));

    expect($sent)->toBe(["GET {$this->formRoute}", "POST {$this->formRoute}/draft/publish", "GET {$this->formRoute}"])
        ->and(versionsOnCentral($this->central, $this->form))->toBe([$this->build->central_version]);
});

it('fails after an unanswered publish that ODK Central did not act on, without sending it again', function () {
    $this->central->timeOutNext('POST', "{$this->formRoute}/draft/publish");

    expect(fn () => app(FormPublisher::class)->publish($this->build))
        ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->outcomeUnknown)->toBeTrue())
        ->and($this->central->requests('POST', "{$this->formRoute}/draft/publish"))->toHaveCount(1)
        ->and(versionsOnCentral($this->central, $this->form))->toBe([]);
});

it('takes a version ODK Central says it has had as published when it is what is live', function () {
    centralApi()->post("{$this->formRoute}/draft/publish?version={$this->build->central_version}");
    centralApi()->post("{$this->formRoute}/draft");
    // The read before the publish still shows the version before, as when another run published in between.
    $stale = json_encode(['xmlFormId' => $this->form->central_form_id, 'version' => 'an-earlier-version', 'state' => 'open', 'publishedAt' => '2026-01-01T00:00:00.000Z']);
    $this->central->answerNext('GET', $this->formRoute, 200, (string) $stale, ['Content-Type' => 'application/json']);

    $sent = centralRequestsDuring($this->central, fn () => app(FormPublisher::class)->publish($this->build));

    expect($sent)->toBe(["GET {$this->formRoute}", "POST {$this->formRoute}/draft/publish", "GET {$this->formRoute}"])
        ->and(versionsOnCentral($this->central, $this->form))->toBe([$this->build->central_version]);
});

it('fails with version_conflict when ODK Central has had the version and something else is live', function () {
    centralApi()->post("{$this->formRoute}/draft/publish?version={$this->build->central_version}");
    centralApi()->post("{$this->formRoute}/draft");
    centralApi()->post("{$this->formRoute}/draft/publish?version=published-by-hand");
    centralApi()->post("{$this->formRoute}/draft");

    expect(fn () => app(FormPublisher::class)->publish($this->build))->toThrow(function (DeploymentFailed $failed) {
        expect($failed->failureCode())->toBe(DeploymentFailed::VersionConflict)
            ->and($failed->central['code'])->toBe('409.6')
            ->and($failed->getMessage())->toBe(__('odk-link::operations.failures.version_conflict'));
    });

    expect($this->central->requests('POST', "{$this->formRoute}/draft/publish"))->toHaveCount(3)
        ->and(versionsOnCentral($this->central, $this->form))->toBe([$this->build->central_version, 'published-by-hand']);
});

it('lets any other refusal out as it is', function () {
    $this->central->failNext('POST', "{$this->formRoute}/draft/publish", 403, 403.1, 'The authentication you provided does not have rights to perform that action.');

    expect(fn () => app(FormPublisher::class)->publish($this->build))
        ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->failure)->toBe(CentralFailure::Forbidden))
        ->and(versionsOnCentral($this->central, $this->form))->toBe([]);
});
