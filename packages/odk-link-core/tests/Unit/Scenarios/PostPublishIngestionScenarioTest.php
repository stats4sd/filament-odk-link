<?php

/*
 * Post-publish scenario, part B3 of docs/plans/2026-11-27-package-review-and-redesign.md.
 *
 * Each test states the CORRECT behaviour for one step a real user or a real
 * ODK Central can produce slightly off the main path. ODK Central is faked at
 * the HTTP layer (tests/Support/FakeOdkCentral.php, shaped after the responses
 * measured on ODK Central v2026.3.1); everything from the pull onwards is the
 * real code, with the queue running inline so the whole
 * pull -> store -> media -> project chain executes.
 *
 * Tests that fail today are skipped. Each skip message reads
 * "<finding> / <ledger row> – restore in <Part C milestone>: <what goes wrong>"
 * (findings: docs/code-reviews/2026-12-01-package-review-round-2.md, part 2;
 * ledger: docs/plans/2026-11-27-hotfix-requirements-ledger.md; milestones:
 * docs/plans/2026-12-01-part-c-redesign.md). Remove the skip at that milestone,
 * when the step is re-pointed at the new models. Run them as they are with:
 *
 *   ODK_SCENARIO_RUN_KNOWN_DEFECTS=1 vendor/bin/pest tests/Unit/Scenarios
 */

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Stats4sd\OdkLink\Core\Jobs\OdkSubmissions\ProcessOdkSubmission;
use Stats4sd\OdkLink\Core\Jobs\PullSubmissionsFromXlsformQuietly;
use Stats4sd\OdkLink\Core\Models\OdkLink\DatasetVariable;
use Stats4sd\OdkLink\Core\Models\OdkLink\Entity;
use Stats4sd\OdkLink\Core\Models\OdkLink\EntityValue;
use Stats4sd\OdkLink\Core\Models\OdkLink\OdkProject;
use Stats4sd\OdkLink\Core\Models\OdkLink\Submission;
use Stats4sd\OdkLink\Core\Models\OdkLink\Xlsform;
use Stats4sd\OdkLink\Core\Models\OdkLink\XlsformVersion;
use Stats4sd\OdkLink\Core\Services\OdkLinkService;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

const SCENARIO_FORM_VERSION = '2026010101';

/**
 * The synthetic form, as the schema the core stores for it: a household with a
 * repeat of crops, each with a nested repeat of plots.
 *
 * @return array<int, array<string, string>>
 */
function scenarioSchema(): array
{
    return [
        ['name' => 'respondent_name', 'path' => '/respondent_name', 'type' => 'string', 'value_type' => 'text'],
        ['name' => 'hh_size', 'path' => '/hh_size', 'type' => 'int', 'value_type' => 'integer'],
        ['name' => 'n_children', 'path' => '/n_children', 'type' => 'int', 'value_type' => 'integer'],
        ['name' => 'location', 'path' => '/location', 'type' => 'geopoint', 'value_type' => 'geopoint'],
        ['name' => 'photo', 'path' => '/photo', 'type' => 'binary', 'value_type' => 'image'],
        ['name' => 'income', 'path' => '/income', 'type' => 'string', 'value_type' => 'select_multiple income_src'],
        ['name' => 'crop_rep', 'path' => '/crop_rep', 'type' => 'repeat'],
        ['name' => 'crop', 'path' => '/crop_rep/crop', 'type' => 'string', 'value_type' => 'text'],
        ['name' => 'area', 'path' => '/crop_rep/area', 'type' => 'decimal', 'value_type' => 'decimal'],
        ['name' => 'crop_uses', 'path' => '/crop_rep/crop_uses', 'type' => 'string', 'value_type' => 'select_multiple crop_use'],
        ['name' => 'plot_rep', 'path' => '/crop_rep/plot_rep', 'type' => 'repeat'],
        ['name' => 'plot_name', 'path' => '/crop_rep/plot_rep/plot_name', 'type' => 'string', 'value_type' => 'text'],
        ['name' => 'plot_trees', 'path' => '/crop_rep/plot_rep/plot_trees', 'type' => 'int', 'value_type' => 'integer'],
    ];
}

