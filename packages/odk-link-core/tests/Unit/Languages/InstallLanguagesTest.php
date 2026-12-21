<?php

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\InstallLanguages;
use Stats4sd\OdkLink\Core\Exceptions\HostNotConfigured;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Support\LanguageTag;

/*
 * F23, F29 / L74: languages are installed by a command, not by a seeder the host has to know about.
 */

function languageRows(): array
{
    return DB::table('odk_languages')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
}

it('ships every current ISO 639-1 code once, in order, with a name', function () {
    $languages = require __DIR__ . '/../../../resources/data/languages.php';
    $tags = array_keys($languages);
    $sorted = $tags;
    sort($sorted);

    expect($languages)->toHaveCount(183)
        ->and($tags)->toBe($sorted)
        ->and($tags)->each->toMatch('/^[a-z]{2}$/')
        ->and(array_unique($languages))->toHaveCount(183)
        ->and(array_filter($languages, fn (string $name) => trim($name) === ''))->toBe([])
        ->and($languages)->toMatchArray(['en' => 'English', 'fr' => 'French', 'sw' => 'Swahili', 'am' => 'Amharic', 'pt' => 'Portuguese', 'ny' => 'Chichewa', 'zu' => 'Zulu'])
        ->and($languages)->not->toHaveKeys(['bh', 'sh']);
});

it('installs the list and the host\'s additional tags', function () {
    config()->set('odk-link.languages.additional', ['fr-SN' => 'French (Senegal)', 'tzm' => 'Central Atlas Tamazight']);

    $this->artisan('odk-link:install-languages')
        ->expectsOutputToContain('Installed 185 languages.')
        ->assertSuccessful();

    expect(Language::query()->count())->toBe(185)
        ->and(Language::query()->where('tag', 'fr-SN')->value('name'))->toBe('French (Senegal)')
        ->and(Language::query()->where('tag', 'tzm')->value('name'))->toBe('Central Atlas Tamazight')
        ->and(Language::query()->where('tag', 'sw')->value('name'))->toBe('Swahili');
});

it('inserts nothing and changes nothing on a second run', function () {
    $this->artisan('odk-link:install-languages')->assertSuccessful();
    $before = languageRows();

    $this->travel(1)->days();
    $this->artisan('odk-link:install-languages')
        ->expectsOutputToContain('Installed 0 languages.')
        ->assertSuccessful();

    expect(languageRows())->toBe($before);
});

it('stores tags in canonical case and does not duplicate a tag that differs only by case', function () {
    Language::factory()->create(['tag' => 'EN', 'name' => 'English, entered by hand']);
    config()->set('odk-link.languages.additional', ['FR_sn' => 'French (Senegal)', 'zh-hant-tw' => 'Chinese (Traditional, Taiwan)', 'ES-419' => 'Spanish (Latin America)']);

    app(InstallLanguages::class)->handle();

    expect(Language::query()->whereIn('tag', ['fr-SN', 'zh-Hant-TW', 'es-419'])->orderBy('tag')->pluck('tag')->all())->toBe(['es-419', 'fr-SN', 'zh-Hant-TW'])
        ->and(Language::query()->where('tag', 'en')->count())->toBe(1)
        ->and(Language::query()->where('tag', 'en')->value('name'))->toBe('English, entered by hand')
        ->and(Language::query()->count())->toBe(186);
});

it('canonicalises a tag', function (string $tag, string $canonical) {
    expect(LanguageTag::canonical($tag))->toBe($canonical);
})->with([
    ['EN', 'en'],
    ['fr_sn', 'fr-SN'],
    ['PT-br', 'pt-BR'],
    ['zh-HANT', 'zh-Hant'],
    ['sr-latn-rs', 'sr-Latn-RS'],
    ['es-419', 'es-419'],
    [' sw ', 'sw'],
]);

it('refuses an additional entry that is not a language tag', function (array $additional, string $message) {
    config()->set('odk-link.languages.additional', $additional);

    expect(fn () => app(InstallLanguages::class)->handle())->toThrow(InvalidArgumentException::class, $message);
    expect(Language::query()->count())->toBe(0);
})->with([
    'a sentence' => [['French of Senegal' => 'French (Senegal)'], '[French of Senegal] is not a language tag'],
    'a list instead of a map' => [['fr-SN'], 'must map each language tag to its name'],
    'an empty name' => [['fr-SN' => ' '], 'must map each language tag to its name'],
]);

it('keeps a renamed language as it is unless names are refreshed', function () {
    app(InstallLanguages::class)->handle();
    Language::query()->where('tag', 'sw')->update(['name' => 'Kiswahili']);
    Language::factory()->create(['tag' => 'x-team', 'name' => 'Team jargon']);

    $this->artisan('odk-link:install-languages')->assertSuccessful();

    expect(Language::query()->where('tag', 'sw')->value('name'))->toBe('Kiswahili');

    $this->artisan('odk-link:install-languages', ['--refresh-names' => true])
        ->expectsOutputToContain('Installed 0 languages and renamed 1.')
        ->assertSuccessful();

    expect(Language::query()->where('tag', 'sw')->value('name'))->toBe('Swahili')
        ->and(Language::query()->where('tag', 'x-team')->value('name'))->toBe('Team jargon');
});

it('never deletes a language that is not in the source', function (array $options) {
    $custom = Language::factory()->create(['tag' => 'x-team', 'name' => 'Team jargon']);
    config()->set('odk-link.languages.additional', ['fr-SN' => 'French (Senegal)']);
    $this->artisan('odk-link:install-languages')->assertSuccessful();
    config()->set('odk-link.languages.additional', []);

    $this->artisan('odk-link:install-languages', $options)->assertSuccessful();

    expect(Language::query()->whereKey($custom->getKey())->exists())->toBeTrue()
        ->and(Language::query()->where('tag', 'fr-SN')->exists())->toBeTrue()
        ->and(Language::query()->count())->toBe(185);
})->with([
    'a plain run' => [[]],
    'a run that refreshes names' => [['--refresh-names' => true]],
]);

it('lets the host name a listed tag its own way', function () {
    config()->set('odk-link.languages.additional', ['sw' => 'Kiswahili']);

    app(InstallLanguages::class)->handle();

    expect(Language::query()->where('tag', 'sw')->value('name'))->toBe('Kiswahili')
        ->and(Language::query()->count())->toBe(183);
});

it('asserts the host configuration before installing', function () {
    config()->set('odk-link.models.user_model', null);

    expect(fn () => $this->artisan('odk-link:install-languages')->run())->toThrow(HostNotConfigured::class, 'user_model.missing');
    expect(Language::query()->count())->toBe(0);
});
