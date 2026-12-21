<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\TemplateNotAvailable;
use Stats4sd\OdkLink\Core\Imports\Template\FormCreator;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;

/**
 * Gives every eligible owner its form of a template.
 *
 * Privacy comes first: a private template has one candidate, its own owner, and no other owner is even asked
 * whether it receives the template. A shared template's candidates are every row of the configured owner
 * model. An owner that is inactive, that does not receive the template or that already has its form is
 * counted and passed over; it never stops the others.
 *
 * Each form is made in a transaction of its own, so a failure part of the way keeps the forms already made
 * and running it again finishes the rest. It is authorised once, on the template (`templates.publish`, read
 * as "make a template available to owners"): an administrator distributing a template does not need a grant
 * on every owner. The rules about each owner are still applied, by `FormCreator`.
 *
 * Local only. Nothing is deployed, no operation is started and nothing is sent to ODK Central.
 */
class DistributeTemplate
{
    private const int CHUNK = 500;

    public function __construct(
        private AccessGate $gate,
        private FormCreator $creator,
        private ConfiguredModels $models,
    ) {}

    /**
     * @throws AccessDenied|OwnerInactive
     * @throws TemplateNotAvailable withdrawn or never imported; no owner is looked at
     */
    public function handle(Actor $by, Template $template): DistributionResult
    {
        $this->gate->authorize($by, Ability::TemplatesPublish, Access::Change, $template);

        $template->refresh();

        if ($template->withdrawn_at !== null) {
            throw TemplateNotAvailable::because(TemplateNotAvailable::WITHDRAWN);
        }

        if ($template->current_revision_id === null) {
            throw TemplateNotAvailable::because(TemplateNotAvailable::NOT_IMPORTED);
        }

        $created = [];
        $counts = ['existing' => 0, 'notEligible' => 0, 'inactive' => 0];

        $distribute = function (Collection $owners) use ($template, &$created, &$counts): void {
            // One query for the whole chunk, so an owner that is passed over costs none of its own.
            $haveForm = $template->forms()->whereIn('owner_id', $owners->modelKeys())->pluck('owner_id')->flip();

            foreach ($owners as $owner) {
                $outcome = $this->distributeTo($template, $owner, $haveForm->has($owner->getKey()));

                if (is_int($outcome)) {
                    $created[] = $outcome;
                } else {
                    $counts[$outcome]++;
                }
            }
        };

        $owners = $this->models->formOwnerClass()::query();

        if ($template->owner_id === null) {
            $owners->chunkById(self::CHUNK, $distribute);

            return new DistributionResult($created, ...$counts);
        }

        // Privacy first: the one candidate is the template's own owner.
        $owner = $owners->whereKey($template->owner_id)->get();

        if ($owner->isEmpty()) {
            // The host removed the owner after the gate found it: there is nobody to give the form to.
            return new DistributionResult(inactive: 1);
        }

        $distribute($owner);

        return new DistributionResult($created, ...$counts);
    }

    /**
     * @return int|'existing'|'notEligible'|'inactive' The id of the form made, or why none was.
     *
     * @throws TemplateNotAvailable when the template was withdrawn while this ran
     */
    private function distributeTo(Template $template, Model & FormOwner $owner, bool $hasForm): int | string
    {
        if (! $owner->isActiveOwner()) {
            return 'inactive';
        }

        if (! $owner->receivesTemplate($template)) {
            return 'notEligible';
        }

        if ($hasForm) {
            return 'existing';
        }

        try {
            $form = $this->creator->create($template, $owner);
        } catch (OwnerInactive) {
            return 'inactive';
        } catch (TemplateNotAvailable $refusal) {
            if ($refusal->reason() !== TemplateNotAvailable::NOT_ELIGIBLE) {
                throw $refusal;
            }

            return 'notEligible';
        }

        // Another request made the form first: it is that owner's form, and it was not made here.
        return $form->wasRecentlyCreated ? (int) $form->getKey() : 'existing';
    }
}
