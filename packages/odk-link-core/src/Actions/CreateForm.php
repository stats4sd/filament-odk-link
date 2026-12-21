<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Exceptions\TemplateNotAvailable;
use Stats4sd\OdkLink\Core\Imports\Template\FormCreator;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Template;

/**
 * Gives one owner its form of a template: the form and a selection of every current template module, in
 * template order, optional modules left out. An owner has one form per template, so asking again returns it
 * unchanged.
 *
 * Privacy comes first: a private template is only ever for its own owner, and the gate refuses another owner
 * before the host's authoriser is asked anything. The ability is `forms.deploy` at the owner's scope, as for
 * `DeleteForm`: a form is the owner's form structure.
 *
 * Local only. Nothing is deployed, no operation is started and nothing is sent to ODK Central.
 */
class CreateForm
{
    public function __construct(
        private AccessGate $gate,
        private FormCreator $creator,
    ) {}

    /**
     * @throws AccessDenied
     * @throws OwnerMismatch the template is private to another owner
     * @throws OwnerInactive
     * @throws TemplateNotAvailable withdrawn, never imported, or the owner does not receive it
     */
    public function handle(Actor $by, Template $template, Model & FormOwner $owner): Form
    {
        $this->gate->authorize($by, Ability::FormsDeploy, Access::Change, $template, $owner);

        return $this->creator->create($template, $owner);
    }
}
