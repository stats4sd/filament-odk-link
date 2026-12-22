<?php

namespace Stats4sd\OdkLink\Core\Actions;

use InvalidArgumentException;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Forms\OwnerChange;
use Stats4sd\OdkLink\Core\Forms\OwnerChoices;
use Stats4sd\OdkLink\Core\Forms\OwnerContent;
use Stats4sd\OdkLink\Core\Forms\OwnerTextWriter;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/**
 * Adds an owner's own choice to a list of its form: a list of the template whose administrator allows
 * additions, or a list the owner made for its own questions. The choice follows the template's choices and
 * the owner's earlier ones, in this owner's form only.
 *
 * A name the live template already uses in that list, with the same cascade filter, is refused whether or
 * not the owner hides the template's choice: the two are never merged. The same name under another filter
 * is a different choice.
 */
class AddOwnerChoice
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
        private OwnerChoices $choices,
        private OwnerTextWriter $texts,
    ) {}

    /**
     * @param  array<string, string>  $labels  Language tag => label.
     * @param  string  $filterKey  The cascade filter value the choice sits under; empty for a list with no filter.
     * @param  array<string, string>  $extra  The choice's other columns, header => value.
     *
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerMismatch the list is not part of this form's template, or is another owner's
     * @throws OwnerContentRefused `list_retired`, `adding_not_allowed`, `choice_name_invalid` or `choice_name_taken`
     * @throws InvalidArgumentException for a label in a language that is not installed
     */
    public function handle(Actor $by, Form $form, ChoiceList $list, string $name, array $labels = [], string $filterKey = '', array $extra = []): Choice
    {
        $this->gate->authorize($by, Ability::OwnerChoicesManage, Access::Change, $form);

        $languageIds = Language::query()->whereIn('tag', array_keys($labels))->pluck('id', 'tag');

        if ($languageIds->count() !== count($labels)) {
            throw new InvalidArgumentException('Every label must be in an installed language.');
        }

        return $this->content->change($form, MarkFormsStale::OWNER_CHOICES, function (OwnerChange $change) use ($list, $name, $labels, $filterKey, $extra, $languageIds): Choice {
            $list = $change->list($list);

            if ($list->retired_at !== null) {
                throw OwnerContentRefused::because(OwnerContentRefused::LIST_RETIRED);
            }

            if ($list->owner_id === null && ! $list->owners_may_add) {
                throw OwnerContentRefused::because(OwnerContentRefused::ADDING_NOT_ALLOWED);
            }

            $this->choices->assertNameFree($change, $list, $name, $filterKey);

            $choice = Choice::query()->create([
                'choice_list_id' => $list->getKey(),
                'owner_id' => $change->ownerId(),
                'name' => $name,
                'filter_key' => $filterKey,
                'position' => (int) Choice::query()->where('choice_list_id', $list->getKey())->where('owner_id', $change->ownerId())->max('position') + 1,
                'extra' => OwnerChoices::extra($extra),
            ]);

            foreach ($labels as $tag => $label) {
                $this->texts->set($change, $choice, TextField::Label, (int) $languageIds[$tag], $label);
            }

            $change->made();

            return $choice;
        });
    }
}
