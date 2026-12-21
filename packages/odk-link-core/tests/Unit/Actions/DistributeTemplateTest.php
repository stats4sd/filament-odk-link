<?php

/*
 * Section 9.3 and F14: distributing a template gives every eligible owner its form, privacy first, without
 * deploying anything. An owner that is passed over never stops the others.
 */

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Stats4sd\OdkLink\Core\Actions\CreateForm;
use Stats4sd\OdkLink\Core\Actions\DistributeTemplate;
use Stats4sd\OdkLink\Core\Actions\DistributionResult;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Exceptions\TemplateNotAvailable;
use Stats4sd\OdkLink\Core\Imports\Template\FormCreator;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;

function distribute(Template $template, ?Actor $by = null): DistributionResult
{
    return app(DistributeTemplate::class)->handle($by ?? Actor::system('package test'), $template);
}

it('is guarded as a change to the publishing of the template', function () {
    $team = Team::factory()->create();
    $template = templateWithModules(attributes: ['owner_id' => $team->id]);

    expectGuarded(fn (Actor $by) => distribute($template, $by), Ability::TemplatesPublish, $template, Access::Change);
});

it('needs one grant on a shared template, at platform scope, and none on any owner', function () {
    $teams = Team::factory()->count(2)->create();
    $template = templateWithModules();
    $administrator = User::create(['name' => 'Administrator']);
    $grants = GrantTable::install()->grant($administrator, Ability::TemplatesPublish, Access::Change);

    $result = distribute($template, Actor::user($administrator));

    expect($result->created)->toHaveCount(2)
        ->and($grants->requests)->toHaveCount(1)
        ->and($grants->requests[0]->owner)->toBeNull()
        ->and(Form::query()->orderBy('owner_id')->pluck('owner_id')->all())->toBe($teams->modelKeys());
});

it('gives each owner the outcome that is its own, and lets none of them stop the others', function () {
    $receives = Team::factory()->create(['name' => 'Receives']);
    $hasForm = Team::factory()->create(['name' => 'Has its form']);
    $declines = Team::factory()->create(['name' => 'Declines']);
    $archived = Team::factory()->inactive()->create(['name' => 'Archived']);
    $alsoReceives = Team::factory()->create(['name' => 'Also receives']);
    $template = templateWithModules(['household', '?crops', 'closing']);
    $existing = app(CreateForm::class)->handle(Actor::system('package test'), $template, $hasForm);
    $existing->formModules()->update(['included' => false]);
    Team::$receives = fn (Team $team) => $team->isNot($declines);

    $result = distribute($template);

    $forms = Form::query()->whereKey($result->created)->orderBy('id')->get();

    expect([count($result->created), $result->existing, $result->notEligible, $result->inactive])->toBe([2, 1, 1, 1])
        ->and($forms->pluck('owner_id')->all())->toBe([$receives->id, $alsoReceives->id])
        ->and(selectionsOf($forms[0]))->toBe(['household', '!crops', 'closing'])
        ->and(selectionsOf($forms[1]))->toBe(['household', '!crops', 'closing'])
        ->and(selectionsOf($existing))->toBe(['!household', '!crops', '!closing'])
        ->and(Form::query()->whereIn('owner_id', [$declines->id, $archived->id])->count())->toBe(0)
        // An inactive owner is passed over before it is asked whether it receives the template.
        ->and(Team::$askedToReceive)->not->toContain("{$archived->id}:{$template->id}");
});

it('finishes what an earlier run left, and makes nothing twice', function () {
    Team::factory()->count(3)->create();
    $template = templateWithModules();

    $first = distribute($template);
    $late = Team::factory()->create();
    $second = distribute($template);

    expect([count($first->created), $first->existing])->toBe([3, 0])
        ->and([count($second->created), $second->existing])->toBe([1, 3])
        ->and(Form::query()->whereKey($second->created)->value('owner_id'))->toBe($late->id)
        ->and(Form::query()->count())->toBe(4);
});

