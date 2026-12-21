<?php

namespace Stats4sd\OdkLink\Core\Tests\Routing;

use Stats4sd\OdkLink\Core\Tests\TestCase;

/** Boots the package with the host's own `odk-link.routes` values, which are read once, when the provider boots. */
abstract class RoutingTestCase extends TestCase
{
    /** @return array<string, mixed> */
    abstract protected function routesConfig(): array;

    public function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        config()->set('odk-link.routes', $this->routesConfig());
    }
}
