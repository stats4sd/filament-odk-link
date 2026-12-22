<?php

/*
 * L69, L86 and A3: an owner chooses the languages its forms are built in, in its own order; with none
 * chosen a form has its template's languages; the choice is that owner's alone.
 */

use Stats4sd\OdkLink\Core\Actions\SetOwnerLanguages;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Forms\ProblemCode;
use Stats4sd\OdkLink\Core\Models\OwnerLanguage;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;

beforeEach(fn () => prepareImports());

/** @param  list<string>  $tags  In the owner's order. */
function setOwnerLanguages(Team $team, array $tags, ?Actor $by = null): void
{
    app(SetOwnerLanguages::class)->handle($by ?? asSystem(), $team, array_map(languageId(...), $tags));
}

/** @return list<string> The tags the owner has chosen, in its order. */
function chosenLanguages(Team $team): array
{
    return OwnerLanguage::query()
        ->where('owner_id', $team->id)
        ->orderBy('position')
        ->with('language')
        ->get()
        ->pluck('language.tag')
        ->all();
}

/*
 * `expectGuarded()` takes the owner from an owned subject. Here the subject is the owner itself, so the
 * same protections are shown case by case.
 */
describe('is guarded as a change to the owner\'s forms', function () {
    beforeEach(function () {
        $this->grants = GrantTable::install();
        $this->team = Team::factory()->create();
        $this->user = User::create(['name' => 'Team user']);
    });

    it('refuses a user with no grant', function () {
        expect(fn () => setOwnerLanguages($this->team, ['fr'], Actor::user($this->user)))->toThrow(AccessDenied::class)
            ->and(chosenLanguages($this->team))->toBe([]);
    });

    it('refuses a user granted the ability for another team, and at platform scope', function () {
        $this->grants->grant($this->user, Ability::FormsManage, [Access::View, Access::Change], Team::factory()->create());
        $this->grants->grant($this->user, Ability::FormsManage, [Access::View, Access::Change]);

        expect(fn () => setOwnerLanguages($this->team, ['fr'], Actor::user($this->user)))->toThrow(AccessDenied::class)
            ->and(chosenLanguages($this->team))->toBe([]);
    });

    it('refuses a user granted another ability for the team', function () {
        $this->grants->grant($this->user, Ability::TextsManage, [Access::View, Access::Change], $this->team);

        expect(fn () => setOwnerLanguages($this->team, ['fr'], Actor::user($this->user)))->toThrow(AccessDenied::class);
    });

    it('refuses a granted user while the team is inactive', function () {
        $team = Team::factory()->inactive()->create();
        $this->grants->grant($this->user, Ability::FormsManage, Access::Change, $team);

        expect(fn () => setOwnerLanguages($team, ['fr'], Actor::user($this->user)))->toThrow(OwnerInactive::class)
            ->and(chosenLanguages($team))->toBe([]);
    });

    it('lets a user granted the change for the team choose', function () {
        $this->grants->grant($this->user, Ability::FormsManage, Access::Change, $this->team);

        setOwnerLanguages($this->team, ['fr'], Actor::user($this->user));

        expect(chosenLanguages($this->team))->toBe(['fr']);
    });
});

it('stores the languages in the given order, and the form follows it', function () {
    $form = formOf(importedTemplate());
    $team = Team::query()->findOrFail($form->owner_id);

    setOwnerLanguages($team, ['fr-SN', 'en', 'fr']);

    expect(chosenLanguages($team))->toBe(['fr-SN', 'en', 'fr'])
        ->and(resolveForm($form)->languageTags())->toBe(['fr-SN', 'en', 'fr']);
});

it('replaces the selection', function () {
    $form = formOf(importedTemplate());
    $team = Team::query()->findOrFail($form->owner_id);
    setOwnerLanguages($team, ['fr-SN', 'en', 'fr']);

    setOwnerLanguages($team, ['fr', 'en']);

    expect(chosenLanguages($team))->toBe(['fr', 'en'])
        ->and(resolveForm($form)->languageTags())->toBe(['fr', 'en']);
});

