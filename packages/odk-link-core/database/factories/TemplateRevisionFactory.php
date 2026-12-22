<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;

/** @extends Factory<TemplateRevision> */
class TemplateRevisionFactory extends Factory
{
    protected $model = TemplateRevision::class;

    public function definition(): array
    {
        return [
            'template_id' => Template::factory(),
            'number' => fn (array $attributes): int => (int) TemplateRevision::query()->where('template_id', $attributes['template_id'])->max('number') + 1,
            'checksum' => hash('sha256', fake()->unique()->uuid()),
            'original_filename' => fake()->slug(2) . '.xlsx',
            'created_by' => null,
            'imported_at' => null,
        ];
    }

    public function imported(): static
    {
        return $this->state(['imported_at' => now()]);
    }

    /** The import did not succeed: the revision is history only. */
    public function failed(): static
    {
        return $this->state(['imported_at' => null]);
    }
}
