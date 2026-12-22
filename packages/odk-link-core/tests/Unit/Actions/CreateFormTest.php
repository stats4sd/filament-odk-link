<?php

/*
 * Section 9.4, D3, D15 and F14: an owner gets one form per template, seeded with the template's current
 * modules. Privacy comes before anything else, and nothing is deployed or sent to ODK Central.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Stats4sd\OdkLink\Core\Actions\CreateForm;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Exceptions\TemplateNotAvailable;
use Stats4sd\OdkLink\Core\Imports\Template\FormCreator;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormModule;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Support\TemplateLock;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;

function createForm(Template $template, Team $owner, ?Actor $by = null): Form
{
    return app(CreateForm::class)->handle($by ?? Actor::system('package test'), $template, $owner);
}

it('is guarded as a change to the forms of the owner, and refuses a forged owner on a private template', function () {
    $team = Team::factory()->create();
    $template = templateWithModules(attributes: ['owner_id' => $team->id]);

    expectGuarded(
        fn (Actor $by, ?Team $claimedOwner) => createForm($template, $claimedOwner ?? $team->fresh(), $by),
        Ability::FormsManage,
        $template,
        Access::Change,
    );
});

it('asks the host about the owner the form is for when the template is shared', function () {
    $team = Team::factory()->create();
    $otherTeam = Team::factory()->create();
    $template = templateWithModules();
    $teamUser = User::create(['name' => 'Team user']);
    $platformUser = User::create(['name' => 'Platform user']);
    $grants = GrantTable::install()
        ->grant($teamUser, Ability::FormsManage, Access::Change, $team)
        ->grant($platformUser, Ability::FormsManage, Access::Change);

    $form = createForm($template, $team, Actor::user($teamUser));

    expect($form->owner_id)->toBe($team->id)
        ->and($grants->requests[0]->owner->is($team))->toBeTrue()
        ->and($grants->requests[0]->subject->is($template))->toBeTrue()
        ->and(fn () => createForm($template, $otherTeam, Actor::user($teamUser)))->toThrow(AccessDenied::class)
        ->and(fn () => createForm($template, $team, Actor::user($platformUser)))->toThrow(AccessDenied::class)
        ->and(Form::query()->pluck('owner_id')->all())->toBe([$team->id]);
});

it('refuses a private template to another owner before the host is asked anything', function () {
    $owner = Team::factory()->create();
    $otherTeam = Team::factory()->create();
    $template = templateWithModules(attributes: ['owner_id' => $owner->id]);
    $otherTeamUser = User::create(['name' => 'Other team user']);
    $grants = GrantTable::install()->grant($otherTeamUser, null, [Access::View, Access::Change], $otherTeam);

    expect(fn () => createForm($template, $otherTeam, Actor::user($otherTeamUser)))->toThrow(OwnerMismatch::class)
        ->and(fn () => createForm($template, $otherTeam))->toThrow(OwnerMismatch::class)
        ->and($grants->requests)->toBe([])
        ->and(Team::$askedToReceive)->toBe([])
        ->and(Form::query()->count())->toBe(0);
});

it('does not make a form of a private template for another owner even when nothing authorised the call', function () {
    $owner = Team::factory()->create();
    $otherTeam = Team::factory()->create();
    $template = templateWithModules(attributes: ['owner_id' => $owner->id]);

    expect(fn () => app(FormCreator::class)->create($template, $otherTeam))->toThrow(OwnerMismatch::class)
        ->and(Team::$askedToReceive)->toBe([])
        ->and(Form::query()->count())->toBe(0);

    expect(app(FormCreator::class)->create($template, $owner)->owner_id)->toBe($owner->id);
});

it('refuses an inactive owner', function () {
    $team = Team::factory()->inactive()->create();
    $template = templateWithModules();

    expect(fn () => createForm($template, $team))->toThrow(OwnerInactive::class)
        ->and(fn () => app(FormCreator::class)->create($template, $team))->toThrow(OwnerInactive::class)
        ->and(Form::query()->count())->toBe(0);
});

it('refuses a template that is withdrawn, not imported, or not for this owner', function (Closure $arrange, string $reason) {
    $team = Team::factory()->create();
    $template = templateWithModules();
    $arrange($template, $team);

    expect(fn () => createForm($template, $team))
        ->toThrow(fn (TemplateNotAvailable $refusal) => expect($refusal->reason())->toBe($reason)
            ->and($refusal->getMessage())->toBe(__("odk-link::import.refusals.{$reason}"))
            ->and($refusal->getMessage())->not->toContain($team->name))
        ->and(Form::query()->count())->toBe(0);
})->with([
    'withdrawn' => [fn (Template $template) => $template->update(['withdrawn_at' => now()]), 'withdrawn'],
    'never imported' => [fn (Template $template) => $template->forceFill(['current_revision_id' => null])->save(), 'not_imported'],
    'the owner does not receive it' => [fn (Template $template, Team $team) => Team::$receives = fn (Team $asked) => $asked->isNot($team), 'not_eligible'],
]);

it('sees a withdrawal committed after the template was loaded', function () {
    $team = Team::factory()->create();
    $template = templateWithModules();
    Template::query()->whereKey($template->id)->update(['withdrawn_at' => now()]);

    expect(fn () => createForm($template, $team))->toThrow(TemplateNotAvailable::class);
});

it('seeds one selection per current template module, in template order, with optional modules left out', function () {
    $team = Team::factory()->create();
    $template = templateWithModules(['household', '?crops', 'livelihoods', 'closing'], ['title' => 'Household survey']);
    addTemplateModule($template, 'old_module', 2)->update(['retired_at' => now()]);
    // An owner's own module under the template is not a template module.
    Module::factory()->ownedBy(Team::factory()->create())->create(['template_id' => $template->id, 'key' => 'team_extra', 'position' => 9]);

    $form = createForm($template, $team);

    expect($form->refresh()->only(['template_id', 'owner_id', 'title', 'central_form_id', 'stale_since', 'stale_reason', 'draft_build_id', 'published_build_id']))
        ->toBe(['template_id' => $template->id, 'owner_id' => $team->id, 'title' => 'Household survey', 'central_form_id' => $template->central_form_id, 'stale_since' => null, 'stale_reason' => null, 'draft_build_id' => null, 'published_build_id' => null])
        ->and(selectionsOf($form))->toBe(['household', '!crops', 'livelihoods', 'closing'])
        ->and($form->formModules()->orderBy('position')->pluck('position')->all())->toBe([1, 2, 3, 4]);
});

it('seeds the modules of an imported workbook in workbook order', function () {
    prepareImports();
    $team = Team::factory()->create();

    $form = createForm(importedTemplate('template-v2.xlsx'), $team);

    expect(selectionsOf($form))->toBe(['household', 'assets', 'crops', 'livelihoods', 'closing']);
});

it('returns the owner\'s existing form unchanged when asked again, and gives another owner its own', function () {
    $team = Team::factory()->create();
    $otherTeam = Team::factory()->create();
    $template = templateWithModules(['household', '?crops', 'closing']);
    $form = createForm($template, $team);
    $form->formModules()->where('position', 1)->update(['included' => false, 'position' => 7]);
    addTemplateModule($template, 'assets', 2);
    $before = DB::table('odk_form_modules')->where('form_id', $form->id)->orderBy('id')->get()->all();

    $again = createForm($template->fresh(), $team);
    $other = createForm($template->fresh(), $otherTeam);

    expect($again->is($form))->toBeTrue()
        ->and($again->wasRecentlyCreated)->toBeFalse()
        ->and(DB::table('odk_form_modules')->where('form_id', $form->id)->orderBy('id')->get()->all())->toEqual($before)
        ->and($other->is($form))->toBeFalse()
        ->and(selectionsOf($other))->toBe(['household', 'assets', '!crops', 'closing'])
        ->and(Form::query()->count())->toBe(2);
});

it('deploys nothing, starts no operation and sends nothing to ODK Central', function () {
    Http::fake();
    Queue::fake();
    $template = templateWithModules();

    $form = createForm($template, Team::factory()->create());

    Http::assertNothingSent();
    Queue::assertNothingPushed();

    expect(DB::table('odk_operations')->count())->toBe(0)
        ->and(DB::table('odk_form_builds')->count())->toBe(0)
        ->and(DB::table('odk_projects')->count())->toBe(0)
        ->and(FormModule::query()->where('form_id', $form->id)->count())->toBe(3);
});

it('takes the template\'s shared lock before it writes anything', function () {
    $template = templateWithModules();
    $team = Team::factory()->create();
    $events = [];

    app()->instance(TemplateLock::class, new class($events) extends TemplateLock
    {
        public function __construct(private array &$events) {}

        public function shared(Template $template): void
        {
            parent::shared($template);
            $this->events[] = "shared lock on template {$template->id} at transaction level " . DB::transactionLevel();
        }

        public function exclusive(Template $template): void
        {
            parent::exclusive($template);
            $this->events[] = 'exclusive lock';
        }
    });

    DB::listen(function ($query) use (&$events) {
        if (preg_match('/^(insert into|update|delete from) `(\w+)`/', $query->sql, $write) === 1) {
            $events[] = "{$write[1]} {$write[2]}";
        }
    });

    createForm($template, $team);

    // The suite's wrapping transaction is level 1, so the action's own is level 2.
    expect($events)->toBe(["shared lock on template {$template->id} at transaction level 2", 'insert into odk_forms', 'insert into odk_form_modules']);
});
