<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Stats4sd\OdkLink\Core\Database\Factories\Concerns\ResolvesOwners;
use Stats4sd\OdkLink\Core\Models\Project;

/** @extends Factory<Project> */
class ProjectFactory extends Factory
{
    use ResolvesOwners;

    protected $model = Project::class;

    /**
     * A new owner's project, not yet created on ODK Central. There can be only one project without an owner
     * (the platform's), so the default is an owned one; use platform() for the other.
     */
    public function definition(): array
    {
        return [
            'owner_id' => $this->ownerFactory(),
            'central_project_id' => null,
            'name' => fake()->company(),
            'archived_at' => null,
        ];
    }

    /** The platform's own project: the one row with no owner. */
    public function platform(): static
    {
        return $this->state(['owner_id' => null]);
    }

    /** Created on ODK Central. */
    public function provisioned(): static
    {
        return $this->state(['central_project_id' => fake()->unique()->numberBetween(1, 2_000_000_000)]);
    }

    public function archived(): static
    {
        return $this->state(['archived_at' => now()]);
    }
}
