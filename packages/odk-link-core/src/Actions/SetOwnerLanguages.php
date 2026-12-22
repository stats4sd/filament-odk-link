<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\OwnerLanguage;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/**
 * Chooses the languages an owner's forms are built in, in the owner's order. The first one a template has
 * as its default stays that form's default; the order decides the rest.
 *
 * An empty list returns the owner to each template's own languages. A language the template has no text in
 * needs the owner's text: what is missing is reported when a form is validated, never borrowed from another
 * language.
 *
 * The same languages in the same order write nothing. A change marks every form of the owner as possibly
 * out of date, and no other owner's.
 */
class SetOwnerLanguages
{
    public function __construct(
        private AccessGate $gate,
        private MarkFormsStale $stale,
    ) {}

    /**
     * @param  list<int>  $languageIds  Installed languages, in order, each once.
     *
     * @throws AccessDenied|OwnerInactive
     * @throws InvalidArgumentException for a language that is not installed or is named twice
     */
    public function handle(Actor $by, Model & FormOwner $owner, array $languageIds): void
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::Change, owner: $owner);

        $languageIds = array_map(intval(...), array_values($languageIds));

        if (count(array_unique($languageIds)) !== count($languageIds)) {
            throw new InvalidArgumentException('A language may be chosen only once.');
        }

        if (Language::query()->whereKey($languageIds)->count() !== count($languageIds)) {
            throw new InvalidArgumentException('Every chosen language must be an installed language.');
        }

        $ownerId = (int) $owner->getKey();

        (new OwnerLanguage)->getConnection()->transaction(function () use ($ownerId, $languageIds): void {
            $current = OwnerLanguage::query()
                ->where('owner_id', $ownerId)
                ->orderBy('position')
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('language_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            if ($current === $languageIds) {
                return;
            }

            OwnerLanguage::query()->where('owner_id', $ownerId)->delete();

            foreach ($languageIds as $index => $languageId) {
                OwnerLanguage::query()->create(['owner_id' => $ownerId, 'language_id' => $languageId, 'position' => $index + 1]);
            }

            $this->stale->forOwner($ownerId, MarkFormsStale::OWNER_LANGUAGES);
        });
    }
}
