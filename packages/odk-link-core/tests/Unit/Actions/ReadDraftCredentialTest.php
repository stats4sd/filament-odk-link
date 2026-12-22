<?php

/*
 * C6 design, section 6.4: the only way a draft token leaves a build. It is given for a current draft of an
 * open form, to someone who may view the owner's deployments, and it asks nothing of ODK Central.
 */

use Stats4sd\OdkLink\Core\Actions\ReadDraftCredential;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\DraftCredential;
use Stats4sd\OdkLink\Core\Exceptions\DeployRefused;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

beforeEach(function () {
    prepareImports();
    $this->central = (new FakeOdkCentral)->fake();
    [$this->form, $this->template, $this->team] = buildableForm();
    expectSucceeded(deploy($this->form));
    $this->form->refresh();
});

it('is guarded as a view of the deployed forms of the owner', function () {
    expectGuarded(fn (Actor $by) => app(ReadDraftCredential::class)->handle($by, $this->form), Ability::FormsDeploy, $this->form, Access::View);
});

it('gives the address a device tries the draft at, and the settings for a QR code, without a request', function () {
    $token = draftOnCentral($this->central, $this->form)['draftToken'];

    $sent = centralRequestsDuring($this->central, function () use (&$credential) {
        $credential = app(ReadDraftCredential::class)->handle(asSystem(), $this->form);
    });

    $serverUrl = "https://odk.test/v1/test/{$token}/projects/" . centralProjectOf($this->form) . "/forms/{$this->form->central_form_id}/draft";
    $settings = json_decode((string) gzuncompress((string) base64_decode($credential->qrPayload(), true)), true);

    expect($sent)->toBe([])
        ->and($credential)->toBeInstanceOf(DraftCredential::class)
        ->and($credential->serverUrl())->toBe($serverUrl)
        ->and($credential->formTitle)->toBe($this->form->title)
        ->and($credential->collectSettings()['general'])->toBe(['server_url' => $serverUrl])
        ->and($settings)->toBe(['general' => ['server_url' => $serverUrl], 'project' => ['name' => $this->form->title], 'admin' => []])
        ->and(gzuncompress((string) base64_decode($credential->qrPayload(), true)))->toContain('"admin":{}');
});

it('gives the token of the draft ODK Central made after a publish', function () {
    $beforePublish = app(ReadDraftCredential::class)->handle(asSystem(), $this->form)->serverUrl();
    expectSucceeded(publish($this->form));

    $afterPublish = app(ReadDraftCredential::class)->handle(asSystem(), $this->form->refresh())->serverUrl();

    expect($afterPublish)->not->toBe($beforePublish)
        ->and($afterPublish)->toContain('/v1/test/' . draftOnCentral($this->central, $this->form)['draftToken'] . '/projects/');
});

it('has no JSON or string form that would carry the token', function () {
    $credential = app(ReadDraftCredential::class)->handle(asSystem(), $this->form);

    expect($credential)->not->toBeInstanceOf(JsonSerializable::class)
        ->and($credential)->not->toBeInstanceOf(Stringable::class)
        ->and(json_encode($credential))->toBe(json_encode(['formTitle' => $this->form->title]));
});

it('refuses with draft_not_current unless the draft can be tested', function (Closure $change) {
    $form = $change($this) ?? $this->form;

    expect(fn () => app(ReadDraftCredential::class)->handle(asSystem(), $form))
        ->toThrow(fn (DeployRefused $refused) => expect($refused->reason())->toBe(DeployRefused::DraftNotCurrent)
            ->and($refused->getMessage())->toBe(__('odk-link::forms.refusals.draft_not_current')));
})->with([
    'the form changed since the draft was sent' => [function (object $test) {
        app(MarkFormsStale::class)->forForms([$test->form->id], MarkFormsStale::OWNER_TEXT);
    }],
    'the form is closed' => [function (object $test) {
        $test->form->forceFill(['closed_at' => now()])->save();
    }],
    'the form was never deployed' => [fn () => Form::factory()->create()],
    'a draft recorded without a token' => [fn () => Form::factory()->withDraft()->create()],
]);

it('refuses a form that is gone', function () {
    $form = Form::factory()->create();
    $form->delete();

    expect(fn () => app(ReadDraftCredential::class)->handle(asSystem(), $form))->toThrow(OwnerMismatch::class);
});

it('refuses with the precondition of the check when ODK Central is not configured', function () {
    config()->set('odk-link.odk.url', null);

    expect(fn () => app(ReadDraftCredential::class)->handle(asSystem(), $this->form))
        ->toThrow(fn (MissingPrecondition $missing) => expect($missing->preconditionCode())->toBe('central.url'));
});
