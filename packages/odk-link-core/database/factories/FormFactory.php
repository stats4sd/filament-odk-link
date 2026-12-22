<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Database\Factories\Concerns\ResolvesOwners;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Template;

/** @extends Factory<Form> */
class FormFactory extends Factory
{
    use ResolvesOwners;

    protected $model = Form::class;

    public function definition(): array
    {
        return [
            'template_id' => Template::factory(),
            'owner_id' => $this->ownerFactory(),
            'title' => fake()->sentence(3),
            'central_form_id' => 'form_' . Str::lower((string) Str::ulid()),
            'stale_since' => null,
            'stale_reason' => null,
            'last_polled_at' => null,
            'closed_at' => null,
        ];
    }

    public function stale(string $reason = 'template_changed'): static
    {
        return $this->state(['stale_since' => now(), 'stale_reason' => $reason]);
    }

    public function closed(): static
    {
        return $this->state(['closed_at' => now()]);
    }

    /** With a deployed build as the form's draft. */
    public function withDraft(): static
    {
        return $this->afterCreating(function (Form $form): void {
            $build = FormBuild::factory()->deployed()->create(['form_id' => $form->getKey()]);

            $form->forceFill(['draft_build_id' => $build->getKey()])->save();
        });
    }

    /** With a published build. */
    public function published(): static
    {
        return $this->afterCreating(function (Form $form): void {
            $build = FormBuild::factory()->published()->create(['form_id' => $form->getKey()]);

            $form->forceFill(['published_build_id' => $build->getKey()])->save();
        });
    }
}
