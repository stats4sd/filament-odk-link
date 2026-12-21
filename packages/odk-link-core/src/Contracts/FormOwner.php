<?php

namespace Stats4sd\OdkLink\Core\Contracts;

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Models\Template;

/** @phpstan-require-extends Model */
interface FormOwner
{
    /** False once the owner must no longer change, deploy or be polled. */
    public function isActiveOwner(): bool;

    /** Whether DistributeTemplate should create a form for this owner. Privacy is checked by the core first. */
    public function receivesTemplate(Template $template): bool;

    /** The name shown in notifications and on admin screens. */
    public function ownerName(): string;
}
