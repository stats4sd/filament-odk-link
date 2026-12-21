<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Database\Factories\Concerns\ResolvesOwners;
use Stats4sd\OdkLink\Core\Models\DataTable;

/** @extends Factory<DataTable> */
class DataTableFactory extends Factory
{
    use ResolvesOwners;

    protected $model = DataTable::class;

    public function definition(): array
    {
        return [
            'owner_id' => null,
            'name' => 'table_' . Str::lower(Str::random(10)),
            'label' => fake()->sentence(2),
            'key_variable' => null,
        ];
    }

    public function shared(): static
    {
        return $this->state(['owner_id' => null]);
    }
}
