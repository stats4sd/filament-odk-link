<?php

use App\Models\Team;
use Database\Seeders\ReferenceUsersSeeder;
use Illuminate\Support\Facades\Storage;
use Stats4sd\OdkLink\Core\Actions\AddOwnerQuestion;
use Stats4sd\OdkLink\Core\Actions\CreateForm;
use Stats4sd\OdkLink\Core\Actions\CreateOwnerModule;
use Stats4sd\OdkLink\Core\Actions\CreateTemplate;
use Stats4sd\OdkLink\Core\Actions\ImportTemplate;
use Stats4sd\OdkLink\Core\Actions\ResolveFormDefinition;
use Stats4sd\OdkLink\Core\Actions\ValidateFormDefinition;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Forms\ModuleRow;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookUpload;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\Module;
use Tests\Support\PassingWorkbookChecker;

use function Pest\Laravel\artisan;

/*
 * A team adapting its form in this app: the team's manager may, a member and another team's manager may
 * not, and the form resolves with what the manager added.
 */

beforeEach(function () {
    Storage::fake(config('odk-link.storage.disk'));
    // This suite has no ODK Central: an import needs its workbook checked, so the check is stood in for.
    PassingWorkbookChecker::install();
    artisan('odk-link:install-languages')->assertSuccessful();
    Language::query()->firstOrCreate(['tag' => 'fr-SN'], ['name' => 'French (Senegal)']);
});

it('lets a team manager add a module and a question to the team\'s form, and nobody else', function () {
    $system = Actor::system('reference test');
    $manager = seededUser(ReferenceUsersSeeder::TeamManagerEmail);
    $member = seededUser(ReferenceUsersSeeder::TeamMemberEmail);
    $team = Team::query()->where('name', ReferenceUsersSeeder::ReferenceTeam)->sole();

    $template = app(CreateTemplate::class)->handle($system, 'Household survey');
    app(ImportTemplate::class)->handle($system, $template, new WorkbookUpload(base_path('vendor/stats4sd/odk-link-core/tests/fixtures/workbooks/template-v1.xlsx'), 'template-v1.xlsx'));
    $form = app(CreateForm::class)->handle($system, $template->refresh(), $team);

    expect(fn () => app(CreateOwnerModule::class)->handle(Actor::user($member), $form, 'team_extra', 'Team extra'))->toThrow(AccessDenied::class)
        ->and(Module::query()->whereNotNull('owner_id')->count())->toBe(0);

    $module = app(CreateOwnerModule::class)->handle(Actor::user($manager), $form, 'team_extra', 'Team extra');
    app(AddOwnerQuestion::class)->handle(Actor::user($manager), $form, $module->variants()->sole(), new ModuleRow(
        name: 'team_code',
        type: 'integer',
        columns: [],
        extra: [],
        texts: ['label' => ['en' => 'Team code', 'fr' => 'Code', 'fr-SN' => 'Code']],
    ));

    $definition = app(ResolveFormDefinition::class)->handle(Actor::user($manager), $form);

    expect(array_map(fn ($module) => $module->key, $definition->modules))->toBe(['household', 'crops', 'livelihoods', 'closing', 'team_extra'])
        ->and($definition->row('team_code')?->moduleKey)->toBe('team_extra')
        ->and(app(ValidateFormDefinition::class)->handle(Actor::user($manager), $form)->codes())->not->toContain('label_missing', 'duplicate_question_name')
        ->and($form->refresh()->stale_reason)->toBe('module_selection');
});
