<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Database\Factories\Concerns\ResolvesOwners;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\Template;

/** @extends Factory<Module> */
class ModuleFactory extends Factory
{
    use ResolvesOwners;

    protected $model = Module::class;

    public function definition(): array
    {
        return [
            'template_id' => Template::factory(),
            'owner_id' => null,
            'key' => 'module_' . Str::lower(Str::random(10)),
            'label' => fake()->sentence(2),
            'position' => 0,
            'is_optional' => false,
            'is_replaceable' => false,
            'retired_at' => null,
        ];
    }

    public function optional(): static
    {
        return $this->state(['is_optional' => true]);
    }

    public function replaceable(): static
    {
        return $this->state(['is_replaceable' => true]);
    }

    public function retired(): static
    {
        return $this->state(['retired_at' => now()]);
    }
}
