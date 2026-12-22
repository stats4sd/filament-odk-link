<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Stats4sd\OdkLink\Core\Enums\AppUserScope;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\Project;

/** @extends Factory<AppUser> */
class AppUserFactory extends Factory
{
    protected $model = AppUser::class;

    /** An enumerator's credential. A project has at most one live shared one, so that is a state. */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'display_name' => fake()->name(),
            'scope' => AppUserScope::Enumerator,
            'central_id' => null,
            'token' => null,
            'revoked_at' => null,
        ];
    }

    /** The owner's shared credential. */
    public function shared(): static
    {
        return $this->state(['scope' => AppUserScope::Owner]);
    }

    public function enumerator(): static
    {
        return $this->state(['scope' => AppUserScope::Enumerator]);
    }

    public function revoked(): static
    {
        return $this->state(['revoked_at' => now()]);
    }
}
