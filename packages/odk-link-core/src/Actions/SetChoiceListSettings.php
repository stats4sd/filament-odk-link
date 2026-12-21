<?php

namespace Stats4sd\OdkLink\Core\Actions;

use InvalidArgumentException;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Support\TemplateLock;

/**
 * Sets what owners may do with a template's choice list: add choices of their own, and hide the template's.
 * The two are independent, both start off, and no import sets or resets either.
 *
 * It decides what an owner may do from now on. It changes no owner's content and no form: choices an owner
 * already added and hides it already made stay as they are.
 */
class SetChoiceListSettings
{
    public function __construct(
        private AccessGate $gate,
        private TemplateLock $lock,
    ) {}

    /**
     * @throws AccessDenied|OwnerInactive
     * @throws InvalidArgumentException for an owner's own list: the permissions are about a template's list
     */
    public function handle(Actor $by, ChoiceList $list, bool $ownersMayAdd, bool $ownersMayHide): ChoiceList
    {
        $this->gate->authorize($by, Ability::ChoiceListsManage, Access::Change, $list);

        if ($list->owner_id !== null) {
            throw new InvalidArgumentException('Only a choice list of the template has permissions for owners; this list belongs to an owner.');
        }

        return $list->getConnection()->transaction(function () use ($list, $ownersMayAdd, $ownersMayHide): ChoiceList {
            $this->lock->exclusive($list->template()->firstOrFail());
            $list->refresh();

            // Unchanged values write nothing.
            $list->update(['owners_may_add' => $ownersMayAdd, 'owners_may_hide' => $ownersMayHide]);

            return $list;
        });
    }
}
