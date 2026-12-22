<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Forms\OwnerChange;
use Stats4sd\OdkLink\Core\Forms\OwnerChoices;
use Stats4sd\OdkLink\Core\Forms\OwnerContent;
use Stats4sd\OdkLink\Core\Imports\Template\Canonical;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/**
 * Changes the name, cascade filter and other columns of a choice the owner added. Its labels are changed
 * with `SetOwnerText`.
 *
 * Keeping the name always succeeds. A new name is held to the rule of `AddOwnerChoice`. It stays allowed
 * after an administrator stops owners adding to the list: what the owner already has is still the owner's.
 * The values it already has write nothing and mark nothing.
 */
class UpdateOwnerChoice
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
        private OwnerChoices $choices,
    ) {}

    /**
     * @param  ?array<string, string>  $extra  Header => value. Null keeps the columns it has.
     *
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerMismatch the choice is not part of this form's template, or is another owner's
     * @throws OwnerContentRefused `not_owner_choice`, `choice_name_invalid` or `choice_name_taken`
     */
    public function handle(Actor $by, Form $form, Choice $choice, string $name, ?string $filterKey = null, ?array $extra = null): Choice
    {
        $this->gate->authorize($by, Ability::OwnerChoicesManage, Access::Change, $form);

        return $this->content->change($form, MarkFormsStale::OWNER_CHOICES, function (OwnerChange $change) use ($choice, $name, $filterKey, $extra): Choice {
            $choice = $this->choices->own($change, $choice);
            $filterKey ??= (string) $choice->filter_key;

            $this->choices->assertNameFree($change, $choice->choiceList, $name, $filterKey, except: $choice);

            $choice->fill(['name' => $name, 'filter_key' => $filterKey]);

            // MySQL reorders the keys of a stored JSON object, so the cast's own comparison would see a change.
            if ($extra !== null && ! Canonical::same($choice->extra, OwnerChoices::extra($extra))) {
                $choice->extra = OwnerChoices::extra($extra);
            }

            if ($choice->isDirty()) {
                $choice->save();
                $change->made();
            }

            return $choice;
        });
    }
}
