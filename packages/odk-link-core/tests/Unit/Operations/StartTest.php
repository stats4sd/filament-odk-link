<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OperationAlreadyRunning;
use Stats4sd\OdkLink\Core\Exceptions\OwnerArchiving;
use Stats4sd\OdkLink\Core\Models\EntityList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\LockKind;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;

/*
 * F8 / L83: one operation per run. The lock is the unique key over the subject and `active_lock`, taken by
 * the insert, so a second start is refused by the database and not by a check that two requests can both pass.
 */

it('records a queued run that holds its lock', function () {
    $this->freezeSecond();
    $user = User::create(['name' => 'Requester']);
    $form = Form::factory()->create();
    GrantTable::install()->grant($user, Ability::FormsDeploy, Access::Change, $form->owner);

    $operation = operations()->start(OperationType::Deploy, $form, Actor::user($user), ['build_id' => 7]);

    expect($operation->status)->toBe(OperationStatus::Queued)
        ->and($operation->type)->toBe(OperationType::Deploy)
        ->and($operation->lock_kind)->toBe(LockKind::FormBuild)
        ->and($operation->active_lock)->toBe(LockKind::FormBuild)
        ->and($operation->subject->is($form))->toBeTrue()
        ->and($operation->owner_id)->toBe($form->owner_id)
        ->and($operation->requested_by)->toBe($user->id)
        ->and($operation->context)->toBe(['build_id' => 7])
        ->and($operation->counts)->toBe([])
        ->and($operation->errors)->toBe([])
        ->and($operation->attempts)->toBe(0)
        ->and($operation->queued_at->equalTo(now()))->toBeTrue()
        ->and($operation->expires_at->equalTo(now()->addSeconds(900)))->toBeTrue()
        ->and($operation->finished_at)->toBeNull();
});

it('reads the queued timeout from the configuration', function () {
    $this->freezeSecond();
    config()->set('odk-link.operations.queued_timeout', 60);

    expect(startOperation()->expires_at->equalTo(now()->addSeconds(60)))->toBeTrue();
});

it('refuses a second start on the same subject and lock while the first is queued', function () {
    $template = Template::factory()->create();
    $first = startOperation(OperationType::TemplateImport, $template);

    expect(fn () => startOperation(OperationType::TemplateImport, $template))
        ->toThrow(fn (OperationAlreadyRunning $refusal) => expect($refusal->operationId)->toBe($first->id));

    expect(Operation::query()->count())->toBe(1);
});

it('refuses a second start while the first is running', function () {
    $template = Template::factory()->create();
    $first = startOperation(OperationType::TemplateImport, $template);
    operations()->claim($first->id);

    expect(fn () => startOperation(OperationType::TemplateImport, $template))
        ->toThrow(fn (OperationAlreadyRunning $refusal) => expect($refusal->operationId)->toBe($first->id));
});

it('makes a deploy and a publish of one form exclude each other', function (OperationType $first, OperationType $second) {
    $form = Form::factory()->create();
    startOperation($first, $form);

    expect(fn () => startOperation($second, $form))->toThrow(OperationAlreadyRunning::class);
})->with([
    'deploy then publish' => [OperationType::Deploy, OperationType::Publish],
    'publish then deploy' => [OperationType::Publish, OperationType::Deploy],
]);

it('lets runs with different locks on one form proceed together', function (OperationType $other) {
    $form = Form::factory()->create();
    startOperation(OperationType::Deploy, $form);

    expect(startOperation($other, $form)->active_lock)->toBe($other->lockKind());
})->with([
    'a pull' => OperationType::Pull,
    'a translation import' => OperationType::TranslationImport,
]);

it('does not let one subject block another', function () {
    startOperation(OperationType::Deploy, Form::factory()->create());

    expect(startOperation(OperationType::Deploy, Form::factory()->create())->exists)->toBeTrue();
});

it('allows a new start after completion and keeps both rows as history', function () {
    $template = Template::factory()->create();
    $first = claimedOperation(OperationType::TemplateImport, $template);
    operations()->complete($first);

    $second = startOperation(OperationType::TemplateImport, $template);

    expect(Operation::query()->where('subject_id', $template->id)->orderBy('id')->pluck('status')->all())
        ->toBe([OperationStatus::Succeeded, OperationStatus::Queued])
        ->and(operations()->latest($template)->is($second))->toBeTrue()
        ->and(operations()->active($template, LockKind::TemplateImport)->is($second))->toBeTrue()
        ->and(operations()->latest($template, OperationType::TemplateImport)->is($second))->toBeTrue();
});

