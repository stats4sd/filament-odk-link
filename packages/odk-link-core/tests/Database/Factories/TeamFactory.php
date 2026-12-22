<?php

namespace Stats4sd\OdkLink\Core\Tests\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

class TeamFactory extends Factory
{
    protected $model = Team::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->unique()->company(),
        ];
    }

    /** An owner the host no longer counts as active: viewable, no longer changeable. */
    public function inactive(): static
    {
        return $this->state(['archived_at' => now()]);
    }
}
