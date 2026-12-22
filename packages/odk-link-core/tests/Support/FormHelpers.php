<?php

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\SetOwnerText;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Forms\Definition\FormDefinition;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedChoice;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedModule;
use Stats4sd\OdkLink\Core\Forms\FormResolver;
use Stats4sd\OdkLink\Core\Forms\FormValidation;
use Stats4sd\OdkLink\Core\Forms\FormValidator;
use Stats4sd\OdkLink\Core\Imports\Template\FormCreator;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

/** The actor of a test that is not about who may act. */
function asSystem(): Actor
{
    return Actor::system('package test');
}

/** The team's form of the template, made as distribution makes it. A new team when none is given. */
function formOf(Template $template, ?Team $team = null): Form
{
    return app(FormCreator::class)->create($template, $team ?? Team::factory()->create());
}

function resolveForm(Form $form): FormDefinition
{
    return app(FormResolver::class)->resolve($form->refresh());
}

function validateForm(Form $form): FormValidation
{
    return app(FormValidator::class)->validate(resolveForm($form));
}

/** @return list<string> The form's module keys in order, each as `key`, `key (replacement)` or `key (own)`. */
function resolvedModules(Form $form): array
{
    return array_map(
        fn (ResolvedModule $module): string => $module->source === ResolvedModule::TEMPLATE ? $module->key : "{$module->key} ({$module->source})",
        resolveForm($form)->modules,
    );
}

/** @return list<string> The names of the form's choices of that list, in order; `name|filter` under a cascade filter. */
function resolvedChoices(Form $form, string $listName): array
{
    return array_map(
        fn (ResolvedChoice $choice): string => $choice->filterKey === '' ? $choice->name : "{$choice->name}|{$choice->filterKey}",
        resolveForm($form)->list($listName)?->choices ?? [],
    );
}

/** The text the form shows for a question's field in a language, or null when it shows none. */
function resolvedText(Form $form, string $question, string $tag, TextField $field = TextField::Label): ?string
{
    return resolveForm($form)->row($question)?->text($field, $tag)?->text;
}

/** Sets the owner's text of a question or a choice as the system. */
function setOwnerText(Form $form, SurveyRow | Choice $item, string $tag, ?string $text, TextField $field = TextField::Label): ?Text
{
    return app(SetOwnerText::class)->handle(asSystem(), $form, $item, $field, Language::query()->where('tag', $tag)->firstOrFail(), $text);
}

/** Whether, and why, each form is marked as possibly out of date: form id => reason or null. */
function staleReasons(Form ...$forms): array
{
    return DB::table('odk_forms')->whereIn('id', array_map(fn (Form $form) => $form->id, $forms))->orderBy('id')->pluck('stale_reason', 'id')->all();
}

/** Clears the stale mark, as a build will: a test can then see what the next change marks. */
function clearStale(Form ...$forms): void
{
    DB::table('odk_forms')->whereIn('id', array_map(fn (Form $form) => $form->id, $forms))->update(['stale_since' => null, 'stale_reason' => null]);
}

/** Every row an owner can write under a template, exactly as stored, to show that a refused or empty change wrote nothing. */
function ownerRows(): array
{
    $content = ownerContent();
    unset($content['builds']);
    $content['owner languages'] = DB::table('odk_owner_languages')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();

    return $content;
}
