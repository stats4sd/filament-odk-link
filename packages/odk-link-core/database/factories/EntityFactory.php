<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Database\Factories\Concerns\ResolvesOwners;
use Stats4sd\OdkLink\Core\Enums\EntityOrigin;
use Stats4sd\OdkLink\Core\Models\Entity;
use Stats4sd\OdkLink\Core\Models\EntityList;
use Stats4sd\OdkLink\Core\Models\Submission;

/** @extends Factory<Entity> */
class EntityFactory extends Factory
{
    use ResolvesOwners;

    protected $model = Entity::class;

    public function definition(): array
    {
        return [
            'entity_list_id' => EntityList::factory(),
            'owner_id' => null,
            'uuid' => (string) Str::uuid(),
            'label' => fake()->words(2, true),
            'properties' => [],
            'origin' => EntityOrigin::Platform,
            'submission_id' => null,
            'central_version' => null,
            'pushed_at' => null,
            'deleted_at' => null,
        ];
    }

    /** Adopted from a submission, for the owner of the submission's form. Without a submission, one is created. */
    public function fromSubmission(?Submission $submission = null): static
    {
        return $this->state(function () use ($submission): array {
            $submission ??= Submission::factory()->create();

            return [
                'origin' => EntityOrigin::Submission,
                'submission_id' => $submission->getKey(),
                'owner_id' => $submission->ownerId(),
            ];
        });
    }

    public function pushed(): static
    {
        return $this->state(['central_version' => 1, 'pushed_at' => now()]);
    }

    /** Deleted on the platform, with the deletion still to be pushed to ODK Central. */
    public function pendingDeletion(): static
    {
        return $this->state(['deleted_at' => now()]);
    }
}
