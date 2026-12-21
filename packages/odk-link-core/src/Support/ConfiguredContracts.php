<?php

namespace Stats4sd\OdkLink\Core\Support;

use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Stats4sd\OdkLink\Core\Host\HostConfiguration;

class ConfiguredContracts
{
    /**
     * The host's implementation named in `odk-link.contracts.{name}`, or the default when the key is null.
     *
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @param  class-string<T>  $default
     * @return T
     */
    public function resolve(Container $container, string $name, string $contract, string $default): object
    {
        $problem = HostConfiguration::contractProblem($name);

        if ($problem !== null) {
            throw new InvalidArgumentException($problem->message);
        }

        return $container->make(config("odk-link.contracts.{$name}") ?? $default);
    }
}
