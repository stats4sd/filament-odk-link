<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Database\Factories\Concerns\ResolvesOwners;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\Variable;

/** @extends Factory<Variable> */
class VariableFactory extends Factory
{
    use ResolvesOwners;

    protected $model = Variable::class;

    public function definition(): array
    {
        return [
            'data_table_id' => DataTable::factory(),
            'owner_id' => null,
            'name' => 'variable_' . Str::lower(Str::random(10)),
            'label' => fake()->sentence(3),
            'type' => 'text',
            'position' => 0,
            'choice_list_id' => null,
            'retired_at' => null,
        ];
    }

    public function select(ChoiceList $list): static
    {
        return $this->state([
            'type' => 'select_one',
            'choice_list_id' => $list->getKey(),
        ]);
    }

    public function retired(): static
    {
        return $this->state(['retired_at' => now()]);
    }
}
