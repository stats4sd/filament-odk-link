<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Forms\OwnerChange;
use Stats4sd\OdkLink\Core\Forms\OwnerContent;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\HiddenChoice;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/**
 * Puts a template choice the owner hid back into its form. Always allowed, also after the administrator
 * stops owners hiding on the list and for a choice that has since left the template. A choice that is not
 * hidden writes nothing.
 */
class UnhideChoice
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
    ) {}

    /**
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerMismatch the choice is not part of this form's template
     */
    public function handle(Actor $by, Form $form, Choice $choice): void
    {
        $this->gate->authorize($by, Ability::OwnerChoicesManage, Access::Change, $form);

        $this->content->change($form, MarkFormsStale::HIDDEN_CHOICES, function (OwnerChange $change) use ($choice): void {
            $choice = $change->choice($choice);

            $removed = HiddenChoice::query()->where('owner_id', $change->ownerId())->where('choice_id', $choice->getKey())->delete();

            if ($removed > 0) {
                $change->made();
            }
        });
    }
}
