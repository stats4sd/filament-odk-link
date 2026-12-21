<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationSubject;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/**
 * For tests alone. Outside the operations service this is the only way to build an operation: nothing on the
 * model is fillable, so the factory force-fills.
 *
 * @extends Factory<Operation>
 */
class OperationFactory extends Factory
{
    protected $model = Operation::class;

    /**
     * A queued import of a new shared template. The lock columns are derived from the type and from whether
     * the run has finished, so a state never has to keep them consistent.
     */
    public function definition(): array
    {
        return [
            'subject_type' => MorphAliases::aliasFor(Template::class),
            'subject_id' => Template::factory(),
            'owner_id' => null,
            'parent_id' => null,
            'type' => OperationType::TemplateImport,
            'status' => OperationStatus::Queued,
            'finished_at' => null,
            'lock_kind' => fn (array $attributes) => $this->typeOf($attributes)->lockKind(),
            'active_lock' => fn (array $attributes) => $attributes['finished_at'] === null ? $this->typeOf($attributes)->lockKind() : null,
            'step' => null,
            'attempts' => 0,
            'lock_version' => 0,
            'counts' => [],
            'errors' => [],
            'context' => [],
            'failure_code' => null,
            'cause_key' => null,
            'requested_by' => null,
            'queued_at' => now(),
            'started_at' => null,
            'heartbeat_at' => null,
            'expires_at' => now()->addHour(),
            'notified_at' => null,
        ];
    }

    public function newModel(array $attributes = [])
    {
        return (new Operation)->forceFill($attributes);
    }

    public function queued(): static
    {
        return $this->state([
            'status' => OperationStatus::Queued,
            'started_at' => null,
            'heartbeat_at' => null,
            'finished_at' => null,
        ]);
    }

    public function running(): static
    {
        return $this->state([
            'status' => OperationStatus::Running,
            'attempts' => 1,
            'started_at' => now(),
            'heartbeat_at' => now(),
            'finished_at' => null,
        ]);
    }

    public function succeeded(): static
    {
        return $this->state([
            'status' => OperationStatus::Succeeded,
            'attempts' => 1,
            'started_at' => now(),
            'finished_at' => now(),
        ]);
    }

    public function failed(string $failureCode = 'failed'): static
    {
        return $this->state([
            'status' => OperationStatus::Failed,
            'attempts' => 1,
            'started_at' => now(),
            'finished_at' => now(),
            'failure_code' => $failureCode,
        ]);
    }

    /** Unfinished and past its takeover deadline: still holding its lock. */
    public function expired(): static
    {
        return $this->state([
            'finished_at' => null,
            'expires_at' => now()->subMinute(),
        ]);
    }

    /** A run of the given type on a template, form, entity list or owner, with the owner taken from the subject. */
    public function forSubject(Model $subject, OperationType $type): static
    {
        [$subjectType, $subjectId] = OperationSubject::of($subject);

        return $this->state([
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'owner_id' => $subject instanceof Owned ? $subject->ownerId() : $subjectId,
            'type' => $type,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function typeOf(array $attributes): OperationType
    {
        $type = $attributes['type'];

        return $type instanceof OperationType ? $type : OperationType::from($type);
    }
}
