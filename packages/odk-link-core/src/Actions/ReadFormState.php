<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Forms\FormState;
use Stats4sd\OdkLink\Core\Models\Form;

/**
 * Reads where one form stands: its draft, what is live, what is running and what last failed. It reads the
 * platform's own records only, never ODK Central, and writes nothing.
 *
 * `forms.manage` with view access at the owner's scope. An inactive owner's form can still be read.
 */
class ReadFormState
{
    public function __construct(private AccessGate $gate) {}

    /** @throws AccessDenied */
    public function handle(Actor $by, Form $form): FormState
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::View, $form);

        return FormState::of($form);
    }
}
