<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Database\Factories\Concerns\ResolvesOwners;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;

/** @extends Factory<Choice> */
class ChoiceFactory extends Factory
{
    use ResolvesOwners;

    protected $model = Choice::class;

    public function definition(): array
    {
        return [
            'choice_list_id' => ChoiceList::factory(),
            'owner_id' => null,
            'name' => 'choice_' . Str::lower(Str::random(10)),
            'filter_key' => '',
            'position' => 0,
            'extra' => [],
            'retired_at' => null,
        ];
    }

    public function filtered(string $key): static
    {
        return $this->state(['filter_key' => $key]);
    }

    public function retired(): static
    {
        return $this->state(['retired_at' => now()]);
    }
}
