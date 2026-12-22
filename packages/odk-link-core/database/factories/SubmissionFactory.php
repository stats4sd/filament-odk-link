<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Submission;

/** @extends Factory<Submission> */
class SubmissionFactory extends Factory
{
    protected $model = Submission::class;

    /** A received submission, not yet matched to a build. */
    public function definition(): array
    {
        return [
            'form_id' => Form::factory(),
            'form_build_id' => null,
            'central_id' => 'uuid:' . Str::uuid(),
            'current_instance_id' => fn (array $attributes): string => $attributes['central_id'],
            'central_version' => 'v1',
            'review_state' => null,
            'submitter_id' => null,
            'submitter_name' => null,
            'device_id' => null,
            'submitted_at' => now('UTC'),
            'central_updated_at' => null,
            'edit_count' => 0,
            'attachments_expected' => 0,
            'attachments_present' => 0,
            'content' => [],
        ];
    }

    /** Matched to the build it was collected with; the submission belongs to the build's form. */
    public function matched(FormBuild $build): static
    {
        return $this->state([
            'form_id' => $build->form_id,
            'form_build_id' => $build->getKey(),
            'central_version' => $build->central_version,
        ]);
    }

    public function unmatched(): static
    {
        return $this->state(['form_build_id' => null]);
    }

    public function rejected(): static
    {
        return $this->state(['review_state' => 'rejected']);
    }

    /** Edited once on ODK Central: a new current instance and an update time. */
    public function edited(): static
    {
        return $this->state([
            'current_instance_id' => 'uuid:' . Str::uuid(),
            'central_updated_at' => now('UTC'),
            'edit_count' => 1,
            'review_state' => 'edited',
        ]);
    }
}
