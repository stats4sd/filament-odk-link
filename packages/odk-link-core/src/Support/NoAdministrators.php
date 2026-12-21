<?php

namespace Stats4sd\OdkLink\Core\Support;

use Illuminate\Support\Collection;
use Stats4sd\OdkLink\Core\Contracts\AdministratorResolver;

class NoAdministrators implements AdministratorResolver
{
    public function administrators(): Collection
    {
        return collect();
    }
}
