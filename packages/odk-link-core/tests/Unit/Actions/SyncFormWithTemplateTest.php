<?php

/*
 * Section 9.5, L15 and F6: a form is given the template modules it lacks, each immediately after its template
 * predecessor, and nothing the owner chose is changed. The six ordering cases are those of the old
 * XlsformSyncInsertOrderTest. `FormSyncOnImportTest` shows the same rule inside an import.
 */

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Stats4sd\OdkLink\Core\Actions\CreateForm;
use Stats4sd\OdkLink\Core\Actions\SyncFormWithTemplate;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Imports\Template\FormModuleSynchroniser;
use Stats4sd\OdkLink\Core\Imports\Template\FormSyncResult;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormModule;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Support\TemplateLock;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

/** A team's form of the template, with a selection of every module the template has now. */
function formOn(Template $template, ?Team $team = null): Form
{
    return app(CreateForm::class)->handle(Actor::system('package test'), $template, $team ?? Team::factory()->create());
}

function syncForm(Form $form, ?Actor $by = null): FormSyncResult
{
    return app(SyncFormWithTemplate::class)->handle($by ?? Actor::system('package test'), $form);
}

/** Puts the form's selections in this order, as the owner would by dragging them. */
function reorderSelections(Form $form, string ...$keys): void
{
    foreach ($keys as $index => $key) {
        FormModule::query()
            ->where('form_id', $form->id)
            ->where('module_id', Module::query()->where('template_id', $form->template_id)->where('key', $key)->valueOrFail('id'))
            ->update(['position' => $index + 1]);
    }
}

function leaveOut(Form $form, string $key): void
{
    FormModule::query()
        ->where('form_id', $form->id)
        ->where('module_id', Module::query()->where('template_id', $form->template_id)->where('key', $key)->valueOrFail('id'))
        ->update(['included' => false]);
}

it('is guarded as a change to the forms of the owner', function () {
    $form = formOn(templateWithModules());

    expectGuarded(fn (Actor $by) => syncForm($form, $by), Ability::FormsDeploy, $form, Access::Change);
});

it('puts a new module immediately after its template predecessor', function () {
    $template = templateWithModules(['household', 'crops', 'closing']);
    $form = formOn($template);
    addTemplateModule($template, 'assets', 2);

    $result = syncForm($form);

    expect(selectionsOf($form))->toBe(['household', 'assets', 'crops', 'closing'])
        ->and($form->formModules()->orderBy('position')->pluck('position')->all())->toBe([1, 2, 3, 4])
        ->and([$result->synced, $result->skippedInactive, $result->modulesAdded, $result->gained])->toBe([[$form->id], [], 1, [$form->id]]);
});

it('puts a new module first when it has no template predecessor', function () {
    $template = templateWithModules(['household', 'crops']);
    $form = formOn($template);
    addTemplateModule($template, 'consent', 1);

    syncForm($form);

    expect(selectionsOf($form))->toBe(['consent', 'household', 'crops']);
});

it('puts two new modules in template order, the second after the first', function () {
    $template = templateWithModules(['household', 'closing']);
    $form = formOn($template);
    addTemplateModule($template, 'assets', 2);
    addTemplateModule($template, 'livestock', 3);
    addTemplateModule($template, 'thanks', 5);

    $result = syncForm($form);

    expect(selectionsOf($form))->toBe(['household', 'assets', 'livestock', 'closing', 'thanks'])
        ->and($result->modulesAdded)->toBe(3);
});

it('keeps the order the team gave its modules, and what it left out', function () {
    $template = templateWithModules(['household', 'crops', 'livelihoods', 'closing']);
    $form = formOn($template);
    reorderSelections($form, 'closing', 'livelihoods', 'household', 'crops');
    leaveOut($form, 'livelihoods');
    addTemplateModule($template, 'assets', 2);

    syncForm($form);

    // After `household`, its template predecessor, wherever the team put that. Nothing else moves or comes back.
    expect(selectionsOf($form))->toBe(['closing', '!livelihoods', 'household', 'assets', 'crops'])
        ->and(selectionsWithout(selectionsOf($form), 'assets'))->toBe(['closing', '!livelihoods', 'household', 'crops']);
});

it('puts a new module between its predecessor and the team\'s own module that followed it', function () {
    $team = Team::factory()->create();
    $template = templateWithModules(['household', 'crops']);
    $form = formOn($template, $team);
    $own = Module::factory()->ownedBy($team)->create(['template_id' => $template->id, 'key' => 'team_extra']);
    FormModule::factory()->create(['form_id' => $form->id, 'module_id' => $own->id, 'position' => 2]);
    FormModule::query()->where('form_id', $form->id)->where('module_id', baseModule($template, 'crops')->id)->update(['position' => 3]);
    addTemplateModule($template, 'assets', 2);

    syncForm($form);

    expect(selectionsOf($form))->toBe(['household', 'assets', 'own:team_extra', 'crops']);
});

it('leaves a new optional module out and takes a new mandatory one in', function () {
    $template = templateWithModules(['household']);
    $form = formOn($template);
    addTemplateModule($template, '?assets', 2);
    addTemplateModule($template, 'closing', 3);

    syncForm($form);

    expect(selectionsOf($form))->toBe(['household', '!assets', 'closing']);
});

