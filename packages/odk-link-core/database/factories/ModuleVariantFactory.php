<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Database\Factories\Concerns\ResolvesOwners;
use Stats4sd\OdkLink\Core\Enums\ManagedBy;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;

/** @extends Factory<ModuleVariant> */
class ModuleVariantFactory extends Factory
{
    use ResolvesOwners;

    protected $model = ModuleVariant::class;

    /** Template content: no owner, nobody manages it. */
    public function definition(): array
    {
        return [
            'module_id' => Module::factory(),
            'owner_id' => null,
            'managed_by' => null,
            'content_hash' => hash('sha256', fake()->unique()->uuid()),
            'base_content_hash' => null,
        ];
    }

    /** An owner's replacement of the template content, recording the content it was based on. */
    public function replacementFor(Model | int $owner): static
    {
        return $this->ownedBy($owner)->state([
            'managed_by' => ManagedBy::Team,
            'base_content_hash' => hash('sha256', fake()->unique()->uuid()),
        ]);
    }

    public function hostManaged(): static
    {
        return $this->state(['managed_by' => ManagedBy::Host]);
    }

    public function teamManaged(): static
    {
        return $this->state(['managed_by' => ManagedBy::Team]);
    }
}
