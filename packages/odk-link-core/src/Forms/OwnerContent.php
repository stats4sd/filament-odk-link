<?php

namespace Stats4sd\OdkLink\Core\Forms;

use Closure;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\TemplateLock;

/**
 * The one transaction every change to an owner's content under a template runs in.
 *
 * It takes the template's shared lock first, so an import (which holds it exclusively while it sweeps)
 * and the change cannot interleave: without it an owner's text written during a sweep could be left
 * pointing at a removed row. It then locks the form row, so two changes to one form run one after the
 * other and a position or a name checked here is still true when it is written.
 *
 * A change that wrote something marks this form as possibly out of date, and no other: an owner has one
 * form per template, and everything under a template belongs to that template alone. A change that wrote
 * nothing marks nothing.
 *
 * It authorises nothing. The action calls the gate with the form before it comes here.
 */
class OwnerContent
{
    public function __construct(
        private TemplateLock $lock,
        private MarkFormsStale $stale,
    ) {}

    /**
     * @template T
     *
     * @param  string  $reason  A `MarkFormsStale` reason.
     * @param  Closure(OwnerChange): T  $work
     * @return T
     */
    public function change(Form $form, string $reason, Closure $work): mixed
    {
        return $form->getConnection()->transaction(function () use ($form, $reason, $work): mixed {
            $template = $form->template()->firstOrFail();

            $this->lock->shared($template);

            $locked = Form::query()->whereKey($form->getKey())->lockForUpdate()->firstOrFail();
            $change = new OwnerChange($locked, $template);

            $result = $work($change);

            if ($change->wasMade()) {
                $this->stale->forForms([(int) $locked->getKey()], $reason);
            }

            return $result;
        });
    }
}
