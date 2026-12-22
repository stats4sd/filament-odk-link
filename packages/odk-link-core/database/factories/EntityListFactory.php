<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Database\Factories\Concerns\ResolvesOwners;
use Stats4sd\OdkLink\Core\Enums\EntityListDelivery;
use Stats4sd\OdkLink\Core\Models\EntityList;

/** @extends Factory<EntityList> */
class EntityListFactory extends Factory
{
    use ResolvesOwners;

    protected $model = EntityList::class;

    public function definition(): array
    {
        return [
            'owner_id' => null,
            'name' => 'entities_' . Str::lower(Str::random(10)),
            'properties' => [],
            'delivery' => EntityListDelivery::Csv,
        ];
    }

    public function shared(): static
    {
        return $this->state(['owner_id' => null, 'delivery' => EntityListDelivery::Csv]);
    }

    /** Delivered as an ODK Central entity list instead of a CSV attachment. */
    public function central(): static
    {
        return $this->state(['delivery' => EntityListDelivery::Central]);
    }
}
