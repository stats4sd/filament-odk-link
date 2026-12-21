<?php

namespace Stats4sd\OdkLink\Core\Tests\Routing;

class DisabledRoutesTestCase extends RoutingTestCase
{
    protected function routesConfig(): array
    {
        return ['enabled' => false, 'prefix' => 'odk-link', 'middleware' => ['web', 'auth']];
    }
}
