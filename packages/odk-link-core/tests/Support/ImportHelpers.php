<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Stats4sd\OdkLink\Core\Actions\ImportTemplate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Imports\Template\WorkbookLoader;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookIssue;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookUpload;
use Stats4sd\OdkLink\Core\Jobs\ImportTemplateJob;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Operations\Operations;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\Central\FakeCentralWorkbookChecker;

/** The tables an import writes content to. Revisions, operations and forms are not content. */
const IMPORT_CONTENT_TABLES = [
    'odk_templates', 'odk_modules', 'odk_module_variants', 'odk_survey_rows', 'odk_choice_lists', 'odk_choices',
    'odk_hidden_choices', 'odk_texts', 'odk_template_attachments', 'odk_data_mappings', 'odk_data_tables', 'odk_variables',
    'odk_forms', 'odk_form_modules',
];

/**
 * What every import test needs: a fake package disk, the languages of the fixtures and an ODK Central that
 * accepts every workbook. An import is refused when nothing checks its workbook, so the scripted checker
 * stands in; a test of the real one binds `CentralWorkbookChecker` again. Call it in `beforeEach`.
 */
function prepareImports(): void
{
    Storage::fake('local');
    installImportLanguages();
    FakeCentralWorkbookChecker::install();
}

/** @param  list<string>  $tags */
function installImportLanguages(array $tags = WORKBOOK_TEST_LANGUAGES): void
{
    foreach ($tags as $tag) {
        Language::query()->firstOrCreate(['tag' => $tag], ['name' => "Language {$tag}"]);
    }
}

function workbookUpload(string $path, string $originalName = 'survey.xlsx'): WorkbookUpload
{
    return new WorkbookUpload($path, $originalName);
}

/**
 * Uploads a workbook to the template and runs its import on the sync queue, as the system or as a user.
 * Returns the finished operation, whatever its outcome.
 */
function importWorkbook(Template $template, string $path, ?User $by = null, string $originalName = 'survey.xlsx'): Operation
{
    $operation = app(ImportTemplate::class)->handle(
        $by === null ? Actor::system('package test') : Actor::user($by),
        $template,
        workbookUpload($path, $originalName),
    );

    return $operation->refresh();
}

/**
 * A template with a committed fixture imported into it. `prepareImports()` must have run.
 *
 * @param  array<string, mixed>  $attributes  For the template factory, `owner_id` for a private template.
 */
function importedTemplate(string $workbook = 'template-v1.xlsx', array $attributes = []): Template
{
    $template = Template::factory()->create($attributes);
    $operation = importWorkbook($template, workbookPath($workbook));

    expect($operation->status)->toBe(OperationStatus::Succeeded, json_encode($operation->errors) . json_encode($operation->context['issues'] ?? []));

    return $template->refresh();
}

/**
 * The issues stored on an import's operation, optionally of one code.
 *
 * @return list<WorkbookIssue>
 */
function importIssues(Operation $operation, ?string $code = null): array
{
    $issues = array_map(WorkbookIssue::fromArray(...), $operation->refresh()->context['issues'] ?? []);

    return array_values(array_filter($issues, fn (WorkbookIssue $issue): bool => $code === null || $issue->code === $code));
}

/**
 * Every row of every content table, by table and id, exactly as stored. Two snapshots are equal only when no
 * content row was added, removed or written (`updated_at` included).
 *
 * @param  list<string>  $tables
 * @return array<string, array<int, array<string, mixed>>>
 */
function contentSnapshot(array $tables = IMPORT_CONTENT_TABLES): array
{
    $snapshot = [];

    foreach ($tables as $table) {
        $snapshot[$table] = DB::table($table)->orderBy('id')->get()->mapWithKeys(fn (object $row): array => [$row->id => (array) $row])->all();
    }

    return $snapshot;
}

