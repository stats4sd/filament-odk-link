<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Stats4sd\OdkLink\Core\Deletion\DeletionBlocker;
use Stats4sd\OdkLink\Core\Deletion\DeletionEffect;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpact;
use Stats4sd\OdkLink\Core\Deletion\RemoteEffect;
use Stats4sd\OdkLink\Core\Exceptions\DeletionRefused;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\Submission;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\DeletionScenarios;

/*
 * U7: what a delete would do is reported before it is done, from counts alone. This is the array a
 * confirmation screen renders.
 */

beforeEach(function () {
    Storage::fake('local');
});

it('reports a template\'s blockers with their counts and owners, and the rows that would go', function () {
    $template = DeletionScenarios::importedTemplate();
    $template->update(['title' => 'Baseline survey']);
    $first = Team::factory()->create();
    $second = Team::factory()->create();
    Form::factory()->ownedBy($first)->create(['template_id' => $template->id]);
    Form::factory()->ownedBy($second)->create(['template_id' => $template->id]);
    Module::factory()->ownedBy($second)->create(['template_id' => $template->id]);

    expect($template->deletionImpact()->toArray())->toBe([
        'subject' => ['type' => 'odk_template', 'id' => $template->id, 'label' => 'Baseline survey'],
        'can_delete' => false,
        'blockers' => [
            ['code' => 'forms_exist', 'count' => 2, 'owners' => [$first->id, $second->id]],
            ['code' => 'owner_content_exists', 'count' => 1, 'owners' => [$second->id]],
        ],
        'removes' => [
            ['kind' => 'template_revisions', 'count' => 2],
            ['kind' => 'template_attachments', 'count' => 2],
            ['kind' => 'modules', 'count' => 2],
            ['kind' => 'module_variants', 'count' => 1],
            ['kind' => 'survey_rows', 'count' => 2],
            ['kind' => 'choice_lists', 'count' => 1],
            ['kind' => 'choices', 'count' => 2],
            ['kind' => 'texts', 'count' => 4],
            ['kind' => 'data_mappings', 'count' => 1],
            ['kind' => 'data_tables', 'count' => 1],
            ['kind' => 'variables', 'count' => 1],
            ['kind' => 'operations', 'count' => 1],
            ['kind' => 'media', 'count' => 3],
        ],
        'remote' => [],
    ]);
});

it('reports a deletable row with no blockers', function () {
    $language = Language::factory()->create(['name' => 'Kiswahili']);

    $impact = $language->deletionImpact();

    expect($impact->canDelete())->toBeTrue()
        ->and($impact->toArray())->toBe([
            'subject' => ['type' => 'odk_language', 'id' => $language->id, 'label' => 'Kiswahili'],
            'can_delete' => true,
            'blockers' => [],
            'removes' => [],
            'remote' => [],
        ]);
});

it('reports a form\'s submissions and what goes with the form', function () {
    $team = Team::factory()->create();
    $form = DeletionScenarios::teamFormOn(DeletionScenarios::importedTemplate(), $team);
    Submission::factory()->count(3)->create(['form_id' => $form->id]);

    $impact = $form->deletionImpact()->toArray();

    expect($impact['blockers'])->toBe([['code' => 'submissions_exist', 'count' => 3, 'owners' => [$team->id]]])
        ->and(collect($impact['removes'])->pluck('count', 'kind')->all())->toMatchArray(['form_builds' => 1, 'texts' => 5, 'media' => 3]);
});

it('reports an owner\'s submissions and every ODK Link row that names it', function () {
    $team = Team::factory()->create(['name' => 'Kenya Team']);
    $form = Form::factory()->ownedBy($team)->create();
    Submission::factory()->count(2)->create(['form_id' => $form->id]);

    expect(DeletionImpact::forOwner($team)->toArray())->toBe([
        'subject' => ['type' => 'odk_owner', 'id' => $team->id, 'label' => 'Kenya Team'],
        'can_delete' => false,
        'blockers' => [
            ['code' => 'submissions_exist', 'count' => 2, 'owners' => [$team->id]],
            ['code' => 'owner_content_exists', 'count' => 1, 'owners' => [$team->id]],
        ],
        'removes' => [],
        'remote' => [],
    ]);
});

it('writes nothing while it counts', function () {
    $template = DeletionScenarios::importedTemplate();
    $form = DeletionScenarios::teamFormOn($template, $team = Team::factory()->create());
    DB::flushQueryLog();
    DB::enableQueryLog();

    $template->deletionImpact();
    $form->deletionImpact();
    DeletionImpact::forOwner($team);

    $writes = array_filter(DB::getQueryLog(), fn (array $query) => preg_match('/^\s*select\b/i', $query['query']) !== 1);

    expect(DB::getQueryLog())->not->toBeEmpty()
        ->and($writes)->toBe([]);
});

it('carries its values to an array, including a remote effect', function () {
    $impact = new DeletionImpact('odk_form', 7, 'Household', [new DeletionBlocker('submissions_exist', 9, [3])], [new DeletionEffect('form_builds', 2)], [new RemoteEffect('form', 'household', 'delete')]);

    expect($impact->toArray())->toBe([
        'subject' => ['type' => 'odk_form', 'id' => 7, 'label' => 'Household'],
        'can_delete' => false,
        'blockers' => [['code' => 'submissions_exist', 'count' => 9, 'owners' => [3]]],
        'removes' => [['kind' => 'form_builds', 'count' => 2]],
        'remote' => [['kind' => 'form', 'identifier' => 'household', 'action' => 'delete']],
    ]);
});

it('says in one safe sentence why a delete was refused', function () {
    $template = Template::factory()->create(['title' => 'Baseline survey']);
    Form::factory()->count(2)->create(['template_id' => $template->id]);
    $single = Template::factory()->create(['title' => 'Endline survey']);
    Form::factory()->create(['template_id' => $single->id]);

    expect(DeletionRefused::because($template->deletionImpact())->getMessage())->toBe('Baseline survey cannot be deleted. 2 forms use it.')
        ->and(DeletionRefused::because($single->deletionImpact())->getMessage())->toBe('Endline survey cannot be deleted. One form uses it.');
});