/**
 * The schema items that belong to one section, as XlsformTemplate::extractSections() splits them.
 *
 * @return array<int, array<string, string>>
 */
function sectionSchema(string $pathPattern): array
{
    return collect(scenarioSchema())
        ->filter(fn (array $item) => $item['type'] !== 'repeat')
        ->filter(fn (array $item) => preg_match($pathPattern, $item['path']) === 1)
        ->values()
        ->all();
}

/**
 * Answers as ODK Central's feed nests them. Unanswered questions are null.
 *
 * @param  array<string, mixed>  $answers
 * @return array<string, mixed>
 */
function household(array $answers = []): array
{
    return [
        'respondent_name' => 'Synthetic Respondent',
        'hh_size' => 4,
        'n_children' => null,
        'location' => null,
        'photo' => null,
        'income' => null,
        ...$answers,
    ];
}

/** @return array<string, mixed> */
function householdWithCropsAndPlots(): array
{
    return household([
        'hh_size' => 0,
        'n_children' => 2,
        'income' => 'farm trade',
        'crop_rep' => [
            [
                'crop' => 'maize',
                'area' => 1.5,
                'crop_uses' => 'food sale',
                'plot_rep' => [
                    ['plot_name' => 'maize-plot1', 'plot_trees' => 0],
                    ['plot_name' => 'maize-plot2', 'plot_trees' => 3],
                ],
            ],
            ['crop' => 'beans', 'area' => 0, 'crop_uses' => 'feed'],
        ],
    ]);
}

function pollForm(): int
{
    return app(OdkLinkService::class)->getSubmissions(test()->xlsform->fresh());
}

function entityCount(): int
{
    return Entity::query()->count();
}

function householdCount(): int
{
    return Entity::query()->whereNull('parent_id')->count();
}

/** Only values of entities that still exist, so the count does not depend on how the schema cascades an entity delete. */
function storedValue(string $variable): ?string
{
    return EntityValue::query()->whereHas('entity')->where('dataset_variable_name', $variable)->value('value');
}

/** @return array<string, string> */
function answersOf(Entity $entity): array
{
    return $entity->values()->pluck('value', 'dataset_variable_name')->all();
}

function storedSubmission(string $odkId): Submission
{
    return Submission::query()->where('odk_id', $odkId)->sole();
}