it('reports no active run and no latest run for a subject that has none', function () {
    $list = EntityList::factory()->create();

    expect(operations()->active($list, LockKind::EntityListSync))->toBeNull()
        ->and(operations()->latest($list))->toBeNull();
});

it('commits the rows of the within closure with the lock, and rolls both back together', function () {
    $template = Template::factory()->create();

    operations()->start(OperationType::TemplateImport, $template, Actor::system('test'), within: function (Operation $operation) use ($template) {
        $template->update(['title' => "Importing under operation {$operation->id}"]);
    });

    expect($template->fresh()->title)->toStartWith('Importing under operation ');

    $other = Template::factory()->create(['title' => 'Untouched']);

    expect(fn () => operations()->start(OperationType::TemplateImport, $other, Actor::system('test'), within: function () use ($other) {
        $other->update(['title' => 'Half written']);

        throw new RuntimeException('The revision could not be stored.');
    }))->toThrow(RuntimeException::class);

    expect($other->fresh()->title)->toBe('Untouched')
        ->and(operations()->latest($other))->toBeNull();
});

it('blocks every other start for an owner that is being archived, except a run the archive starts', function () {
    $team = Team::factory()->create();
    $form = Form::factory()->ownedBy($team)->create();
    $archive = startOperation(OperationType::Archive, $team);

    expect(fn () => startOperation(OperationType::Pull, $form))
        ->toThrow(fn (OwnerArchiving $refusal) => expect($refusal->archiveOperationId)->toBe($archive->id));

    $finalPull = operations()->start(OperationType::Pull, $form, Actor::system('archive'), parent: $archive);

    expect($finalPull->parent_id)->toBe($archive->id)
        ->and(startOperation(OperationType::Pull, Form::factory()->create())->exists)->toBeTrue();
});

it('refuses a second archive of one owner as already running', function () {
    $team = Team::factory()->create();
    startOperation(OperationType::Archive, $team);

    expect(fn () => startOperation(OperationType::Archive, $team))->toThrow(OperationAlreadyRunning::class);
});

it('asks for an archive at platform scope, not as the owner being archived', function () {
    $team = Team::factory()->create();
    $teamMember = User::create(['name' => 'Team member']);
    $platformAdmin = User::create(['name' => 'Platform admin']);
    GrantTable::install()
        ->grant($teamMember, Ability::TemplatesPublish, Access::Change)
        ->grant($teamMember, Ability::OwnersArchive, Access::Change, $team)
        ->grant($platformAdmin, Ability::OwnersArchive, Access::Change);

    expect(fn () => operations()->start(OperationType::Archive, $team, Actor::user($teamMember)))->toThrow(AccessDenied::class);

    $archive = operations()->start(OperationType::Archive, $team, Actor::user($platformAdmin));

    expect($archive->subject->is($team))->toBeTrue()
        ->and($archive->owner_id)->toBe($team->id);
});

it('guards a start with the ability of its type', function (OperationType $type, Closure $subject) {
    $subject = $subject();

    expectGuarded(
        fn (Actor $actor) => operations()->start($type, $subject, $actor),
        $type->ability(),
        $subject,
    );

    expect(Operation::query()->count())->toBe(1);
})->with([
    'a deploy of a team form' => [OperationType::Deploy, fn () => Form::factory()->create()],
    'an import of a shared template' => [OperationType::TemplateImport, fn () => Template::factory()->create()],
    'a sync of a team entity list' => [OperationType::EntityListSync, fn () => EntityList::factory()->ownedBy(Team::factory()->create())->create()],
]);

it('cannot be unlocked without being finished, or finished without being unlocked', function (array $update) {
    $operation = startOperation();

    expect(fn () => DB::table('odk_operations')->where('id', $operation->id)->update($update))
        ->toThrow(fn (QueryException $exception) => expect($exception->errorInfo[1])->toBe(3819));
})->with([
    'unlocked but unfinished' => [['active_lock' => null]],
    'finished but still locked' => [['finished_at' => '2026-01-01 00:00:00']],
]);

it('releases the lock in the same statement that finishes the run', function (Closure $finish) {
    $handle = claimedOperation();

    $finish($handle);

    $operation = Operation::query()->findOrFail($handle->operationId);

    expect($operation->active_lock)->toBeNull()
        ->and($operation->finished_at)->not->toBeNull()
        ->and($operation->lock_kind)->toBe(LockKind::TemplateImport);
})->with([
    'complete' => [fn ($handle) => operations()->complete($handle)],
    'fail' => [fn ($handle) => operations()->fail($handle, new OperationFailure('unexpected'))],
]);
