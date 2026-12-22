<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Forms\FormResolver;
use Stats4sd\OdkLink\Core\Forms\FormValidation;
use Stats4sd\OdkLink\Core\Forms\FormValidator;
use Stats4sd\OdkLink\Core\Models\Form;

/**
 * Resolves one owner's form and returns every local problem with it, all at once: what would stop a build
 * (`blocking()`) and what a person should look at (`warnings()`). Nothing is written and nothing is sent to
 * ODK Central.
 */
class ValidateFormDefinition
{
    public function __construct(
        private AccessGate $gate,
        private FormResolver $resolver,
        private FormValidator $validator,
    ) {}

    /** @throws AccessDenied */
    public function handle(Actor $by, Form $form): FormValidation
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::View, $form);

        return $this->validator->validate($this->resolver->resolve($form));
    }
}
