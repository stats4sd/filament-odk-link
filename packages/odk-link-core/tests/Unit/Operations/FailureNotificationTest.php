<?php

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Stats4sd\OdkLink\Core\Contracts\OperationNotifier;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Support\OperationNotification;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\CapturingNotifier;

/*
 * U31, P35: a failure notifies once, with a safe message; the same cause repeating on every poll stays quiet
 * until the subject succeeds again or the repeat window passes. One listener on OperationFailed does it all.
 */

beforeEach(function () {
    $this->admin = User::create(['name' => 'Administrator']);
    $this->notifier = CapturingNotifier::install($this->admin);
});

/** A pull of the form that fails for the given reason, as a scheduled poll would. */
function failedPull(Form $form, string $code = 'unexpected', bool $global = false): Operation
{
    return failOperation($form, new OperationFailure($code, exception: new RuntimeException('Central answered 404.1'), global: $global), OperationType::Pull);
}

function succeededPull(Form $form): void
{
    operations()->complete(claimedOperation(OperationType::Pull, $form));
}

it('sends one notification for one failure, to the user who requested the run', function () {
    $team = Team::factory()->create(['name' => 'Kenya Team']);
    $form = Form::factory()->ownedBy($team)->create(['title' => 'Household survey']);
    $requester = User::create(['name' => 'Requester']);
    $failed = Operation::factory()->forSubject($form, OperationType::Deploy)->create(['requested_by' => $requester->id]);

    operations()->fail(operations()->claim($failed->id), new OperationFailure('unexpected', exception: new RuntimeException('SQLSTATE[HY000] at /var/www/app/Jobs/Deploy.php:41')));

    expect($this->notifier->deliveries)->toHaveCount(1);

    [$notification, $recipients] = $this->notifier->deliveries[0];

    expect($recipients->sole()->is($requester))->toBeTrue()
        ->and($notification->title)->toBe('Draft deployment failed')
        ->and($notification->body)->toBe("Something went wrong. The details have been recorded for an administrator. Item: Household survey. Owner: Kenya Team. Operation #{$failed->id}.")
        ->and($notification->operationId)->toBe($failed->id)
        ->and($notification->subjectLabel)->toBe('Household survey')
        ->and($notification->ownerName)->toBe('Kenya Team')
        ->and($notification->severity)->toBe('danger')
        ->and($notification->database)->toBeTrue()
        ->and($notification->persistent)->toBeTrue()
        ->and($failed->fresh()->notified_at)->not->toBeNull();
});

it('puts no exception text, class or path in the notification', function () {
    $form = Form::factory()->create();

    failOperation($form, new OperationFailure('unexpected', exception: new RuntimeException('SQLSTATE[HY000] [2002] Connection refused at /var/www/app/Jobs/Deploy.php:41')), OperationType::Deploy);

    $notification = $this->notifier->deliveries[0][0];

    expect($notification->title . ' ' . $notification->body)
        ->not->toContain('SQLSTATE')
        ->not->toContain('/var/www')
        ->not->toContain('RuntimeException')
        ->not->toContain('Connection refused');
});

it('falls back to the general message for a failure code that has no translation', function () {
    failOperation(Form::factory()->create(), new OperationFailure('a_code_without_a_sentence'), OperationType::Deploy);

    expect($this->notifier->deliveries[0][0]->body)->toStartWith('Something went wrong.');
});

it('notifies the administrators when the run has no requesting user', function () {
    failedPull(Form::factory()->create());

    expect($this->notifier->deliveries)->toHaveCount(1)
        ->and($this->notifier->deliveries[0][1]->sole()->is($this->admin))->toBeTrue();
});

it('sends one notification for ten failures of one cause', function () {
    $form = Form::factory()->create();

    foreach (range(1, 10) as $poll) {
        failedPull($form);
    }

    expect($this->notifier->deliveries)->toHaveCount(1)
        ->and(Operation::query()->whereNotNull('notified_at')->count())->toBe(1)
        ->and(Operation::query()->where('status', OperationStatus::Failed)->count())->toBe(10);
});

it('notifies again for the same cause once the subject has succeeded in between', function () {
    $form = Form::factory()->create();

    failedPull($form);
    failedPull($form);
    succeededPull($form);
    failedPull($form);
    failedPull($form);

    expect($this->notifier->deliveries)->toHaveCount(2);
});

it('notifies again for the same cause after the repeat window', function () {
    $form = Form::factory()->create();

    failedPull($form);
    $this->travel(1439)->minutes();
    failedPull($form);

    expect($this->notifier->deliveries)->toHaveCount(1);

    $this->travel(2)->minutes();
    failedPull($form);

    expect($this->notifier->deliveries)->toHaveCount(2);
});

