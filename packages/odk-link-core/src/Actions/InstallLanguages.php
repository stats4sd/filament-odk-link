<?php

namespace Stats4sd\OdkLink\Core\Actions;

use InvalidArgumentException;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Support\LanguageTag;

/**
 * Installs the reference languages: the committed ISO 639-1 list plus the host's `languages.additional`.
 *
 * Running it again inserts nothing and changes nothing. It never deletes a language.
 */
class InstallLanguages
{
    /**
     * @return array{installed: int, renamed: int}
     */
    public function handle(bool $refreshNames = false): array
    {
        $languages = $this->source();
        $existing = Language::query()->pluck('name', 'tag')->mapWithKeys(fn (string $name, string $tag) => [strtolower($tag) => $name]);
        $now = now();

        $missing = collect($languages)
            ->reject(fn (string $name, string $tag) => $existing->has(strtolower($tag)))
            ->map(fn (string $name, string $tag) => ['tag' => $tag, 'name' => $name, 'created_at' => $now, 'updated_at' => $now])
            ->values();

        $installed = $missing->isEmpty() ? 0 : Language::query()->insertOrIgnore($missing->all());
        $renamed = 0;

        if ($refreshNames) {
            foreach ($languages as $tag => $name) {
                $currentName = $existing->get(strtolower($tag));

                if ($currentName !== null && $currentName !== $name) {
                    $renamed += Language::query()->where('tag', $tag)->update(['name' => $name, 'updated_at' => $now]);
                }
            }
        }

        return ['installed' => $installed, 'renamed' => $renamed];
    }

    /**
     * Canonical tag to English name. A host's additional entry wins over the committed name of the same tag.
     *
     * @return array<string, string>
     */
    public function source(): array
    {
        $additional = config('odk-link.languages.additional', []);

        if (! is_array($additional)) {
            throw new InvalidArgumentException('odk-link.languages.additional must be an array of language tag to name.');
        }

        $languages = [];

        foreach ([require __DIR__ . '/../../resources/data/languages.php', $additional] as $source) {
            foreach ($source as $tag => $name) {
                if (! is_string($tag) || ! is_string($name) || trim($name) === '') {
                    throw new InvalidArgumentException('odk-link.languages.additional must map each language tag to its name, for example \'fr-SN\' => \'French (Senegal)\'.');
                }

                $languages[LanguageTag::canonical($tag)] = trim($name);
            }
        }

        return $languages;
    }
}
