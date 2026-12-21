<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Support\TemplateLock;

/**
 * Stops a template being given to more owners. From then `CreateForm` and `DistributeTemplate` refuse it.
 *
 * The forms that exist keep working: they are still brought in line and marked by an import, and can still
 * be built. The template can still be imported. Withdrawing twice changes nothing; nothing reverses it yet.
 *
 * The ability is `templates.publish`, read as "decide which owners a template is available to".
 */
class WithdrawTemplate
{
    public function __construct(
        private AccessGate $gate,
        private TemplateLock $lock,
    ) {}

    /** @throws AccessDenied|OwnerInactive */
    public function handle(Actor $by, Template $template): Template
    {
        $this->gate->authorize($by, Ability::TemplatesPublish, Access::Change, $template);

        return $template->getConnection()->transaction(function () use ($template): Template {
            // A form being created holds the shared lock: it finishes first, or sees the withdrawal.
            $this->lock->exclusive($template);
            $template->refresh();

            if ($template->withdrawn_at === null) {
                $template->update(['withdrawn_at' => now()]);
            }

            return $template;
        });
    }
}
