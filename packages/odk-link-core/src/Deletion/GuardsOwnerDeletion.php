<?php

namespace Stats4sd\OdkLink\Core\Deletion;

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Exceptions\DeletionRefused;

/**
 * Optional, for the host's owner model. Without it, deleting an owner that has any ODK Link row fails on a
 * foreign key; with it, the delete is refused first with the reasons (`submissions_exist`,
 * `owner_content_exists`).
 *
 * It refuses and does nothing else: it writes nothing and calls nothing remote. It also refuses a soft delete,
 * because a soft-deleted owner would keep forms that still collect data. Report an owner that should stop
 * through `isActiveOwner()` instead.
 *
 * @phpstan-require-extends Model
 *
 * @phpstan-require-implements FormOwner
 */
trait GuardsOwnerDeletion
{
    public static function bootGuardsOwnerDeletion(): void
    {
        static::deleting(function (Model & FormOwner $owner): void {
            $impact = DeletionImpact::forOwner($owner);

            if (! $impact->canDelete()) {
                throw DeletionRefused::because($impact);
            }
        });
    }

    public function deletionImpact(): DeletionImpact
    {
        return DeletionImpact::forOwner($this);
    }
}