beforeEach(function () {
    Cache::flush();
    Storage::fake('media');
    Storage::fake('public');
    config()->set('queue.default', 'sync');

    $team = Team::createQuietly(['name' => 'Scenario Team']);

    OdkProject::create(['id' => 99, 'name' => 'Scenario Project', 'owner_type' => Team::class, 'owner_id' => $team->id]);

    $template = makeXlsformTemplate('Scenario Template');

    $this->datasetId = DB::table('datasets')->insertGetId(['name' => 'scenario-households']);
    $this->cropsDatasetId = DB::table('datasets')->insertGetId(['name' => 'scenario-crops']);
    $this->plotsDatasetId = DB::table('datasets')->insertGetId(['name' => 'scenario-plots']);

    foreach (['respondent_name', 'hh_size', 'n_children', 'location', 'photo', 'income'] as $variable) {
        DB::table('dataset_variables')->insert([
            'dataset_id' => $this->datasetId, 'name' => $variable, 'label' => $variable, 'type' => 'text',
        ]);
    }

    $rootSectionId = DB::table('xlsform_template_sections')->insertGetId([
        'xlsform_template_id' => $template->id,
        'dataset_id' => $this->datasetId,
        'structure_item' => 'root',
        'schema' => json_encode(sectionSchema('#^/[^/]+$#')),
    ]);

    $cropSectionId = DB::table('xlsform_template_sections')->insertGetId([
        'xlsform_template_id' => $template->id,
        'dataset_id' => $this->cropsDatasetId,
        'parent_id' => $rootSectionId,
        'structure_item' => 'crop_rep',
        'is_repeat' => 1,
        'schema' => json_encode(sectionSchema('#^/crop_rep/[^/]+$#')),
    ]);

    DB::table('xlsform_template_sections')->insert([
        'xlsform_template_id' => $template->id,
        'dataset_id' => $this->plotsDatasetId,
        'parent_id' => $cropSectionId,
        'structure_item' => 'plot_rep',
        'is_repeat' => 1,
        'schema' => json_encode(sectionSchema('#^/crop_rep/plot_rep/[^/]+$#')),
    ]);

    $moduleVersion = addModuleVersion($template, 'livelihoods');

    foreach (['income_src' => ['farm', 'trade', 'wage'], 'crop_use' => ['food', 'sale', 'feed']] as $listName => $choices) {
        $choiceList = addChoiceList($moduleVersion, $listName);

        foreach ($choices as $choice) {
            addChoiceListEntry($choiceList, $choice);
        }
    }

    $xlsformId = DB::table('xlsforms')->insertGetId([
        'xlsform_template_id' => $template->id,
        'owner_id' => $team->id,
        'title' => 'Scenario Survey',
        'odk_id' => 'scenario-form',
        'has_latest_template' => 1,
        'is_active' => 1,
    ]);

    DB::table('selected_xlsform_module_versions')->insert([
        'xlsform_module_version_id' => $moduleVersion->id,
        'xlsform_id' => $xlsformId,
    ]);

    $this->versionId = DB::table('xlsform_versions')->insertGetId([
        'xlsform_id' => $xlsformId,
        'version' => SCENARIO_FORM_VERSION,
        'odk_version' => SCENARIO_FORM_VERSION,
        'schema' => json_encode(scenarioSchema()),
        'active' => 1,
    ]);

    $this->team = $team;
    $this->xlsform = Xlsform::findOrFail($xlsformId);

    $this->central = new FakeOdkCentral(projectId: 99, formId: 'scenario-form', formVersion: SCENARIO_FORM_VERSION);

    $central = $this->central;

    Http::fake(fn (Request $request) => $central->respond($request));
});

afterEach(function () {
    date_default_timezone_set('UTC');
});

// ─── Baseline: the main path ─────────────────────────────────────────────────

it('step 1: stores a new submission and projects it into one entity', function () {
    $this->central->submit('uuid:hh-1', household(['hh_size' => 4]));

    expect(pollForm())->toBe(1)
        ->and(Submission::query()->count())->toBe(1)
        ->and(entityCount())->toBe(1)
        ->and(storedValue('hh_size'))->toBe('4');
});

it('step 2: does nothing when the same poll runs again', function () {
    $this->central->submit('uuid:hh-1', household());

    pollForm();

    expect(pollForm())->toBe(0)
        ->and(entityCount())->toBe(1);
});

it('step 3: keeps an answer of zero', function () {
    $this->central->submit('uuid:hh-1', household(['n_children' => 0]));

    pollForm();

    expect(storedValue('n_children'))->toBe('0');
});

// ─── Slightly off the main path ──────────────────────────────────────────────

it('step 4: replaces the entity when a submission is edited on Central', function () {
    $this->central->submit('uuid:hh-1', household(['hh_size' => 4]));
    pollForm();

    $this->central->edit('uuid:hh-1', ['hh_size' => 5]);
    pollForm();

    expect(Submission::query()->count())->toBe(1)
        ->and(entityCount())->toBe(1)
        ->and(storedValue('hh_size'))->toBe('5');
})->skip(fn () => knownDefect('P8'), 'P8 / L95 – restore in C9: an edited submission is projected twice.');

