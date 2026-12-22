<?php

namespace Stats4sd\OdkLink\Core\Tests\Routing;

class CustomRoutesTestCase extends RoutingTestCase
{
    protected function routesConfig(): array
    {
        return ['enabled' => true, 'prefix' => 'surveys/files-api', 'middleware' => ['web', 'auth', 'throttle:30,1']];
    }
}