it('gives a private template to its own owner only, and asks no other owner whether it receives it', function () {
    $owner = Team::factory()->create();
    $others = Team::factory()->count(3)->create();
    $template = templateWithModules(attributes: ['owner_id' => $owner->id]);

    $result = distribute($template);

    expect([count($result->created), $result->existing, $result->notEligible, $result->inactive])->toBe([1, 0, 0, 0])
        ->and(Form::query()->pluck('owner_id')->all())->toBe([$owner->id])
        // Asked by the action and again by the creator, which trusts no caller. Nobody else is asked.
        ->and(array_unique(Team::$askedToReceive))->toBe(["{$owner->id}:{$template->id}"])
        ->and(Form::query()->whereIn('owner_id', $others->modelKeys())->count())->toBe(0);
});

it('refuses a private template whose owner the host no longer returns, at the gate', function () {
    $owner = Team::factory()->create();
    Team::factory()->create();
    $template = templateWithModules(attributes: ['owner_id' => $owner->id]);

    expect(fn () => asIfTeamWereGone($owner, fn () => distribute($template)))->toThrow(OwnerMismatch::class)
        ->and(Form::query()->count())->toBe(0);
});

it('refuses a template that is withdrawn or was never imported, before it looks at any owner', function (Closure $arrange, string $reason) {
    Team::factory()->count(2)->create();
    $template = templateWithModules();
    $arrange($template);

    expect(fn () => distribute($template))->toThrow(fn (TemplateNotAvailable $refusal) => expect($refusal->reason())->toBe($reason))
        ->and(Form::query()->count())->toBe(0)
        ->and(Team::$askedToReceive)->toBe([]);
})->with([
    'withdrawn' => [fn (Template $template) => Template::query()->whereKey($template->id)->update(['withdrawn_at' => now()]), 'withdrawn'],
    'never imported' => [fn (Template $template) => Template::query()->whereKey($template->id)->update(['current_revision_id' => null]), 'not_imported'],
]);

it('deploys nothing, starts no operation and sends nothing to ODK Central', function () {
    Http::fake();
    Queue::fake();
    Team::factory()->count(2)->create();

    distribute(templateWithModules());

    Http::assertNothingSent();
    Queue::assertNothingPushed();

    expect(DB::table('odk_operations')->count() + DB::table('odk_form_builds')->count() + DB::table('odk_projects')->count())->toBe(0)
        ->and(Form::query()->whereNotNull('stale_since')->count())->toBe(0);
});

it('spends no query of its own on an owner it passes over, and a fixed number on each form it makes', function () {
    $queriesFor = function (int $toCreate, int $withForm, int $declining, int $archived): int {
        DB::table('odk_form_modules')->delete();
        DB::table('odk_forms')->delete();
        Team::query()->delete();
        $template = templateWithModules();
        $withFormTeams = Team::factory()->count($withForm)->create();
        $decliningIds = Team::factory()->count($declining)->create()->modelKeys();
        Team::factory()->count($archived)->inactive()->create();

        foreach ($withFormTeams as $team) {
            app(FormCreator::class)->create($template, $team);
        }

        Team::factory()->count($toCreate)->create();
        Team::$receives = fn (Team $team) => ! in_array($team->id, $decliningIds, true);

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $result = distribute($template);
        DB::getEventDispatcher()->forget(QueryExecuted::class);

        expect([count($result->created), $result->existing, $result->notEligible, $result->inactive])->toBe([$toCreate, $withForm, $declining, $archived]);

        return $queries;
    };

    $none = $queriesFor(0, 2, 2, 2);
    $manyPassedOver = $queriesFor(0, 20, 20, 20);
    $oneMade = $queriesFor(1, 2, 2, 2);
    $tenMade = $queriesFor(10, 2, 2, 2);

    // Owners are read in chunks of 500 with one query for their existing forms: sixty cost what six do.
    expect($manyPassedOver)->toBe($none)
        ->and($none)->toBeLessThanOrEqual(4)
        ->and($oneMade - $none)->toBeLessThanOrEqual(6)
        ->and($tenMade - $none)->toBe(10 * ($oneMade - $none));
});
