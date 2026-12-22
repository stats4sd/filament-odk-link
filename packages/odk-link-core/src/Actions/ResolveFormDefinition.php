<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Forms\Definition\FormDefinition;
use Stats4sd\OdkLink\Core\Forms\FormResolver;
use Stats4sd\OdkLink\Core\Models\Form;

/**
 * Reads one owner's form as it would be built now: its modules in order, the content that stands for each, its
 * choices, its text in each of its languages, its attachments and where its answers go. Nothing is written.
 *
 * `forms.manage` with view access at the owner's scope: an administrator the host lets look at a team's
 * form reads it here, and still cannot change it. An inactive owner's form can still be read.
 */
class ResolveFormDefinition
{
    public function __construct(
        private AccessGate $gate,
        private FormResolver $resolver,
    ) {}

    /** @throws AccessDenied */
    public function handle(Actor $by, Form $form): FormDefinition
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::View, $form);

        return $this->resolver->resolve($form);
    }
}