/** The snapshot without the one pointer and timestamp an import always moves: the template's current revision. */
function contentSnapshotWithoutPointer(): array
{
    $snapshot = contentSnapshot();

    foreach ($snapshot['odk_templates'] as &$template) {
        unset($template['current_revision_id'], $template['updated_at']);
    }

    return $snapshot;
}

/** The template's own module of that key. */
function baseModule(Template $template, string $key): Module
{
    return Module::query()->where('template_id', $template->getKey())->whereNull('owner_id')->where('key', $key)->firstOrFail();
}

/** The template's own list of that name. */
function baseList(Template $template, string $listName): ChoiceList
{
    return ChoiceList::query()->where('template_id', $template->getKey())->whereNull('owner_id')->where('list_name', $listName)->firstOrFail();
}

/** The template's own question of that name, in whichever of its modules it is. */
function baseRow(Template $template, string $name): SurveyRow
{
    return SurveyRow::query()
        ->where('name', $name)
        ->whereHas('variant', fn ($variant) => $variant->whereNull('owner_id')->whereHas('module', fn ($module) => $module->where('template_id', $template->getKey())->whereNull('owner_id')))
        ->firstOrFail();
}

/** The template's own choice of that name in the list; the filter key tells two of one name apart. */
function baseChoice(Template $template, string $listName, string $name, ?string $filterKey = null): Choice
{
    return Choice::query()
        ->where('choice_list_id', baseList($template, $listName)->getKey())
        ->whereNull('owner_id')
        ->where('name', $name)
        ->when($filterKey !== null, fn ($query) => $query->where('filter_key', $filterKey))
        ->firstOrFail();
}

function languageId(string $tag): int
{
    return (int) Language::query()->where('tag', $tag)->valueOrFail('id');
}

/** Runs the job of a queued import in this process, as one worker would. */
function runImportJob(Operation $operation): Operation
{
    ImportTemplateJob::for($operation)->handle(app(Operations::class));

    return $operation->refresh();
}

/** A stand-in for the workbook loader that counts its calls and can run a closure or throw before loading. */
function spyOnWorkbookLoader(?Closure $before = null): object
{
    $loader = new class($before) extends WorkbookLoader
    {
        public int $calls = 0;

        public function __construct(private ?Closure $before) {}

        public function load(string $path): array
        {
            $this->calls++;

            if ($this->before !== null) {
                ($this->before)($path);
            }

            return parent::load($path);
        }
    };

    app()->instance(WorkbookLoader::class, $loader);

    return $loader;
}

/**
 * Every row that belongs to an owner under any template, exactly as stored: owned rows, the rows of owned
 * modules and variants, the choices of owned lists, hides and form selections.
 *
 * @return array<string, array<int, array<string, mixed>>>
 */
function ownerContent(): array
{
    $rows = fn ($query): array => $query->orderBy('id')->get()->mapWithKeys(fn (object $row): array => [$row->id => (array) $row])->all();
    $ownerVariants = DB::table('odk_module_variants as v')->join('odk_modules as m', 'm.id', '=', 'v.module_id')->whereRaw('coalesce(v.owner_id, m.owner_id) is not null')->select('v.id');

    return [
        'modules' => $rows(DB::table('odk_modules')->whereNotNull('owner_id')),
        'variants' => $rows(DB::table('odk_module_variants')->whereIn('id', $ownerVariants)),
        'rows' => $rows(DB::table('odk_survey_rows')->whereIn('module_variant_id', $ownerVariants)),
        'lists' => $rows(DB::table('odk_choice_lists')->whereNotNull('owner_id')),
        'choices' => $rows(DB::table('odk_choices')->where(fn ($query) => $query->whereNotNull('owner_id')->orWhereIn('choice_list_id', DB::table('odk_choice_lists')->whereNotNull('owner_id')->select('id')))),
        'texts' => $rows(DB::table('odk_texts')->whereNotNull('owner_id')),
        'hides' => $rows(DB::table('odk_hidden_choices')),
        'form modules' => $rows(DB::table('odk_form_modules')),
        'forms' => $rows(DB::table('odk_forms')),
        'mappings' => $rows(DB::table('odk_data_mappings')->whereNotNull('owner_id')),
        'builds' => $rows(DB::table('odk_form_builds')),
    ];
}

