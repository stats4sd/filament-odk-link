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
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/**
 * Removes a choice the owner added, with its labels. The form is marked as possibly out of date, as it is
 * when a choice is added. Answers already collected with the choice keep its name: nothing collected is
 * touched.
 */
class DeleteOwnerChoice
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
        private OwnerChoices $choices,
    ) {}

    /**
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerMismatch the choice is not part of this form's template, or is another owner's
     * @throws OwnerContentRefused `not_owner_choice`
     */
    public function handle(Actor $by, Form $form, Choice $choice): void
    {
        $this->gate->authorize($by, Ability::OwnerChoicesManage, Access::Change, $form);

        $this->content->change($form, MarkFormsStale::OWNER_CHOICES, function (OwnerChange $change) use ($choice): void {
            $choice = $this->choices->own($change, $choice);

            // No foreign key covers the polymorphic text, so it goes first and by name.
            Text::query()
                ->where('item_type', MorphAliases::aliasFor(Choice::class))
                ->where('item_id', $choice->getKey())
                ->delete();

            $choice->delete();
            $change->made();
        });
    }
}
