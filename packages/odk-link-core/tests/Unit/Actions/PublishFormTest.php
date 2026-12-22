<?php

/*
 * C6 design, sections 7.1 and 9: the start of a publish. Everything is decided before a run exists, and the
 * request resolves, validates and sends nothing: the job does. One build lock per form covers a deploy and a
 * publish (L30).
 */

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Queue;
use Stats4sd\OdkLink\Core\Actions\DeployDraft;
use Stats4sd\OdkLink\Core\Actions\PublishForm;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Contracts\PlatformUser;
use Stats4sd\OdkLink\Core\Exceptions\DeployRefused;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OperationAlreadyRunning;
use Stats4sd\OdkLink\Core\Jobs\PublishFormJob;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Operations\LockKind;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

beforeEach(function () {
    $this->central = (new FakeOdkCentral)->fake();
    Queue::fake();
});

it('is guarded as a change to the form', function () {
    $form = Form::factory()->create();

    expectGuarded(fn (Actor $by) => app(PublishForm::class)->handle($by, $form), Ability::FormsPublish, $form, Access::Change);
});

it('queues one run that carries ids, and resolves and sends nothing in the request', function () {
    $form = Form::factory()->create();

    $operation = app(PublishForm::class)->handle(asSystem(), $form);

    expect($operation->type)->toBe(OperationType::Publish)
        ->and($operation->status)->toBe(OperationStatus::Queued)
        ->and($operation->lock_kind)->toBe(LockKind::FormBuild)
        ->and($operation->owner_id)->toBe($form->owner_id)
        ->and($this->central->requests())->toBe([])
        ->and(FormBuild::query()->count())->toBe(0);

    Queue::assertPushedOn(config('odk-link.operations.queue'), PublishFormJob::class, fn (PublishFormJob $job) => [$job->operationId, $job->subjectId, $job->ownerId] === [$operation->id, $form->id, $form->owner_id]);
    Queue::assertCount(1);
});

it('refuses a second deploy or a publish while one is queued or running', function () {
    $form = Form::factory()->create();
    $first = app(PublishForm::class)->handle(asSystem(), $form);

    $refusals = fn (): array => [
        rescue(fn () => app(DeployDraft::class)->handle(asSystem(), $form), fn (Throwable $thrown) => $thrown::class, report: false),
        rescue(fn () => app(PublishForm::class)->handle(asSystem(), $form), fn (Throwable $thrown) => $thrown::class, report: false),
    ];

    $whileQueued = $refusals();
    operations()->claim($first->id);
    $whileRunning = $refusals();

    expect($whileQueued)->toBe([OperationAlreadyRunning::class, OperationAlreadyRunning::class])
        ->and($whileRunning)->toBe([OperationAlreadyRunning::class, OperationAlreadyRunning::class])
        ->and(Operation::query()->count())->toBe(1);
    Queue::assertCount(1);
});

it('refuses a closed form, also one closed since the caller loaded it, and starts nothing', function (Closure $closed) {
    $form = $closed();

    expect(fn () => app(PublishForm::class)->handle(asSystem(), $form))
        ->toThrow(fn (DeployRefused $refused) => expect($refused->reason())->toBe(DeployRefused::FormClosed)
            ->and($refused->getMessage())->toBe(__('odk-link::forms.refusals.form_closed')))
        ->and(Operation::query()->count())->toBe(0)
        ->and(operations()->active($form, LockKind::FormBuild))->toBeNull();
    Queue::assertNothingPushed();
})->with([
    'closed' => [fn () => Form::factory()->closed()->create()],
    'closed since it was loaded' => [function () {
        $form = Form::factory()->create();
        Form::query()->whereKey($form->id)->update(['closed_at' => now()]);

        return $form;
    }],
]);

it('refuses with the precondition of the check when ODK Central is not configured, and starts nothing', function () {
    config()->set('odk-link.odk.url', null);

    expect(fn () => app(PublishForm::class)->handle(asSystem(), Form::factory()->create()))
        ->toThrow(fn (MissingPrecondition $missing) => expect($missing->preconditionCode())->toBe('central.url'))
        ->and(Operation::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

// Restored from NotificationPipelineTest "rejects invalid authenticated actors before marking forms as processing".
it('refuses a user that is not the configured platform user before any run exists', function () {
    $stranger = new class extends User implements PlatformUser
    {
        protected $table = 'users';

        public function notify($instance): void {}

        public function routeNotificationFor($driver, $notification = null): mixed
        {
            return null;
        }
    };
    $form = Form::factory()->create();

    expect(fn () => app(PublishForm::class)->handle(Actor::user($stranger), $form))
        ->toThrow(InvalidArgumentException::class, 'models.user_model')
        ->and(Operation::query()->count())->toBe(0)
        ->and(operations()->active($form, LockKind::FormBuild))->toBeNull();
    Queue::assertNothingPushed();
});
