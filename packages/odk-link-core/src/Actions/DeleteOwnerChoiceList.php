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
use Stats4sd\OdkLink\Core\Forms\OwnerContent;
use Stats4sd\OdkLink\Core\Forms\OwnerLists;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/** Removes a choice list of the owner's own, with its choices and their labels, once no question uses it. */
class DeleteOwnerChoiceList
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
        private OwnerLists $lists,
    ) {}

    /**
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerMismatch the list is not part of this form's template, or is another owner's
     * @throws OwnerContentRefused `not_owner_list` or `list_in_use`
     */
    public function handle(Actor $by, Form $form, ChoiceList $list): void
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::Change, $form);

        $this->content->change($form, MarkFormsStale::OWNER_CHOICES, function (OwnerChange $change) use ($list): void {
            $this->lists->delete($change, $list);
        });
    }
}