it('step 5: projects once when the processing job is retried', function () {
    $this->central->submit('uuid:hh-1', household());
    pollForm();

    $submission = Submission::query()->sole();

    // What a queue worker does after a failed or interrupted attempt.
    (new ProcessOdkSubmission($submission, $submission->content, XlsformVersion::findOrFail($this->versionId)))->handle();

    expect(entityCount())->toBe(1);
})->skip(fn () => knownDefect('P8'), 'P8 / L95, L96 – restore in C9: a retried job adds a second entity tree.');

it('step 6: still ingests the older submissions when a newer one has an unknown form version', function () {
    $this->central->submit('uuid:hh-older', household());
    $this->central->submit('uuid:hh-unknown-version', household(), formVersion: 'published-directly-on-central');
    $this->central->submit('uuid:hh-newer', household());

    try {
        pollForm();
    } catch (Throwable) {
        // The batch may report the problem, but it must not lose the good submissions.
    }

    expect(Submission::query()->where('odk_id', 'uuid:hh-newer')->exists())->toBeTrue()
        ->and(Submission::query()->where('odk_id', 'uuid:hh-older')->exists())->toBeTrue();
})->skip(fn () => knownDefect('P13'), 'P13 / L94 – restore in C9: the feed is newest first, so one unknown form version blocks every older submission, on every poll.');

it('step 7: stores a location answer', function () {
    $this->central->submit('uuid:hh-1', household([
        'location' => ['type' => 'Point', 'coordinates' => [36.8219, -1.2921, 1661], 'properties' => ['accuracy' => 4.5]],
    ]));

    pollForm();

    expect(EntityValue::query()->where('dataset_variable_name', 'location')->exists())->toBeTrue();
})->skip(fn () => knownDefect('P11'), 'P11 / L95 – restore in C9: location answers arrive as GeoJSON objects and are dropped from entities.');

it('step 8: removes a submission that was deleted on Central', function () {
    $this->central->submit('uuid:hh-1', household());
    $this->central->submit('uuid:hh-2', household());
    pollForm();

    $this->central->delete('uuid:hh-2');
    pollForm();

    expect(Submission::query()->where('odk_id', 'uuid:hh-2')->exists())->toBeFalse()
        ->and(entityCount())->toBe(1);
})->skip(fn () => knownDefect('P15'), 'P15 / L95 – restore in C9: submissions deleted on Central stay on the platform.');

it('step 9: keeps polling after a locally deleted submission is edited on Central', function () {
    $this->central->submit('uuid:hh-older', household(['hh_size' => 4]));
    $this->central->submit('uuid:hh-deleted-locally', household());
    pollForm();

    storedSubmission('uuid:hh-deleted-locally')->delete();

    $olderRevision = $this->central->edit('uuid:hh-older', ['hh_size' => 5]);
    $this->central->edit('uuid:hh-deleted-locally', ['hh_size' => 6]);
    $this->central->submit('uuid:hh-newer', household());

    try {
        pollForm();
    } catch (Throwable) {
        // Whatever the policy for the deleted one, the work on the others must arrive.
    }

    expect(Submission::query()->where('odk_id', 'uuid:hh-newer')->exists())->toBeTrue()
        ->and(storedSubmission('uuid:hh-older')->odk_latest_version_id)->toBe($olderRevision);
})->skip(fn () => knownDefect('P14'), 'P14 / L94 – restore in C9: a soft-deleted submission edited on Central fails every poll and blocks the work on every older submission.');

