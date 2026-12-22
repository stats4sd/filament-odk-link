<?php

namespace Stats4sd\OdkLink\Core\Contracts;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

interface AdministratorResolver
{
    /**
     * The platform administrators who are told about failures that have no initiating user.
     *
     * @return Collection<int, Model&PlatformUser>
     */
    public function administrators(): Collection;
}
