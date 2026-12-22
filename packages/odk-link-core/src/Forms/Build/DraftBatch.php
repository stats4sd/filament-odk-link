<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Actions\DeployDraft;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\DeployRefused;
use Stats4sd\OdkLink\Core\Exceptions\OperationAlreadyRunning;
use Stats4sd\OdkLink\Core\Exceptions\OwnerArchiving;
use Stats4sd\OdkLink\Core\Models\Form;

/**
 * Starts the deploy of many forms: one operation per form, each through the same start as `DeployDraft`, so
 * each form has its own lock, its own job and its own outcome. There is no parent operation and no lock
 * across forms. Every operation of one call carries the same `context.batch`.
 *
 * It decides nothing about who is asking beyond what each start decides for its form, and it makes no
 * request to ODK Central.
 */
class DraftBatch
{
    public function __construct(private DeployDraft $deploy) {}

    /**
     * @param  Builder<Form>  $forms  The forms to consider.
     * @param  bool  $onlyChanged  Leave out a form that has a draft and no stale mark, without resolving it.
     * @param  bool  $reportDenied  Report a form the actor may not deploy, or whose owner is inactive or being archived, in `denied`; otherwise the refusal is thrown.
     *
     * @throws AccessDenied|OwnerArchiving when a form is refused and `$reportDenied` is false
     */
    public function start(Actor $by, Builder $forms, bool $onlyChanged, bool $reportDenied): DraftBatchResult
    {
        $batch = (string) Str::uuid();
        $started = $busy = $denied = $closed = [];

        $selected = $forms
            ->when($onlyChanged, fn (Builder $query) => $query->where(
                fn (Builder $changed) => $changed->whereNotNull('stale_since')->orWhereNull('draft_build_id'),
            ))
            ->orderBy('id')
            ->get();

        foreach ($selected as $form) {
            $formId = (int) $form->getKey();

            if ($form->closed_at !== null) {
                $closed[] = $formId;

                continue;
            }

            try {
                $started[] = $this->deploy->start($by, $form, ['batch' => $batch]);
            } catch (OperationAlreadyRunning) {
                $busy[] = $formId;
            } catch (DeployRefused) {
                // Closed since it was selected.
                $closed[] = $formId;
            } catch (AccessDenied | OwnerArchiving $refusal) {
                // An inactive owner, or one being archived, is a refusal for that owner's forms alone.
                if (! $reportDenied) {
                    throw $refusal;
                }

                $denied[] = $formId;
            }
        }

        return new DraftBatchResult($batch, $started, $busy, $denied, $closed);
    }
}