it('step 10: does not project into entities when the root section has no dataset, and says why', function () {
    DB::table('xlsform_template_sections')->update(['dataset_id' => null]);
    $this->central->submit('uuid:hh-1', household());

    $thrown = null;

    try {
        pollForm();
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    // A missing mapping is a configuration problem to report, not a PHP error.
    expect($thrown)->not->toBeInstanceOf(Error::class)
        ->and($thrown)->not->toBeInstanceOf(ErrorException::class);
})->skip(fn () => knownDefect('P9'), 'P9 / L95 – restore in C9: an unmapped root section fails every submission with a null dereference.');

// ─── Two owners ──────────────────────────────────────────────────────────────

it('step 11: keeps the values of two datasets apart when they share a variable name', function () {
    $this->central->submit('uuid:hh-1', household(['hh_size' => 4]));
    pollForm();

    $otherDatasetId = DB::table('datasets')->insertGetId(['name' => 'another-teams-dataset']);
    $otherVariableId = DB::table('dataset_variables')->insertGetId([
        'dataset_id' => $otherDatasetId, 'name' => 'hh_size', 'label' => 'Household size', 'type' => 'text',
    ]);

    // The other dataset has no entities at all, so its "hh_size" variable has no values.
    expect(DatasetVariable::findOrFail($otherVariableId)->values()->count())->toBe(0);
})->skip(fn () => knownDefect('P3'), 'P3 / L93 – restore in C8: values are joined on variable name only, across datasets and owners.');

// ─── The Enketo return route ─────────────────────────────────────────────────

it('step 12: refuses the submission update route to a guest without calling Central', function () {
    $this->central->submit('uuid:hh-1', household());
    pollForm();

    $requestsBefore = count(Http::recorded());

    $response = $this->get(route('submission.update', ['submission' => Submission::query()->sole()->id]));

    expect($response->status())->toBeIn([401, 403, 302])
        ->and(count(Http::recorded()))->toBe($requestsBefore);
})->skip(fn () => knownDefect('P2'), 'P2 / L84 – restore in C2: a guest can trigger a call to Central with platform credentials.');

// ─── Shapes that work today (regression) ─────────────────────────────────────

it('step 13: projects nested repeats, zero values and select_multiple answers', function () {
    $this->central->submit('uuid:hh-1', householdWithCropsAndPlots());

    pollForm();

    $householdEntity = Entity::query()->whereNull('parent_id')->sole();
    $crops = Entity::query()->where('dataset_id', $this->cropsDatasetId)->get()->keyBy(fn (Entity $crop) => answersOf($crop)['crop']);
    $plots = Entity::query()->where('dataset_id', $this->plotsDatasetId)->get()->keyBy(fn (Entity $plot) => answersOf($plot)['plot_name']);

    expect(entityCount())->toBe(5)
        ->and(answersOf($householdEntity))->toMatchArray([
            'hh_size' => '0',
            'n_children' => '2',
            'income' => 'farm trade',
            'income_farm' => '1',
            'income_trade' => '1',
            'income_wage' => '0',
        ])
        ->and($crops->keys()->all())->toEqualCanonicalizing(['maize', 'beans'])
        ->and($crops->pluck('parent_id')->unique()->all())->toBe([$householdEntity->id])
        ->and(answersOf($crops['maize']))->toMatchArray(['area' => '1.5', 'crop_uses' => 'food sale', 'crop_uses_food' => '1', 'crop_uses_sale' => '1', 'crop_uses_feed' => '0'])
        ->and(answersOf($crops['beans']))->toMatchArray(['area' => '0', 'crop_uses' => 'feed', 'crop_uses_feed' => '1', 'crop_uses_food' => '0'])
        ->and($plots->keys()->all())->toEqualCanonicalizing(['maize-plot1', 'maize-plot2'])
        ->and($plots->pluck('parent_id')->unique()->all())->toBe([$crops['maize']->id])
        ->and(answersOf($plots['maize-plot1']))->toMatchArray(['plot_trees' => '0'])
        ->and(answersOf($plots['maize-plot2']))->toMatchArray(['plot_trees' => '3']);
});

// ─── Attachments ─────────────────────────────────────────────────────────────

it('step 14: fetches a photo that reaches Central after the submission was first polled', function () {
    $this->central->submit('uuid:hh-1', household(['photo' => 'photo.jpg']), attachments: ['photo.jpg' => null]);
    pollForm();

    $this->central->uploadAttachment('uuid:hh-1', 'photo.jpg', 'synthetic-jpeg-bytes');
    pollForm();

    expect(storedSubmission('uuid:hh-1')->media()->count())->toBe(1);
})->skip(fn () => knownDefect('P12a'), 'P12a / L94 – restore in C9: a late attachment changes neither updatedAt nor the instance id, so no later poll fetches it.');

it('step 15: keeps ingesting when an expected attachment is not on Central yet', function () {
    $this->central->submit('uuid:hh-older', household());
    $this->central->submit(
        'uuid:hh-half-uploaded',
        household(['photo' => 'photo.jpg']),
        attachments: ['photo.jpg' => 'synthetic-jpeg-bytes', 'consent_form.jpg' => null],
    );

    try {
        pollForm();
    } catch (Throwable) {
        // The missing file may be reported, but it must not stop the batch.
    }

    expect(storedSubmission('uuid:hh-half-uploaded')->media()->count())->toBe(1)
        ->and(Submission::query()->where('odk_id', 'uuid:hh-older')->exists())->toBeTrue();
})->skip(fn () => knownDefect('P12b'), 'P12b / L94 – restore in C9: the 404 for a not-yet-uploaded attachment aborts the pull, losing every older submission.');

it('step 16: keeps one copy of an attachment when the submission is edited', function () {
    $this->central->submit('uuid:hh-1', household(['photo' => 'photo.jpg']), attachments: ['photo.jpg' => 'synthetic-jpeg-bytes']);
    pollForm();

    $this->central->edit('uuid:hh-1', ['hh_size' => 5]);
    pollForm();

    expect(storedSubmission('uuid:hh-1')->media()->count())->toBe(1);
})->skip(fn () => knownDefect('P5'), 'P5 / L94 – restore in C9: every edit downloads and attaches each file again.');

// ─── Idempotency ─────────────────────────────────────────────────────────────

it('step 17: projects once when two polls overlap', function () {
    $this->central->submit('uuid:hh-1', household());

    // The second pull starts and finishes after the first has read what is stored and before it reads the feed.
    $this->central->beforeNextFeedResponse(fn () => pollForm());
    pollForm();

    expect(Submission::query()->count())->toBe(1)
        ->and(householdCount())->toBe(1);
})->skip(fn () => knownDefect('P8'), 'P8, P21 / L94, L95 – restore in C9: nothing stops two pulls projecting the same submission.');

it('step 18: leaves no partial entities when projection fails part-way', function () {
    Entity::creating(function (Entity $entity) {
        if ($entity->parent_id !== null) {
            throw new RuntimeException('Simulated database failure while projecting a repeat instance.');
        }
    });

    $this->central->submit('uuid:hh-1', householdWithCropsAndPlots());

    try {
        pollForm();
    } catch (Throwable) {
        // The failure is expected; what it leaves behind is the point.
    }

    expect(entityCount())->toBe(0);
})->skip(fn () => knownDefect('P8'), 'P8 / L95 – restore in C9: projection is not transactional, so a failure leaves an orphan root entity that a retry duplicates.');

it('step 19: projects once when a normal poll follows the quiet pull', function () {
    $this->central->submit('uuid:hh-1', household());

    PullSubmissionsFromXlsformQuietly::dispatchSync($this->xlsform);
    pollForm();

    expect(Submission::query()->count())->toBe(1)
        ->and(householdCount())->toBe(1);
})->skip(fn () => knownDefect('P14'), 'P14 / L94 – restore in C9: the quiet pull stores no latest version id, so the next poll treats every row as edited and projects it twice.');

// ─── Form versions and choice lists ──────────────────────────────────────────

it('step 20: keeps renamed and removed questions of a submission made on the previous form version', function () {
    $rootSchemaOfVersionTwo = collect(sectionSchema('#^/[^/]+$#'))
        ->map(fn (array $item) => $item['name'] === 'n_children' ? [...$item, 'name' => 'n_under5', 'path' => '/n_under5'] : $item)
        ->all();

    DB::table('xlsform_template_sections')->where('structure_item', 'root')->update(['schema' => json_encode($rootSchemaOfVersionTwo)]);
    DB::table('xlsform_template_sections')->where('structure_item', 'plot_rep')->delete();
    DB::table('xlsform_versions')->insert([
        'xlsform_id' => $this->xlsform->id, 'version' => '2026020202', 'odk_version' => '2026020202', 'active' => 1,
    ]);

    $this->central->submit('uuid:hh-on-version-one', householdWithCropsAndPlots(), formVersion: SCENARIO_FORM_VERSION);
    pollForm();

    expect(storedValue('n_children'))->toBe('2')
        ->and(Entity::query()->where('dataset_id', $this->plotsDatasetId)->count())->toBe(2);
})->skip(fn () => knownDefect('P9'), 'P9 / L90, L95 – restore in C9: projection reads the template\'s current sections, not the schema stored with the submission\'s form version.');

it('step 21: still projects a select_multiple answer whose choice list cannot be resolved', function () {
    DB::table('selected_xlsform_module_versions')->delete();
    $this->central->submit('uuid:hh-1', household(['income' => 'farm trade']));

    $thrown = null;

    try {
        pollForm();
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    expect($thrown)->not->toBeInstanceOf(Error::class)
        ->and($thrown)->not->toBeInstanceOf(ErrorException::class)
        ->and(storedValue('income'))->toBe('farm trade');
})->skip(fn () => knownDefect('P10'), 'P10 / L95 – restore in C9: a select_multiple whose list the form no longer selects fails the job with a null dereference.');

// ─── Review state, sessions, timezone ────────────────────────────────────────

it('step 22: records a rejection made on Central and leaves the submission out of the projection', function () {
    $this->central->submit('uuid:hh-1', household());
    pollForm();

    $this->central->review('uuid:hh-1', 'rejected');
    pollForm();

    $submission = Submission::withTrashed()->where('odk_id', 'uuid:hh-1')->sole();
    $isMarkedRejected = data_get($submission->content, '__system.reviewState') === 'rejected';

    expect($submission->trashed() || $isMarkedRejected)->toBeTrue()
        ->and(entityCount())->toBe(0);
})->skip(fn () => knownDefect('P15'), 'P15, D12 / L95 – restore in C9: a review state set on Central is never read again (decision D12: rejected is soft-deleted or marked rejected).');

it('step 23: signs in again once when Central has dropped the session, then finishes the poll', function () {
    $this->central->submit('uuid:hh-1', household());
    pollForm();

    $this->central->invalidateSessions();
    $this->central->submit('uuid:hh-2', household());

    expect(pollForm())->toBe(1)
        ->and($this->central->sessionsOpened())->toBe(2);
})->skip(fn () => knownDefect('P20'), 'P20 / L88 – restore in C5: a 401.2 is not recovered from; every poll fails until the cached token expires.');

it('step 24: keeps the entities of an edited submission when the app timezone is not UTC', function () {
    config()->set('app.timezone', 'Africa/Nairobi');
    date_default_timezone_set('Africa/Nairobi');

    $this->central->submit('uuid:hh-1', household(['hh_size' => 4]));
    pollForm();

    $this->central->edit('uuid:hh-1', ['hh_size' => 5]);

    try {
        app(OdkLinkService::class)->updateSubmission(storedSubmission('uuid:hh-1'));
    } catch (Throwable) {
        // The edit return may fail, but it must not destroy what was projected.
    }

    expect(householdCount())->toBe(1)
        ->and(storedValue('hh_size'))->toBe('5');
})->skip(fn () => knownDefect('P16'), 'P16 – restore in C9: the updatedAt filter is built in app time, matches nothing, and the entities are deleted before the error.');
