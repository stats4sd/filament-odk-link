<?php

namespace Stats4sd\OdkLink\Core\Tests\Routing;

/** A host that removed the `auth` middleware from the package routes. */
class OpenRoutesTestCase extends RoutingTestCase
{
    protected function routesConfig(): array
    {
        return ['enabled' => true, 'prefix' => 'odk-link', 'middleware' => ['web']];
    }
}