/**
 * The owner content a successful import must leave exactly as stored: all of it except what the import's own
 * form sync writes, which is a new selection row, the position of an existing one and a form's stale mark.
 * `ownerSelections()` holds the import to what it may not change there.
 *
 * @return array<string, array<int, array<string, mixed>>>
 */
function ownerContentAnImportLeaves(): array
{
    $content = ownerContent();
    unset($content['form modules']);

    foreach ($content['forms'] as &$form) {
        unset($form['stale_since'], $form['stale_reason']);
    }

    return $content;
}

/**
 * What each owner chose for its form: the selections in the form's order, as `module key` or `!module key`
 * for one left out. An owner's own module is `own:` and its key.
 *
 * @return array<int, list<string>> Form id => its selections.
 */
function ownerSelections(): array
{
    $selections = [];

    $rows = DB::table('odk_form_modules as fm')
        ->join('odk_modules as m', 'm.id', '=', 'fm.module_id')
        ->orderBy('fm.form_id')->orderBy('fm.position')->orderBy('fm.id')
        ->get(['fm.form_id', 'fm.included', 'm.key', 'm.owner_id']);

    foreach ($rows as $row) {
        $selections[(int) $row->form_id][] = ($row->included ? '' : '!') . ($row->owner_id === null ? '' : 'own:') . $row->key;
    }

    return $selections;
}

/** The selections of one form, as `ownerSelections()` gives them. */
function selectionsOf(Form $form): array
{
    return ownerSelections()[$form->getKey()] ?? [];
}

/** The given selections without the modules named: what is left must be in the order it was in. */
function selectionsWithout(array $selections, string ...$keys): array
{
    return array_values(array_filter($selections, fn (string $selection): bool => ! in_array(ltrim($selection, '!'), $keys, true)));
}

/**
 * A template that has been imported, as far as distribution can tell, with these modules in this order. Made
 * by the factories, for the tests of forms that do not need a workbook's content. A key written `?key` is an
 * optional module.
 *
 * @param  list<string>  $keys
 * @param  array<string, mixed>  $attributes  For the template factory, `owner_id` for a private template.
 */
function templateWithModules(array $keys = ['household', 'crops', 'closing'], array $attributes = []): Template
{
    $template = Template::factory()->create($attributes);
    $revision = TemplateRevision::factory()->imported()->create(['template_id' => $template->id]);
    $template->forceFill(['current_revision_id' => $revision->id])->save();

    foreach ($keys as $index => $key) {
        addTemplateModule($template, $key, $index + 1);
    }

    return $template;
}

/**
 * Adds a module to the template at that position, as an import of a workbook with a new module does: the
 * template modules from there on move down by one. `?key` makes it optional.
 */
function addTemplateModule(Template $template, string $key, int $position): Module
{
    Module::query()->where('template_id', $template->id)->whereNull('owner_id')->where('position', '>=', $position)->increment('position');

    return Module::factory()->create([
        'template_id' => $template->id,
        'key' => ltrim($key, '?'),
        'label' => ltrim($key, '?'),
        'position' => $position,
        'is_optional' => str_starts_with($key, '?'),
    ]);
}

/**
 * Runs the closure while the host's owner model no longer returns the team, as after the host soft-deleted
 * it: the row is still there for the foreign keys, and no query of the owner model finds it.
 */
function asIfTeamWereGone(Team $team, Closure $work): mixed
{
    Team::addGlobalScope('gone', fn ($teams) => $teams->where('teams.id', '<>', $team->getKey()));

    try {
        return $work();
    } finally {
        // Drops the scope: the model boots again, without it, on its next use.
        Team::clearBootedModels();
    }
}
