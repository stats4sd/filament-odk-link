<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Forms\OwnerChange;
use Stats4sd\OdkLink\Core\Forms\OwnerContent;
use Stats4sd\OdkLink\Core\Forms\OwnerLists;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/**
 * Makes a choice list of the owner's own, for the questions of its own content. Its choices are added with
 * `AddOwnerChoice`.
 */
class CreateOwnerChoiceList
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
        private OwnerLists $lists,
    ) {}

    /**
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerContentRefused `list_name_invalid` or `list_name_taken`
     */
    public function handle(Actor $by, Form $form, string $listName): ChoiceList
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::Change, $form);

        // A list no question uses yet changes nothing the form is built from, so nothing is marked.
        return $this->content->change($form, MarkFormsStale::OWNER_CHOICES, fn (OwnerChange $change): ChoiceList => $this->lists->create($change, $listName));
    }
}
