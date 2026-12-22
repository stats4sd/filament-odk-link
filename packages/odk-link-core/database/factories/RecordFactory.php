<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Database\Factories\Concerns\ResolvesOwners;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\Record;
use Stats4sd\OdkLink\Core\Models\Submission;

/** @extends Factory<Record> */
class RecordFactory extends Factory
{
    use ResolvesOwners;

    protected $model = Record::class;

    /** The root record of a new submission, owned by the owner of the submission's form. */
    public function definition(): array
    {
        return [
            'submission_id' => Submission::factory(),
            'source_path' => '',
            'owner_id' => fn (array $attributes): ?int => Submission::query()->findOrFail($attributes['submission_id'])->ownerId(),
            'data_table_id' => DataTable::factory(),
            'parent_id' => null,
            'submission_revision' => 1,
            'values' => [],
        ];
    }

    public function root(): static
    {
        return $this->state(['source_path' => '', 'parent_id' => null]);
    }

    /** A repeat instance under the given record, in the same submission and for the same owner. */
    public function childOf(Record $record): static
    {
        return $this->state([
            'submission_id' => $record->submission_id,
            'source_path' => "{$record->source_path}/repeat_" . Str::lower(Str::random(8)) . '[1]',
            'owner_id' => $record->owner_id,
            'parent_id' => $record->getKey(),
        ]);
    }
}
