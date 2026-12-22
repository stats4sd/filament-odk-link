<?php

/*
 * Section 4.7 and D7: a template item and an owner's item of the same name under one template coexist, and
 * `OwnerCollisions` is the single definition of that. `ReplacementTest` holds the choice an import brings in;
 * this file holds the four kinds, the owner filter and what is not a collision.
 */

use Stats4sd\OdkLink\Core\Imports\Template\OwnerCollision;
use Stats4sd\OdkLink\Core\Imports\Template\OwnerCollisions;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

beforeEach(fn () => prepareImports());

/**
 * The collisions as `kind:name in place` => owner ids, so a test reads as a table.
 *
 * @return array<string, list<int>>
 */
function collisions(Template $template, ?Team $owner = null): array
{
    return collect(OwnerCollisions::of($template, $owner?->id))
        ->mapWithKeys(fn (OwnerCollision $collision): array => ["{$collision->kind}:{$collision->name} in {$collision->in}" => $collision->ownerIds])
        ->all();
}

/** A module of the team's own under the template, with questions of these names. */
function teamModule(Template $template, Team $team, string $key, string ...$questions): Module
{
    $module = Module::factory()->ownedBy($team)->create(['template_id' => $template->id, 'key' => $key]);
    $variant = ModuleVariant::factory()->create(['module_id' => $module->id]);

    foreach ($questions as $name) {
        SurveyRow::factory()->create(['module_variant_id' => $variant->id, 'name' => $name]);
    }

    return $module;
}

it('finds a question of the same name in an owner\'s own module and in its replacement of another module', function () {
    $template = importedTemplate();
    $ownModuleTeam = Team::factory()->create();
    $replacingTeam = Team::factory()->create();
    teamModule($template, $ownModuleTeam, 'team_extra', 'hh_size', 'something_else');
    $replacement = ModuleVariant::factory()->replacementFor($replacingTeam)->create(['module_id' => baseModule($template, 'crops')->id]);
    SurveyRow::factory()->create(['module_variant_id' => $replacement->id, 'name' => 'hh_size']);

    // `hh_size` is a question of the template's `household`.
    expect(collisions($template))->toBe(['question:hh_size in household' => [$ownModuleTeam->id, $replacingTeam->id]]);
});

it('does not count the questions a replacement keeps from the module it replaces', function () {
    $template = importedTemplate();
    $team = Team::factory()->create();
    $replacement = ModuleVariant::factory()->replacementFor($team)->create(['module_id' => baseModule($template, 'crops')->id]);

    // `crop`, `area` and `plot_name` are questions of the template's `crops`: the replacement stands in for them.
    foreach (['crop', 'area', 'plot_name', 'team_question'] as $name) {
        SurveyRow::factory()->create(['module_variant_id' => $replacement->id, 'name' => $name]);
    }

    expect(collisions($template))->toBe([]);
});

it('finds a list and a module of the same name, each once with every owner that has one', function () {
    $template = importedTemplate();
    $teams = Team::factory()->count(2)->create();

    foreach ($teams as $team) {
        ChoiceList::factory()->ownedBy($team)->create(['template_id' => $template->id, 'list_name' => 'crop_list']);
        teamModule($template, $team, 'closing');
    }

    ChoiceList::factory()->ownedBy($teams[0])->create(['template_id' => $template->id, 'list_name' => 'team_list']);
    teamModule($template, $teams[0], 'team_extra');

    expect(collisions($template))->toBe([
        "choice_list:crop_list in {$template->title}" => $teams->modelKeys(),
        "module:closing in {$template->title}" => $teams->modelKeys(),
    ]);
});

it('answers for one owner when asked for one', function () {
    $template = importedTemplate();
    [$team, $otherTeam, $thirdTeam] = Team::factory()->count(3)->create();
    teamModule($template, $team, 'closing', 'hh_size');
    teamModule($template, $otherTeam, 'crops');
    ChoiceList::factory()->ownedBy($otherTeam)->create(['template_id' => $template->id, 'list_name' => 'region']);
    Choice::factory()->ownedBy($team)->create(['choice_list_id' => baseList($template, 'region')->id, 'name' => 'north']);

    expect(collisions($template, $team))->toBe([
        'choice:north in region' => [$team->id],
        'question:hh_size in household' => [$team->id],
        "module:closing in {$template->title}" => [$team->id],
    ])
        ->and(collisions($template, $otherTeam))->toBe([
            "choice_list:region in {$template->title}" => [$otherTeam->id],
            "module:crops in {$template->title}" => [$otherTeam->id],
        ])
        ->and(collisions($template, $thirdTeam))->toBe([]);
});

it('counts neither a retired template item nor an item under another template', function () {
    $template = importedTemplate();
    $otherTemplate = importedTemplate();
    $team = Team::factory()->create();
    teamModule($template, $team, 'closing', 'hh_size', 'respondent_name');
    ChoiceList::factory()->ownedBy($team)->create(['template_id' => $template->id, 'list_name' => 'region']);
    baseModule($template, 'closing')->update(['retired_at' => now()]);
    baseList($template, 'region')->update(['retired_at' => now()]);
    baseRow($template, 'hh_size')->update(['retired_at' => now()]);

    expect(collisions($template))->toBe(['question:respondent_name in household' => [$team->id]])
        ->and(collisions($otherTemplate))->toBe([]);
});

it('reports the question, the list and the module an import brings in beside an owner\'s, once', function () {
    $template = importedTemplate();
    $team = Team::factory()->create();
    // v2 adds the module `assets` with `owns_livestock` and `livestock_count`, and the list `yn`.
    teamModule($template, $team, 'assets', 'livestock_count');
    ChoiceList::factory()->ownedBy($team)->create(['template_id' => $template->id, 'list_name' => 'yn']);
    $replacement = ModuleVariant::factory()->replacementFor($team)->create(['module_id' => baseModule($template, 'household')->id]);
    SurveyRow::factory()->create(['module_variant_id' => $replacement->id, 'name' => 'owns_livestock']);
    // In the way before the import, so not this import's doing.
    teamModule($template, $team, 'closing');

    $operation = importWorkbook($template, workbookPath('template-v2.xlsx'));

    $reported = collect(importIssues($operation, 'owner_collision'))
        ->map(fn ($issue) => "{$issue->params['kind']}:{$issue->params['name']} in {$issue->params['in']} for " . implode(',', $issue->params['owners']))
        ->sort()->values()->all();

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($reported)->toBe([
            "choice_list:yn in {$template->title} for {$team->id}",
            "module:assets in {$template->title} for {$team->id}",
            "question:livestock_count in assets for {$team->id}",
            "question:owns_livestock in assets for {$team->id}",
        ])
        ->and(array_keys(collisions($template, $team)))->toContain("module:closing in {$template->title}", "module:assets in {$template->title}");
});
