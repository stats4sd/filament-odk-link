<?php

namespace Stats4sd\OdkLink\Core\Forms;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Stats4sd\OdkLink\Core\Enums\BuildStep;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Operations\LockKind;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/**
 * Where a form stands, derived on read from the form's row, the two builds it points at and its operations.
 * Nothing is stored that could disagree with those: there is no "needs update" or "processing" flag.
 *
 * "The live form differs from the draft" is exactly "the two pointers differ", so a draft deploy can never
 * make a form read as published, and a publish leaves it current until the next change.
 *
 * It never calls ODK Central, writes nothing and authorises nothing: `Actions\ReadFormState` is the guarded
 * entry. `forForms()` runs the same four queries for one form or a page of them.
 */
final readonly class FormState
{
    /**
     * @param  ?Operation  $current  The queued or running deploy or publish of the form.
     * @param  ?CarbonImmutable  $snapshotAt  When the draft build was made. A publish and a restored draft never change it.
     * @param  bool  $unfinishedPublish  What is live has not had its access or its draft completed: another publish finishes it.
     */
    public function __construct(
        public int $formId,
        public DraftState $draft,
        public LiveState $live,
        public bool $closed,
        public ?Operation $current,
        public ?LastFailure $lastFailure,
        public ?CarbonImmutable $staleSince,
        public ?string $staleReason,
        public ?int $draftBuildId,
        public ?int $draftNumber,
        public ?CarbonImmutable $snapshotAt,
        public ?CarbonImmutable $deployedAt,
        public ?int $publishedBuildId,
        public ?string $publishedVersion,
        public ?CarbonImmutable $publishedAt,
        public bool $unfinishedPublish,
        private bool $draftHasToken,
    ) {}

    public static function of(Form $form): self
    {
        return self::forForms([$form])[(int) $form->getKey()];
    }

    /**
     * @param  iterable<Form>  $forms
     * @return array<int, self> By form id. A form that no longer exists is absent.
     */
    public static function forForms(iterable $forms): array
    {
        $ids = [];

        foreach ($forms as $form) {
            $ids[] = (int) $form->getKey();
        }

        if ($ids === []) {
            return [];
        }

        $rows = Form::query()->whereKey($ids)->get()->keyBy('id');
        $builds = self::builds($rows->pluck('draft_build_id')->merge($rows->pluck('published_build_id'))->filter()->unique()->values()->all());
        $subjectType = MorphAliases::aliasFor(Form::class);

        $current = Operation::query()
            ->where('subject_type', $subjectType)
            ->whereIn('subject_id', $ids)
            ->where('active_lock', LockKind::FormBuild->value)
            ->get()
            ->keyBy('subject_id');

        $types = [OperationType::Deploy->value, OperationType::Publish->value];
        $finished = [OperationStatus::Succeeded->value, OperationStatus::Failed->value];

        $last = Operation::query()
            ->whereIn('id', Operation::query()
                ->where('subject_type', $subjectType)
                ->whereIn('subject_id', $ids)
                ->whereIn('type', $types)
                ->whereIn('status', $finished)
                ->groupBy('subject_id')
                ->selectRaw('max(id)'))
            ->get()
            ->keyBy('subject_id');

        $states = [];

        foreach ($ids as $id) {
            $form = $rows->get($id);

            if ($form !== null) {
                $states[$id] = self::derive(
                    $form,
                    $builds[(int) $form->draft_build_id] ?? null,
                    $builds[(int) $form->published_build_id] ?? null,
                    $current->get($id),
                    $last->get($id),
                );
            }
        }

        return $states;
    }

    /** The one word for a list. */
    public function status(): FormStatus
    {
        return match (true) {
            $this->closed => FormStatus::Closed,
            $this->draft === DraftState::None => FormStatus::NeverDeployed,
            $this->draft === DraftState::OutOfDate => FormStatus::DraftOutOfDate,
            $this->live === LiveState::Current => FormStatus::Published,
            default => FormStatus::DraftReady,
        };
    }

    /** A test link is offered only for a current draft of an open form that ODK Central gave a token for. */
    public function canTestDraft(): bool
    {
        return $this->draft === DraftState::Current && ! $this->closed && $this->draftHasToken;
    }

    public function needsDeploy(): bool
    {
        return $this->draft !== DraftState::Current;
    }

    public function needsPublish(): bool
    {
        return $this->draft === DraftState::Current && $this->live !== LiveState::Current;
    }

    /**
     * The pointed builds without their payload, each with whether its progress holds a draft token. The
     * token itself is never read here.
     *
     * @param  list<int>  $ids
     * @return array<int, FormBuild>
     */
    private static function builds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return FormBuild::query()
            ->withoutPayload()
            ->selectRaw("json_contains_path(progress, 'one', '$.draft_token') as draft_has_token")
            ->whereKey($ids)
            ->get()
            ->keyBy('id')
            ->all();
    }

    private static function derive(Form $form, ?FormBuild $draft, ?FormBuild $published, ?Operation $current, ?Operation $last): self
    {
        $marked = $form->stale_since !== null;

        return new self(
            formId: (int) $form->getKey(),
            draft: match (true) {
                $draft === null => DraftState::None,
                $marked => DraftState::OutOfDate,
                default => DraftState::Current,
            },
            live: match (true) {
                $published === null => LiveState::NotPublished,
                $draft !== null && $draft->is($published) && ! $marked => LiveState::Current,
                default => LiveState::Behind,
            },
            closed: $form->closed_at !== null,
            current: $current,
            lastFailure: $last !== null && $last->status === OperationStatus::Failed ? self::failure($last) : null,
            staleSince: self::immutable($form->stale_since),
            staleReason: $form->stale_reason,
            draftBuildId: $draft === null ? null : (int) $draft->getKey(),
            draftNumber: $draft === null ? null : (int) $draft->number,
            snapshotAt: self::immutable($draft?->created_at),
            deployedAt: self::immutable($draft?->deployed_at),
            publishedBuildId: $published === null ? null : (int) $published->getKey(),
            publishedVersion: $published?->central_version,
            publishedAt: self::immutable($published?->published_at),
            unfinishedPublish: $published !== null && $published->step->isBefore(BuildStep::DraftRestored),
            draftHasToken: (bool) $draft?->getAttribute('draft_has_token'),
        );
    }

    private static function failure(Operation $operation): LastFailure
    {
        $entry = collect($operation->errors)->last(fn (mixed $error): bool => is_array($error) && ($error['code'] ?? null) === $operation->failure_code);

        return new LastFailure(
            operationId: (int) $operation->getKey(),
            type: $operation->type,
            code: (string) $operation->failure_code,
            params: is_array($entry['params'] ?? null) ? $entry['params'] : [],
            at: self::immutable($operation->finished_at),
        );
    }

    private static function immutable(?DateTimeInterface $time): ?CarbonImmutable
    {
        return $time === null ? null : CarbonImmutable::instance($time);
    }
}
