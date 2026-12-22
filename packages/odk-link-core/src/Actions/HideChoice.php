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
use Stats4sd\OdkLink\Core\Models\HiddenChoice;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/**
 * Leaves one of the template's choices out of this owner's form, wherever the list is used: its questions,
 * its generated files and its translation files. No other owner's form changes, and no other list.
 *
 * The hide is of one choice, which is one name under one cascade filter: the same name under another filter
 * stays. The administrator must allow hiding on the list. A choice that is already hidden writes nothing.
 */
class HideChoice
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
        private OwnerChoices $choices,
    ) {}

    /**
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerMismatch the choice is not part of this form's template
     * @throws OwnerContentRefused `not_template_choice` or `hiding_not_allowed`
     */
    public function handle(Actor $by, Form $form, Choice $choice): void
    {
        $this->gate->authorize($by, Ability::OwnerChoicesManage, Access::Change, $form);

        $this->content->change($form, MarkFormsStale::HIDDEN_CHOICES, function (OwnerChange $change) use ($choice): void {
            $choice = $this->choices->ofTemplate($change, $choice);

            if (! $choice->choiceList->owners_may_hide) {
                throw OwnerContentRefused::because(OwnerContentRefused::HIDING_NOT_ALLOWED);
            }

            $hide = HiddenChoice::query()->firstOrCreate(['owner_id' => $change->ownerId(), 'choice_id' => $choice->getKey()]);

            if ($hide->wasRecentlyCreated) {
                $change->made();
            }
        });
    }
}
