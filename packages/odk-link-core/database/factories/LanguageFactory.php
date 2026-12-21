<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Stats4sd\OdkLink\Core\Models\Language;

/** @extends Factory<Language> */
class LanguageFactory extends Factory
{
    protected $model = Language::class;

    public function definition(): array
    {
        return [
            'tag' => fake()->unique()->lexify('x-????????'),
            'name' => fake()->unique()->words(2, true),
        ];
    }

    public function tag(string $tag): static
    {
        return $this->state(['tag' => $tag]);
    }
}
