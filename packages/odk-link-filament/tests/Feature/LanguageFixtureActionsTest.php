<?php

/**
 * U25: the harness proof that a Filament form submit and a page action execute against the package schema on
 * MySQL. It ran against DatasetResource until C2a removed it; until the runtime UI is rebuilt it runs against
 * the test-only LanguageResource fixture.
 */

use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Filament\Tests\Fixtures\Languages\LanguageResource;
use Stats4sd\OdkLink\Filament\Tests\Fixtures\Languages\Pages\CreateLanguage;
use Stats4sd\OdkLink\Filament\Tests\Fixtures\Languages\Pages\EditLanguage;
use Stats4sd\OdkLink\Filament\Tests\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertModelMissing;

beforeEach(function () {
    Filament::setCurrentPanel('odk');

    actingAs(User::create([
        'name' => 'Platform Admin',
        'email' => 'admin@example.test',
        'password' => 'not-a-real-password',
    ]));
});

it('creates a language when the create form is submitted', function () {
    Livewire::test(CreateLanguage::class)
        ->fillForm([
            'tag' => 'fr-SN',
            'name' => 'French (Senegal)',
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect(LanguageResource::getUrl('index'));

    assertDatabaseHas(Language::class, [
        'tag' => 'fr-SN',
        'name' => 'French (Senegal)',
    ]);
});

it('rejects a language with no tag and stores nothing', function () {
    Livewire::test(CreateLanguage::class)
        ->fillForm([
            'tag' => null,
            'name' => 'French (Senegal)',
        ])
        ->call('create')
        ->assertHasFormErrors(['tag' => 'required'])
        ->assertNoRedirect();

    expect(Language::query()->count())->toBe(0);
});

it('rejects a language whose tag is already taken and stores nothing', function () {
    Language::factory()->tag('fr-SN')->create();

    Livewire::test(CreateLanguage::class)
        ->fillForm([
            'tag' => 'fr-SN',
            'name' => 'A second French (Senegal)',
        ])
        ->call('create')
        ->assertHasFormErrors(['tag' => 'unique'])
        ->assertNoRedirect();

    expect(Language::query()->pluck('name')->all())->not->toContain('A second French (Senegal)')
        ->and(Language::query()->count())->toBe(1);
});

it('deletes the language when the delete action on the edit page is confirmed', function () {
    $language = Language::factory()->tag('sw')->create();

    Livewire::test(EditLanguage::class, ['record' => $language->getKey()])
        ->callAction(DeleteAction::class)
        ->assertHasNoActionErrors()
        ->assertRedirect(LanguageResource::getUrl('index'));

    assertModelMissing($language);
});
