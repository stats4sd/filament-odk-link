<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Models\Submission;
use Stats4sd\OdkLink\Core\Models\SubmissionAttachment;

/** @extends Factory<SubmissionAttachment> */
class SubmissionAttachmentFactory extends Factory
{
    protected $model = SubmissionAttachment::class;

    public function definition(): array
    {
        return [
            'submission_id' => Submission::factory(),
            'name' => 'photo_' . Str::lower(Str::random(10)) . '.jpg',
            'fetched_at' => null,
        ];
    }

    public function fetched(): static
    {
        return $this->state(['fetched_at' => now()]);
    }

    /** Expected, not yet stored. */
    public function missing(): static
    {
        return $this->state(['fetched_at' => null]);
    }
}