it('reads the repeat window from the configuration', function () {
    config()->set('odk-link.notifications.repeat_after', 10);
    $form = Form::factory()->create();

    failedPull($form);
    $this->travel(11)->minutes();
    failedPull($form);

    expect($this->notifier->deliveries)->toHaveCount(2);
});

it('treats a different subject, type or failure code as a different cause', function () {
    $form = Form::factory()->create();

    failedPull($form);
    failedPull(Form::factory()->create());
    failedPull($form, 'owner_inactive');
    failOperation($form, new OperationFailure('unexpected'), OperationType::Deploy);

    expect($this->notifier->deliveries)->toHaveCount(4);
});

it('notifies once for a global cause across subjects, and a success elsewhere does not reset it', function () {
    $first = Form::factory()->create();
    $second = Form::factory()->create();

    failedPull($first, 'unexpected', global: true);
    failedPull($second, 'unexpected', global: true);
    succeededPull($first);
    failedPull($first, 'unexpected', global: true);

    expect($this->notifier->deliveries)->toHaveCount(1)
        ->and(Operation::query()->where('status', OperationStatus::Failed)->pluck('cause_key')->unique()->all())->toBe(['global:unexpected']);

    $this->travel(1441)->minutes();
    failedPull($second, 'unexpected', global: true);

    expect($this->notifier->deliveries)->toHaveCount(2);
});

it('sends a template import failure to the administrators and the requester, once each', function () {
    $secondAdmin = User::create(['name' => 'Second administrator']);
    $requester = User::create(['name' => 'Requester']);
    $this->notifier->administrators = collect([$this->admin, $secondAdmin]);
    $template = Template::factory()->create(['title' => 'Baseline']);

    $byOutsider = Operation::factory()->forSubject($template, OperationType::TemplateImport)->create(['requested_by' => $requester->id]);
    operations()->fail(operations()->claim($byOutsider->id), new OperationFailure('unexpected'));

    expect($this->notifier->deliveries[0][1]->map->getKey()->all())->toBe([$this->admin->id, $secondAdmin->id, $requester->id]);

    $byAdmin = Operation::factory()->forSubject(Template::factory()->create(), OperationType::TemplateImport)->create(['requested_by' => $this->admin->id]);
    operations()->fail(operations()->claim($byAdmin->id), new OperationFailure('unexpected'));

    expect($this->notifier->deliveries[1][1]->map->getKey()->all())->toBe([$this->admin->id, $secondAdmin->id]);
});

it('notifies for a run that timed out', function () {
    $form = Form::factory()->create(['title' => 'Household survey']);
    startOperation(OperationType::Pull, $form);

    $this->travel(901)->seconds();
    operations()->closeExpired();
    operations()->closeExpired();

    expect($this->notifier->deliveries)->toHaveCount(1)
        ->and($this->notifier->deliveries[0][0]->body)->toStartWith('The work stopped responding and was closed.');
});

it('leaves the operation unmarked when there is nobody to tell', function () {
    $this->notifier->administrators = collect();

    $failed = failedPull(Form::factory()->create());

    expect($this->notifier->deliveries)->toBe([])
        ->and($failed->notified_at)->toBeNull();
});

it('keeps the outcome of the operation when the notifier throws, and logs without the secret', function () {
    Log::spy();
    config()->set('odk-link.odk.password', 'hunter2secret');
    app()->instance(OperationNotifier::class, new class implements OperationNotifier
    {
        public function send(OperationNotification $notification, Collection $recipients): void
        {
            throw new RuntimeException('SMTP rejected the login with password hunter2secret');
        }
    });
    $handle = claimedOperation(OperationType::Pull, Form::factory()->create());

    expect(operations()->fail($handle, new OperationFailure('unexpected')))->toBeTrue();

    expect(Operation::query()->findOrFail($handle->operationId))
        ->status->toBe(OperationStatus::Failed)
        ->active_lock->toBeNull()
        ->failure_code->toBe('unexpected');

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context) => $message === 'Failed to deliver an ODK Link operation failure notification.'
            && $context['operation_id'] === $handle->operationId
            && $context['detail'] === 'SMTP rejected the login with password [redacted]')
        ->once();
});

it('keeps the outcome of the operation when the administrators cannot be resolved', function () {
    Log::spy();
    $this->notifier->administrators = collect([new Team]);
    $handle = claimedOperation(OperationType::Pull, Form::factory()->create());

    expect(operations()->fail($handle, new OperationFailure('unexpected')))->toBeTrue()
        ->and(Operation::query()->findOrFail($handle->operationId)->status)->toBe(OperationStatus::Failed);

    Log::shouldHaveReceived('error')->once();
});
