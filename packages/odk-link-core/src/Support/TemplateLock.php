<?php

namespace Stats4sd\OdkLink\Core\Support;

use LogicException;
use Stats4sd\OdkLink\Core\Models\Template;

/**
 * The row lock that serialises everything written under one template.
 *
 * An import, a template deletion and every change to a template's own settings take it exclusively. Every
 * action that writes owner content under a template (C4) must take it shared, first, inside its transaction:
 * without it an owner's text written while an import sweeps could be left pointing at a removed row.
 *
 * Both are locking reads of the template row, so they hold until the surrounding transaction ends and are
 * worthless outside one.
 */
class TemplateLock
{
    /** @throws LogicException outside a transaction, or when the template is gone */
    public function exclusive(Template $template): void
    {
        $this->lock($template, exclusive: true);
    }

    /** @throws LogicException outside a transaction, or when the template is gone */
    public function shared(Template $template): void
    {
        $this->lock($template, exclusive: false);
    }

    private function lock(Template $template, bool $exclusive): void
    {
        $connection = $template->getConnection();

        if ($connection->transactionLevel() === 0) {
            throw new LogicException('A template lock is only held inside a database transaction.');
        }

        $query = $connection->table('odk_templates')->where('id', $template->getKey());
        $locked = ($exclusive ? $query->lockForUpdate() : $query->sharedLock())->value('id');

        if ($locked === null) {
            throw new LogicException('The template to lock no longer exists.');
        }
    }
}
