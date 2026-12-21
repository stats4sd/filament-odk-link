<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Enums\BuildStep;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;

/** @extends Factory<FormBuild> */
class FormBuildFactory extends Factory
{
    protected $model = FormBuild::class;

    /** The next build of a form, from an imported revision of the form's own template. */
    public function definition(): array
    {
        return [
            'form_id' => Form::factory(),
            'number' => fn (array $attributes): int => (int) FormBuild::query()->where('form_id', $attributes['form_id'])->max('number') + 1,
            'central_version' => 'v_' . Str::lower((string) Str::ulid()),
            'template_revision_id' => fn (array $attributes) => TemplateRevision::factory()->imported()->state([
                'template_id' => Form::query()->findOrFail($attributes['form_id'])->template_id,
            ]),
            'requested_by' => null,
            'input_hash' => hash('sha256', fake()->unique()->uuid()),
            'mapping_hash' => hash('sha256', fake()->unique()->uuid()),
            'manifest' => [],
            'mapping' => [],
            'schema' => null,
            'step' => BuildStep::Built,
            'progress' => [],
            'deployed_at' => null,
            'published_at' => null,
        ];
    }

    public function built(): static
    {
        return $this->state(['step' => BuildStep::Built]);
    }

    public function uploaded(): static
    {
        return $this->state(['step' => BuildStep::Uploaded]);
    }

    /** Deployed as a draft: uploaded, attachments done and the schema read back. */
    public function deployed(): static
    {
        return $this->state([
            'step' => BuildStep::SchemaRead,
            'schema' => [],
            'deployed_at' => now(),
        ]);
    }

    public function published(): static
    {
        return $this->state([
            'step' => BuildStep::Published,
            'schema' => [],
            'deployed_at' => now(),
            'published_at' => now(),
        ]);
    }
}