it('changes nothing the second time, and nothing at all for a form that is in line', function () {
    $template = templateWithModules(['household', 'crops']);
    $form = formOn($template);
    leaveOut($form, 'crops');
    addTemplateModule($template, 'assets', 2);
    syncForm($form);
    $this->travel(1)->hours();
    $rows = DB::table('odk_form_modules')->where('form_id', $form->id)->orderBy('id')->get()->all();
    $formRow = (array) DB::table('odk_forms')->where('id', $form->id)->sole();

    $again = syncForm($form);

    expect(DB::table('odk_form_modules')->where('form_id', $form->id)->orderBy('id')->get()->all())->toEqual($rows)
        ->and((array) DB::table('odk_forms')->where('id', $form->id)->sole())->toBe($formRow)
        ->and([$again->synced, $again->modulesAdded, $again->gained])->toBe([[$form->id], 0, []])
        ->and(selectionsOf($form))->toBe(['household', 'assets', '!crops']);
});

it('leaves the selection of a retired module as it is and adds none for one', function () {
    $template = templateWithModules(['household', 'crops', 'closing']);
    $form = formOn($template);
    leaveOut($form, 'crops');
    baseModule($template, 'crops')->update(['retired_at' => now()]);
    addTemplateModule($template, 'old_module', 2)->update(['retired_at' => now()]);
    addTemplateModule($template, 'assets', 2);

    syncForm($form);

    // `assets` follows `household`, the nearest earlier module that is still current.
    expect(selectionsOf($form))->toBe(['household', 'assets', '!crops', 'closing']);
});

it('marks a form that gained a module as possibly out of date, and no other', function () {
    $this->freezeSecond();
    $template = templateWithModules(['household']);
    $form = formOn($template);
    $inLine = formOn($template);
    addTemplateModule($template, 'assets', 2);
    syncForm($inLine);
    $inLine->forceFill(['stale_since' => null, 'stale_reason' => null])->save();

    syncForm($form);
    syncForm($inLine);

    expect($form->refresh()->only(['stale_since', 'stale_reason']))->toEqual(['stale_since' => now(), 'stale_reason' => 'template_import'])
        ->and($inLine->refresh()->stale_since)->toBeNull();
});

it('refuses the form of an inactive owner at the gate and changes nothing', function () {
    $team = Team::factory()->create();
    $template = templateWithModules(['household']);
    $form = formOn($template, $team);
    addTemplateModule($template, 'assets', 2);
    $team->update(['archived_at' => now()]);

    expect(fn () => syncForm($form))->toThrow(OwnerInactive::class)
        ->and(selectionsOf($form))->toBe(['household'])
        ->and($form->refresh()->stale_since)->toBeNull();
});

it('skips the forms of inactive and missing owners when asked for many, and brings the others in line', function () {
    $template = templateWithModules(['household']);
    $active = formOn($template);
    $archived = formOn($template, $archivedTeam = Team::factory()->create());
    $gone = formOn($template, $goneTeam = Team::factory()->create());
    addTemplateModule($template, 'assets', 2);
    $archivedTeam->update(['archived_at' => now()]);

    $result = asIfTeamWereGone($goneTeam, fn () => DB::transaction(fn () => app(FormModuleSynchroniser::class)->sync($template)));

    expect($result->synced)->toBe([$active->id])
        ->and($result->skippedInactive)->toBe([$archived->id, $gone->id])
        ->and($result->modulesAdded)->toBe(1)
        ->and(selectionsOf($active))->toBe(['household', 'assets'])
        ->and(selectionsOf($archived))->toBe(['household'])
        ->and(selectionsOf($gone))->toBe(['household']);
});

it('reads and writes the same number of times for two forms and for forty', function () {
    $count = function (int $forms): int {
        $template = templateWithModules(['household', 'crops', 'closing']);

        foreach (range(1, $forms) as $ignored) {
            formOn($template);
        }

        addTemplateModule($template, 'assets', 2);
        addTemplateModule($template, 'thanks', 5);

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $result = DB::transaction(fn () => app(FormModuleSynchroniser::class)->sync($template));
        DB::getEventDispatcher()->forget(QueryExecuted::class);

        expect($result->modulesAdded)->toBe($forms * 2);

        return $queries;
    };

    expect($count(40))->toBe($count(2))->toBeLessThanOrEqual(6);
});

it('refuses to bring a form in line with a template that is not its own', function () {
    $template = templateWithModules(['household']);
    $otherForm = formOn(templateWithModules(['household']));

    expect(fn () => DB::transaction(fn () => app(FormModuleSynchroniser::class)->sync($template, [$otherForm])))->toThrow(InvalidArgumentException::class);
});

it('takes the template\'s shared lock, then the form, before it writes anything', function () {
    $template = templateWithModules(['household']);
    $form = formOn($template);
    addTemplateModule($template, 'assets', 2);
    $events = [];

    app()->instance(TemplateLock::class, new class($events) extends TemplateLock
    {
        public function __construct(private array &$events) {}

        public function shared(Template $template): void
        {
            parent::shared($template);
            $this->events[] = "shared lock on template {$template->id}";
        }
    });

    DB::listen(function ($query) use (&$events) {
        if (preg_match('/^(insert into|update|delete from) `(\w+)`/', $query->sql, $write) === 1) {
            $events[] = "{$write[1]} {$write[2]}";
        } elseif (str_contains($query->sql, 'from `odk_forms`') && str_contains($query->sql, 'for update')) {
            $events[] = 'form row locked';
        }
    });

    syncForm($form);

    expect($events)->toBe(["shared lock on template {$template->id}", 'form row locked', 'insert into odk_form_modules', 'update odk_forms']);
});

it('deploys nothing and sends nothing to ODK Central', function () {
    Http::fake();
    Queue::fake();
    $template = templateWithModules(['household']);
    $form = formOn($template);
    addTemplateModule($template, 'assets', 2);

    syncForm($form);

    Http::assertNothingSent();
    Queue::assertNothingPushed();

    expect(DB::table('odk_operations')->count() + DB::table('odk_form_builds')->count())->toBe(0);
});
