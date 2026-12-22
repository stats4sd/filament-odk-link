<?php

namespace Stats4sd\OdkLink\Core\Database\Factories\Concerns;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;

/** Owner handling shared by the factories of tables with an `owner_id` column. */
trait ResolvesOwners
{
    public function ownedBy(Model | int $owner): static
    {
        return $this->state(['owner_id' => $owner instanceof Model ? $owner->getKey() : $owner]);
    }

    /**
     * A factory for the host's configured owner model, for tables where an owner is required.
     *
     * @return Factory<Model>
     */
    protected function ownerFactory(): Factory
    {
        $ownerClass = app(ConfiguredModels::class)->formOwnerClass();

        if (! method_exists($ownerClass, 'factory')) {
            throw new LogicException("{$ownerClass} has no factory. Pass an owner with ownedBy(), or add HasFactory to the owner model.");
        }

        return $ownerClass::factory();
    }
}
