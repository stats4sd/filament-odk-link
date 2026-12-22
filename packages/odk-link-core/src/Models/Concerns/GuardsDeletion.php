<?php

namespace Stats4sd\OdkLink\Core\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Deletion\ReportsDeletionImpact;
use Stats4sd\OdkLink\Core\Exceptions\DeletionRefused;

/**
 * Refuses a delete while the model's deletion impact has a blocker. A pure refusal: it writes nothing and
 * calls nothing remote, so it is not orchestration. It makes a stock delete (a Filament action, a relation
 * manager, `$model->delete()` in a host) answer with a reason instead of removing content or hitting a
 * foreign key. The delete actions do the removing.
 *
 * On a model with files, use this trait before InteractsWithMedia. The media library deletes a model's files
 * in its own `deleting` hook, and hooks run in the order the traits are used: the refusal must come first.
 *
 * @phpstan-require-implements ReportsDeletionImpact
 */
trait GuardsDeletion
{
    public static function bootGuardsDeletion(): void
    {
        static::deleting(function (Model & ReportsDeletionImpact $model): void {
            $impact = $model->deletionImpact();

            if (! $impact->canDelete()) {
                throw DeletionRefused::because($impact);
            }
        });
    }
}