it('gives a form its template\'s languages, the default first and the rest by tag, when none is chosen', function () {
    $form = formOf(importedTemplate());
    $team = Team::query()->findOrFail($form->owner_id);

    expect(resolveForm($form)->languageTags())->toBe(['en', 'fr', 'fr-SN']);

    setOwnerLanguages($team, ['fr-SN', 'fr']);
    setOwnerLanguages($team, []);

    expect(chosenLanguages($team))->toBe([])
        ->and(resolveForm($form)->languageTags())->toBe(['en', 'fr', 'fr-SN']);
});

it('lets an owner choose a language the template has no text in', function () {
    $form = formOf(importedTemplate());
    $team = Team::query()->findOrFail($form->owner_id);

    setOwnerLanguages($team, ['en', 'es']);

    expect(resolveForm($form)->languageTags())->toBe(['en', 'es']);
});

it('refuses a list that is not installed languages, each once, and changes nothing', function (Closure $languageIds) {
    $form = formOf(importedTemplate());
    $team = Team::query()->findOrFail($form->owner_id);
    setOwnerLanguages($team, ['fr', 'en']);
    clearStale($form);
    $before = ownerRows();

    expect(fn () => app(SetOwnerLanguages::class)->handle(asSystem(), $team, $languageIds()))->toThrow(InvalidArgumentException::class)
        ->and(ownerRows())->toBe($before);
})->with([
    'a language twice' => [fn () => [languageId('en'), languageId('fr'), languageId('en')]],
    'a language that is not installed' => [fn () => [languageId('en'), languageId('es') + 1000]],
]);

it('writes and marks nothing for the same languages in the same order', function () {
    $form = formOf(importedTemplate());
    $team = Team::query()->findOrFail($form->owner_id);
    setOwnerLanguages($team, ['fr', 'en']);
    clearStale($form);
    $before = ownerRows();
    $this->travel(1)->hours();

    setOwnerLanguages($team, ['fr', 'en']);

    expect(ownerRows())->toBe($before)
        ->and(staleReasons($form))->toBe([$form->id => null]);
});

it('marks the form when only the order changes', function () {
    $form = formOf(importedTemplate());
    $team = Team::query()->findOrFail($form->owner_id);
    setOwnerLanguages($team, ['fr', 'en']);
    clearStale($form);

    setOwnerLanguages($team, ['en', 'fr']);

    expect(staleReasons($form))->toBe([$form->id => MarkFormsStale::OWNER_LANGUAGES]);
});

it('marks every form of the owner and no other team\'s', function () {
    $team = Team::factory()->create();
    $imported = importedTemplate();
    $second = templateWithModules();
    $formOfImported = formOf($imported, $team);
    $formOfSecond = formOf($second, $team);
    $otherTeamsForm = formOf($imported);

    setOwnerLanguages($team, ['fr']);

    expect(staleReasons($formOfImported, $formOfSecond, $otherTeamsForm))->toBe([
        $formOfImported->id => MarkFormsStale::OWNER_LANGUAGES,
        $formOfSecond->id => MarkFormsStale::OWNER_LANGUAGES,
        $otherTeamsForm->id => null,
    ])->and(resolveForm($otherTeamsForm)->languageTags())->toBe(['en', 'fr', 'fr-SN']);
});

it('keeps the template\'s default language as the form\'s when it is chosen', function () {
    $form = formOf(importedTemplate());
    setOwnerLanguages(Team::query()->findOrFail($form->owner_id), ['fr', 'en']);

    $definition = resolveForm($form);

    expect($definition->defaultLanguage?->tag)->toBe('en')
        ->and($definition->defaultLanguageAvailable)->toBeTrue()
        ->and(validateForm($form)->of(ProblemCode::DefaultLanguageUnavailable))->toBe([]);
});

it('uses the first chosen language as the default when the template\'s is not chosen, and says so', function () {
    $form = formOf(importedTemplate());
    setOwnerLanguages(Team::query()->findOrFail($form->owner_id), ['fr-SN', 'fr']);

    $definition = resolveForm($form);
    $warnings = validateForm($form)->of(ProblemCode::DefaultLanguageUnavailable);

    expect($definition->defaultLanguage?->tag)->toBe('fr-SN')
        ->and($definition->defaultLanguageAvailable)->toBeFalse()
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0]->params)->toBe(['used' => 'fr-SN'])
        ->and($warnings[0]->isBlocking())->toBeFalse();
});
