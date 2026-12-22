<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Database\Factories\Concerns\ResolvesOwners;
use Stats4sd\OdkLink\Core\Models\Template;

/** @extends Factory<Template> */
class TemplateFactory extends Factory
{
    use ResolvesOwners;

    protected $model = Template::class;

    public function definition(): array
    {
        return [
            'owner_id' => null,
            'title' => fake()->sentence(3),
            'settings' => [],
            'default_language_id' => null,
            'central_form_id' => 'template_' . Str::lower((string) Str::ulid()),
            'withdrawn_at' => null,
        ];
    }

    public function shared(): static
    {
        return $this->state(['owner_id' => null]);
    }

    public function withdrawn(): static
    {
        return $this->state(['withdrawn_at' => now()]);
    }
}
