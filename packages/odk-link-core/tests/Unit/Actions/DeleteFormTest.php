<?php

/*
 * C6 design, "DeleteForm on Central" (P17): a form that was sent to ODK Central is deleted there too, and
 * only after the local delete has committed. ODK Central is asked first whether it holds submissions. The
 * local guard, the gate and what the delete removes are in `Unit/Deletion/DeletionGuardTest`.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stats4sd\OdkLink\Core\Actions\DeleteForm;
use Stats4sd\OdkLink\Core\Central\CentralFailure;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\DeletionRefused;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

beforeEach(function () {
    prepareImports();
    $this->central = (new FakeOdkCentral)->fake();
    [$this->form, $this->template, $this->team] = buildableForm();
});

it('deletes the form on Central only after the local delete has committed', function () {
    expectSucceeded(publish($this->form));
    $project = centralProjectOf($this->form);
    $route = "/projects/{$project}/forms/{$this->form->central_form_id}";
    $rowsWhenCentralWasAsked = null;
    $this->central->duringNext('DELETE', $route, function () use (&$rowsWhenCentralWasAsked) {
        $rowsWhenCentralWasAsked = [Form::query()->whereKey($this->form->id)->count(), FormBuild::query()->where('form_id', $this->form->id)->count(), DB::transactionLevel()];
    });
    $outside = DB::transactionLevel();

    $sent = centralRequestsDuring($this->central, function () use (&$impact) {
        $impact = app(DeleteForm::class)->handle(asSystem(), $this->form->refresh());
    });

    expect($sent)->toBe(["GET {$route}.svc/Submissions", "DELETE {$route}"])
        ->and($rowsWhenCentralWasAsked)->toBe([0, 0, $outside])
        ->and($impact->canDelete())->toBeTrue()
        ->and(centralApi()->get($route)->status())->toBe(404);
});

it('leaves the form on ODK Central when the transaction around the delete rolls back', function () {
    expectSucceeded(deploy($this->form));
    $route = '/projects/' . centralProjectOf($this->form) . "/forms/{$this->form->central_form_id}";

    DB::beginTransaction();
    app(DeleteForm::class)->handle(asSystem(), $this->form->refresh());
    DB::rollBack();

    expect($this->central->requests('DELETE', $route))->toBe([])
        ->and(Form::query()->whereKey($this->form->id)->exists())->toBeTrue()
        ->and(draftOnCentral($this->central, $this->form))->not->toBeNull();
});

it('refuses with submissions_on_central while ODK Central holds a submission, and removes nothing', function () {
    expectSucceeded(publish($this->form));
    $project = centralProjectOf($this->form);
    $this->central->useForm($project, $this->form->central_form_id)->submit('uuid:synthetic-1', []);
    $this->central->submit('uuid:synthetic-2', []);

    expect(fn () => app(DeleteForm::class)->handle(asSystem(), $this->form->refresh()))
        ->toThrow(function (DeletionRefused $refused) {
            expect($refused->blockerCodes())->toBe(['submissions_on_central'])
                ->and($refused->impact->toArray()['blockers'][0]['count'])->toBe(2);
        });

    expect(Form::query()->whereKey($this->form->id)->exists())->toBeTrue()
        ->and(FormBuild::query()->where('form_id', $this->form->id)->count())->toBe(1)
        ->and($this->central->requests('DELETE'))->toBe([])
        ->and(versionsOnCentral($this->central, $this->form))->toHaveCount(1)
        ->and(trans_choice('odk-link::deletion.blockers.submissions_on_central', 2, ['count' => 2]))->toBe('ODK Central holds 2 submissions for it.');
});

it('deletes nothing while ODK Central cannot be asked', function () {
    expectSucceeded(publish($this->form));
    $this->central->failNext('GET', '/projects/*/forms/*.svc/Submissions', 503, times: 10);

    expect(fn () => app(DeleteForm::class)->handle(asSystem(), $this->form->refresh()))
        ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->failure)->toBe(CentralFailure::Unavailable))
        ->and(Form::query()->whereKey($this->form->id)->exists())->toBeTrue()
        ->and($this->central->requests('DELETE'))->toBe([]);
});

it('makes no request for a form that was never deployed', function () {
    projectOnCentral($this->team);

    $sent = centralRequestsDuring($this->central, fn () => app(DeleteForm::class)->handle(asSystem(), $this->form));

    expect($sent)->toBe([])
        ->and(Form::query()->whereKey($this->form->id)->exists())->toBeFalse();
});

it('deletes a form that was sent as a draft only: ODK Central has no submissions feed for it', function () {
    expectSucceeded(deploy($this->form));
    $route = '/projects/' . centralProjectOf($this->form) . "/forms/{$this->form->central_form_id}";

    app(DeleteForm::class)->handle(asSystem(), $this->form->refresh());

    expect(Form::query()->whereKey($this->form->id)->exists())->toBeFalse()
        ->and(centralApi()->get("{$route}/draft")->status())->toBe(404);
});

it('logs a delete ODK Central refused and still returns what was removed', function () {
    expectSucceeded(deploy($this->form));
    $project = centralProjectOf($this->form);
    $token = draftOnCentral($this->central, $this->form)['draftToken'];
    $this->central->failNext('DELETE', '/projects/*/forms/*', 403, 403.1, 'The authentication you provided does not have rights to perform that action.');
    Log::spy();

    $impact = app(DeleteForm::class)->handle(asSystem(), $this->form->refresh());

    expect($impact->canDelete())->toBeTrue()
        ->and(Form::query()->whereKey($this->form->id)->exists())->toBeFalse()
        ->and(draftOnCentral($this->central, $this->form))->not->toBeNull();

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'form_left_on_central')
        && $context['central_project_id'] === $project
        && $context['central_form_id'] === $this->form->central_form_id
        && $context['form_id'] === $this->form->id
        && ! str_contains((string) json_encode($context), $token));
});
