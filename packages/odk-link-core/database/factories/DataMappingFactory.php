<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Stats4sd\OdkLink\Core\Database\Factories\Concerns\ResolvesOwners;
use Stats4sd\OdkLink\Core\Models\DataMapping;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\Template;

/** @extends Factory<DataMapping> */
class DataMappingFactory extends Factory
{
    use ResolvesOwners;

    protected $model = DataMapping::class;

    /** The root mapping of a new template. */
    public function definition(): array
    {
        return [
            'template_id' => Template::factory(),
            'owner_id' => null,
            'path' => '',
            'data_table_id' => DataTable::factory(),
            'is_override' => false,
        ];
    }

    public function root(): static
    {
        return $this->state(['path' => '']);
    }

    public function repeat(string $path): static
    {
        return $this->state(['path' => $path]);
    }

    /** Set by hand; an import leaves it alone. */
    public function override(): static
    {
        return $this->state(['is_override' => true]);
    }
}
